<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
require_once DOL_DOCUMENT_ROOT.'/accountancy/class/accountingaccount.class.php';
require_once DOL_DOCUMENT_ROOT.'/accountancy/class/accountingjournal.class.php';
require_once DOL_DOCUMENT_ROOT.'/accountancy/class/bookkeeping.class.php';

/**
 * Retryable accounting publication failure caused by fiscal-period state.
 */
class KreaZSGoAccountingPendingException extends RuntimeException
{
	/**
	 * @param string $details Native BookKeeping error details
	 * @return bool True only for retryable fiscal-period date failures
	 */
	public static function matchesBookkeepingError($details)
	{
		return strpos((string) $details, 'ErrorBookkeepingDocDateNotOnActiveFiscalPeriod') !== false
			|| strpos((string) $details, 'ErrorBookkeepingDocDateIsOnAClosedFiscalPeriod') !== false;
	}
}

/**
 * Native Dolibarr product, validation, payment, bank, and accounting lifecycle.
 */
class KreaZSGoLifecycle
{
	/** @var DoliDB */
	private $db;
	/** @var int */
	private $entity;
	/** @var array<string,mixed> */
	private $config;
	/** @var bool|null */
	private $outboundTablesAvailable;

	/**
	 * @param DoliDB $db Database handler
	 * @param int     $entity Active entity
	 */
	public function __construct($db, $entity)
	{
		global $conf;

		$this->db = $db;
		$this->entity = (int) $entity;
		if ($this->entity <= 0 || (int) $conf->entity !== $this->entity) {
			throw new InvalidArgumentException('The lifecycle entity must match the active Dolibarr entity.');
		}
		$this->config = $this->loadConfiguration();
		$this->assertConfiguration();
	}

	/**
	 * Replace unlinked draft lines with source lines linked to resolved products.
	 *
	 * @param Facture             $invoice Dolibarr invoice
	 * @param array<string,mixed> $source Canonical source invoice
	 * @param User                $user Acting user
	 * @return bool True when lines changed
	 */
	public function synchronizeDraftLines(Facture $invoice, array $source, User $user)
	{
		if ((int) $invoice->status !== Facture::STATUS_DRAFT) {
			foreach ($invoice->lines as $line) {
				if (empty($line->fk_product)) {
					throw new RuntimeException('A validated KreaZSGo invoice contains unlinked product lines and cannot be repaired automatically.');
				}
			}
			return false;
		}

		$mustReplace = count($invoice->lines) !== count($source['lines']);
		foreach ($invoice->lines as $line) {
			if (empty($line->fk_product) || empty($line->fk_code_ventilation)) {
				$mustReplace = true;
				break;
			}
		}
		if (!$mustReplace) {
			return false;
		}

		foreach (array_reverse($invoice->lines) as $line) {
			if ($invoice->deleteLine((int) $line->id, (int) $invoice->id) <= 0) {
				throw new RuntimeException('Unable to replace an unlinked invoice line: '.$invoice->error);
			}
		}
		$invoice->lines = array();
		$this->addSourceLines($invoice, $source);
		if ($invoice->fetch((int) $invoice->id) <= 0) {
			throw new RuntimeException('Unable to reload the product-linked invoice.');
		}

		return true;
	}

	/**
	 * Add source lines to a new or emptied draft invoice.
	 *
	 * @param Facture             $invoice Dolibarr invoice
	 * @param array<string,mixed> $source Canonical source invoice
	 */
	public function addSourceLines(Facture $invoice, array $source)
	{
		foreach ($source['lines'] as $line) {
			$product = $this->resolveProduct($line);
			$description = trim((string) ($line['description'] ?? 'ZS GO invoice line'));
			$productCode = trim((string) ($line['product_code'] ?? ''));
			if ($productCode !== '' && strpos($description, '['.$productCode.'] ') !== 0) {
				$description = '['.$productCode.'] '.$description;
			}
			$vatRate = $this->decimal($line['vat_rate'] ?? '0');
			$exemptionCode = trim((string) ($line['tax_exemption_code'] ?? ''));
			if ((float) $vatRate === 0.0 && $exemptionCode !== '') {
				$vatRate .= ' ('.$exemptionCode.')';
			}
			$accountId = $this->accountId((int) $product->type === Product::TYPE_SERVICE
				? (string) $this->config['service_account']
				: (string) $this->config['product_account']);
			$lineId = $invoice->addline(
				$description,
				(float) $this->decimal($line['unit_price_ht'] ?? '0'),
				(float) $this->decimal($line['quantity'] ?? '0'),
				$vatRate,
				0,
				0,
				(int) $product->id,
				(float) $this->decimal($line['discount_percent'] ?? '0'),
				'',
				'',
				$accountId,
				0,
				0,
				'HT',
				0,
				(int) $product->type,
				-1,
				0,
				'',
				0,
				0,
				null,
				0,
				'',
				array(),
				100,
				0,
				null,
				0,
				(string) $source['source_uid'].':'.(string) ($line['line_number'] ?? '')
			);
			if ($lineId <= 0) {
				throw new RuntimeException('Unable to create a product-linked invoice line: '.$invoice->error);
			}
		}
	}

	/**
	 * Complete all configured native lifecycle steps.
	 *
	 * @param Facture             $invoice Dolibarr invoice
	 * @param array<string,mixed> $source Canonical source invoice
	 * @param User                $user Acting user
	 * @return array<string,int>
	 */
	public function finalize(Facture $invoice, array $source, User $user)
	{
		$result = array('validated' => 0, 'payments' => 0, 'bank_entries' => 0, 'accounting_entries' => 0, 'accounting_pending' => 0);
		if ((int) $invoice->status === Facture::STATUS_DRAFT) {
			$validation = $invoice->validate($user, '', (int) $this->config['warehouse_id'], 0);
			if ($validation <= 0) {
				throw new RuntimeException('Unable to validate the imported invoice: '.$invoice->error);
			}
			$result['validated'] = 1;
		}
		if ($invoice->fetch((int) $invoice->id) <= 0 || (int) $invoice->entity !== $this->entity) {
			throw new RuntimeException('Unable to reload the validated invoice in the active entity.');
		}

		foreach ((array) ($source['receipts'] ?? array()) as $receipt) {
			$paymentResult = $this->synchronizePayment($invoice, $receipt, $user);
			$result['payments'] += $paymentResult['payment'];
			$result['bank_entries'] += $paymentResult['bank'];
			$result['accounting_pending'] += $paymentResult['accounting_pending'];
		}
		if (in_array(strtoupper((string) $source['source_status']), array('7', 'PAID'), true)) {
			if ($invoice->fetch((int) $invoice->id) <= 0) {
				throw new RuntimeException('Unable to verify the paid Dolibarr invoice state.');
			}
			$remain = (float) price2num($invoice->getRemainToPay(), 'MT');
			if (abs($remain) > 0.005) {
				throw new RuntimeException('ZS GO reports the invoice paid but Dolibarr still has a remaining balance of '.price($remain).'.');
			}
			if (empty($invoice->paye) && $invoice->setPaid($user) <= 0) {
				throw new RuntimeException('Unable to mark the fully settled Dolibarr invoice paid: '.$invoice->error);
			}
		}
		try {
			$result['accounting_entries'] += $this->postInvoiceAccounting($invoice, $user);
		} catch (KreaZSGoAccountingPendingException $e) {
			$result['accounting_pending']++;
			dol_syslog('KreaZSGo invoice accounting remains pending for invoice '.$invoice->ref.': '.$e->getMessage(), LOG_WARNING);
		}

		return $result;
	}

	/**
	 * @param array<string,mixed> $line Canonical line
	 * @return Product
	 */
	private function resolveProduct(array $line)
	{
		global $user;

		$sourceRef = trim((string) ($line['product_code'] ?? ''));
		$sourceUid = trim((string) ($line['product_source_uid'] ?? ''));
		if ($sourceRef === '') {
			throw new RuntimeException('A ZS GO invoice line has no product reference; product creation was refused.');
		}
		$ref = $this->normalizeProductRef($sourceRef);
		$productId = $sourceUid !== '' ? $this->findCurrentProduct('ref_ext', $sourceUid) : 0;
		if ($productId === 0) {
			$productId = $this->findCurrentProduct('ref', $ref);
		}
		$product = new Product($this->db);
		if ($productId > 0) {
			if ($product->fetch($productId) <= 0) {
				throw new RuntimeException('Unable to load the matched Dolibarr product.');
			}
			return $product;
		}

		$product->entity = $this->entity;
		$product->ref = $this->availableProductRef($ref, $sourceUid);
		$product->ref_ext = $sourceUid !== '' ? $sourceUid : null;
		$product->label = trim((string) ($line['description'] ?? $ref));
		$product->type = (int) ($line['line_type'] ?? 0) === 1 ? Product::TYPE_SERVICE : Product::TYPE_PRODUCT;
		$product->status = 1;
		$product->status_buy = 0;
		$product->stockable_product = $product->type === Product::TYPE_PRODUCT ? 1 : 0;
		$product->price_base_type = 'HT';
		$product->price = (float) $this->decimal($line['unit_price_ht'] ?? '0');
		$product->tva_tx = (float) $this->decimal($line['vat_rate'] ?? '0');
		$product->accountancy_code_sell = $product->type === Product::TYPE_SERVICE
			? (string) $this->config['service_account']
			: (string) $this->config['product_account'];
		$id = $product->create($user);
		if ($id <= 0) {
			throw new RuntimeException('Unable to create product '.$sourceRef.': '.$product->error);
		}
		$product->id = (int) $id;
		return $product;
	}

	/**
	 * @param string $field Product identity field
	 * @param string $value Product identity value
	 * @return int Product ID or zero
	 */
	private function findCurrentProduct($field, $value)
	{
		if (!in_array($field, array('ref', 'ref_ext'), true)) {
			throw new InvalidArgumentException('Invalid product identity field.');
		}
		$sql = 'SELECT rowid FROM '.$this->db->prefix().'product';
		$sql .= ' WHERE entity='.$this->entity;
		$sql .= ' AND '.$field."='".$this->db->escape($value)."' ORDER BY rowid ASC";
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Unable to resolve the Dolibarr product: '.$this->db->lasterror());
		}
		if ($this->db->num_rows($resql) > 1) {
			throw new RuntimeException('Product '.$field.' '.$value.' is ambiguous in entity '.$this->entity.'.');
		}
		$row = $this->db->fetch_object($resql);
		return $row ? (int) $row->rowid : 0;
	}

	/**
	 * Avoid reusing a shared product reference owned by another entity.
	 *
	 * @param string $preferredRef Normalized source reference
	 * @param string $sourceUid Stable source product identifier
	 * @return string Available reference
	 */
	private function availableProductRef($preferredRef, $sourceUid)
	{
		$candidates = array($preferredRef, 'ZSGO-'.$preferredRef);
		if ($sourceUid !== '') {
			$candidates[] = 'ZSGO-'.$preferredRef.'-'.substr(preg_replace('/[^a-z0-9]/i', '', $sourceUid), 0, 8);
		}
		foreach ($candidates as $candidate) {
			$candidate = substr($candidate, 0, 128);
			$sql = 'SELECT rowid FROM '.$this->db->prefix().'product';
			$sql .= ' WHERE entity IN ('.getEntity('product').')';
			$sql .= " AND ref='".$this->db->escape($candidate)."' LIMIT 1";
			$resql = $this->db->query($sql);
			if (!$resql) {
				throw new RuntimeException('Unable to check product reference availability: '.$this->db->lasterror());
			}
			if ($this->db->num_rows($resql) === 0) {
				return $candidate;
			}
		}
		throw new RuntimeException('Unable to allocate a unique Dolibarr product reference for '.$preferredRef.'.');
	}

	/**
	 * Apply Dolibarr's own product-reference normalization before lookup.
	 *
	 * @param string $ref Source reference
	 * @return string
	 */
	private function normalizeProductRef($ref)
	{
		$normalized = getDolGlobalInt('MAIN_SECURITY_ALLOW_UNSECURED_REF_LABELS')
			? trim($ref)
			: dol_sanitizeFileName(dol_string_nospecial(trim($ref)));
		if ($normalized === '') {
			throw new RuntimeException('The ZS GO product reference is empty after Dolibarr normalization.');
		}
		return substr($normalized, 0, 128);
	}

	/**
	 * @param Facture             $invoice Dolibarr invoice
	 * @param array<string,mixed> $receipt Receipt allocation
	 * @param User                $user Acting user
	 * @return array{payment:int,bank:int,accounting_pending:int}
	 */
	private function synchronizePayment(Facture $invoice, array $receipt, User $user)
	{
		$allocationUid = trim((string) ($receipt['allocation_uid'] ?? ''));
		$amount = (float) $this->decimal($receipt['amount'] ?? '0');
		if ($allocationUid === '' || $amount <= 0) {
			throw new RuntimeException('ZS GO returned an invalid receipt allocation.');
		}
		$externalId = (string) ($receipt['source_uid'] ?? '').':'.$allocationUid;
		$existing = null;
		if ($this->outboundTablesAvailable()) {
			$sql = 'SELECT p.rowid, p.fk_bank, p.amount, pf.fk_facture, pf.amount AS allocated_amount, 1 AS outbound_match';
			$sql .= ' FROM '.$this->db->prefix().'kreazsgo_outbound_payment_line l';
			$sql .= ' INNER JOIN '.$this->db->prefix().'kreazsgo_outbound_payment o ON o.rowid=l.fk_outbound AND o.entity=l.entity';
			$sql .= ' INNER JOIN '.$this->db->prefix().'paiement p ON p.rowid=l.fk_paiement AND p.entity=l.entity';
			$sql .= ' INNER JOIN '.$this->db->prefix().'paiement_facture pf ON pf.fk_paiement=p.rowid AND pf.fk_facture=l.fk_facture';
			$sql .= ' WHERE l.entity='.$this->entity;
			$sql .= ' AND l.fk_facture='.(int) $invoice->id;
			$sql .= " AND l.zsgo_receipt_uid='".$this->db->escape((string) ($receipt['source_uid'] ?? ''))."'";
			$sql .= " AND l.zsgo_allocation_uid='".$this->db->escape($allocationUid)."'";
			$resql = $this->db->query($sql);
			if (!$resql) {
				throw new RuntimeException('Unable to check outbound KreaZSGo receipt idempotency: '.$this->db->lasterror());
			}
			if ($this->db->num_rows($resql) > 1) {
				throw new RuntimeException('A KreaZSGo outbound receipt allocation matches multiple Dolibarr payment links.');
			}
			$existing = $this->db->fetch_object($resql);
		}
		if (!$existing) {
			$sql = 'SELECT p.rowid, p.fk_bank, p.amount, pf.fk_facture, pf.amount AS allocated_amount, 0 AS outbound_match';
			$sql .= ' FROM '.$this->db->prefix().'paiement p';
			$sql .= ' LEFT JOIN '.$this->db->prefix().'paiement_facture pf ON pf.fk_paiement=p.rowid';
			$sql .= ' WHERE p.entity='.$this->entity;
			$sql .= " AND p.ext_payment_site='kreazsgo'";
			$sql .= " AND p.ext_payment_id='".$this->db->escape($externalId)."'";
			$resql = $this->db->query($sql);
			if (!$resql) {
				throw new RuntimeException('Unable to check KreaZSGo payment idempotency: '.$this->db->lasterror());
			}
			if ($this->db->num_rows($resql) > 1) {
				throw new RuntimeException('A KreaZSGo receipt allocation matches multiple Dolibarr payment links.');
			}
			$existing = $this->db->fetch_object($resql);
		}
		$payment = new Paiement($this->db);
		$created = 0;
		if ($existing) {
			if ((int) $existing->fk_facture !== (int) $invoice->id
				|| abs((float) $existing->allocated_amount - $amount) > 0.005
				|| (empty($existing->outbound_match) && abs((float) $existing->amount - $amount) > 0.005)) {
				throw new RuntimeException('An existing KreaZSGo payment does not match its source receipt allocation.');
			}
			if ($payment->fetch((int) $existing->rowid) <= 0) {
				throw new RuntimeException('Unable to reload an existing KreaZSGo payment.');
			}
		} else {
			$this->db->begin();
			$lockSql = 'SELECT rowid FROM '.$this->db->prefix().'facture';
			$lockSql .= ' WHERE rowid='.(int) $invoice->id.' AND entity='.$this->entity.' FOR UPDATE';
			$lock = $this->db->query($lockSql);
			if (!$lock || $this->db->num_rows($lock) !== 1) {
				$this->db->rollback();
				throw new RuntimeException('Unable to lock the invoice before payment creation.');
			}
			if ($invoice->fetch((int) $invoice->id) <= 0) {
				$this->db->rollback();
				throw new RuntimeException('Unable to reload the locked invoice.');
			}
			$remain = (float) price2num($invoice->getRemainToPay(), 'MT');
			if (abs($remain - $amount) > 0.005 && $amount > $remain + 0.005) {
				$this->db->rollback();
				throw new RuntimeException('ZS GO receipt amount exceeds the Dolibarr invoice remaining balance.');
			}
			$amount = min($amount, $remain);
			if ($amount <= 0) {
				$this->db->rollback();
				return array('payment' => 0, 'bank' => 0, 'accounting_pending' => 0);
			}
			$paymentCode = $this->paymentModeCode((string) ($receipt['payment_method'] ?? ''));
			$payment->datepaye = $this->isoDateToDolTime((string) ($receipt['date'] ?? ''));
			$payment->amounts = array((int) $invoice->id => $amount);
			$payment->paiementcode = $paymentCode;
			$payment->paiementid = $this->paymentModeId($paymentCode);
			$payment->num_payment = (string) ($receipt['receipt_no'] ?? '');
			$payment->note_private = 'Imported from ZS GO receipt '.(string) ($receipt['receipt_no'] ?? '').'.';
			$payment->ext_payment_site = 'kreazsgo';
			$payment->ext_payment_id = $externalId;
			$paymentId = $payment->create($user, 1);
			if ($paymentId <= 0) {
				$this->db->rollback();
				throw new RuntimeException('Unable to create the Dolibarr payment: '.$payment->error);
			}
			$this->db->commit();
			$created = 1;
		}

		$bankCreated = 0;
		if (empty($payment->fk_bank)) {
			if (empty($payment->amounts)) {
				$payment->amounts = $payment->getAmountsArray();
			}
			$label = 'ZS GO '.(string) ($receipt['receipt_no'] ?? 'receipt').' - '.$invoice->ref;
			$bankId = $payment->addPaymentToBank(
				$user,
				'payment',
				$label,
				(int) $this->config['bank_account_id'],
				'',
				''
			);
			if ($bankId <= 0) {
				throw new RuntimeException('Payment was created but its bank entry failed: '.$payment->error);
			}
			$payment->fk_bank = (int) $bankId;
			$bankCreated = 1;
		}
		$accountingPending = 0;
		try {
			$this->postBankAccounting($payment, $invoice, $user);
		} catch (KreaZSGoAccountingPendingException $e) {
			$accountingPending = 1;
			dol_syslog('KreaZSGo bank accounting remains pending for payment '.(int) $payment->id.': '.$e->getMessage(), LOG_WARNING);
		}

		return array('payment' => $created, 'bank' => $bankCreated, 'accounting_pending' => $accountingPending);
	}

	/** @return bool */
	private function outboundTablesAvailable()
	{
		if ($this->outboundTablesAvailable === null) {
			$fields = $this->db->DDLInfoTable($this->db->prefix().'kreazsgo_outbound_payment_line');
			$this->outboundTablesAvailable = is_array($fields) && !empty($fields);
		}
		return $this->outboundTablesAvailable;
	}

	/**
	 * Post balanced customer-invoice bookkeeping lines.
	 *
	 * @param Facture $invoice Invoice
	 * @param User    $user Acting user
	 * @return int Number of lines created
	 */
	private function postInvoiceAccounting(Facture $invoice, User $user)
	{
		if ($this->bookkeepingExists('customer_invoice', (int) $invoice->id)) {
			return 0;
		}
		$invoice->fetch_thirdparty();
		$aggregates = array();
		foreach ($invoice->lines as $line) {
			$account = $this->accountById((int) $line->fk_code_ventilation);
			$aggregates[$account->account_number] = ($aggregates[$account->account_number] ?? 0) + (float) $line->total_ht;
		}
		$sign = (int) $invoice->type === Facture::TYPE_CREDIT_NOTE ? -1 : 1;
		$journal = $this->journal((string) $this->config['sales_journal'], 2);
		$customer = $this->account((string) $this->config['customer_account']);
		$vat = $this->account((string) $this->config['vat_account']);
		$lines = array();
		$lines[] = $this->bookkeepingLine($invoice, 0, $customer, $sign * (float) $invoice->total_ttc, true, $journal, $invoice->thirdparty);
		foreach ($aggregates as $accountCode => $amount) {
			$lines[] = $this->bookkeepingLine($invoice, 0, $this->account($accountCode), $sign * $amount, false, $journal, $invoice->thirdparty);
		}
		if (abs((float) $invoice->total_tva) > 0.00001) {
			$lines[] = $this->bookkeepingLine($invoice, 0, $vat, $sign * (float) $invoice->total_tva, false, $journal, $invoice->thirdparty);
		}

		return $this->writeBalancedLines($lines, $user);
	}

	/**
	 * Post balanced bookkeeping for a received customer payment bank line.
	 *
	 * @param Paiement $payment Payment
	 * @param Facture  $invoice Invoice
	 * @param User     $user Acting user
	 */
	private function postBankAccounting(Paiement $payment, Facture $invoice, User $user)
	{
		$bankId = (int) $payment->fk_bank;
		if ($bankId <= 0 || $this->bookkeepingExists('bank', $bankId)) {
			return;
		}
		$sql = 'SELECT ba.account_number FROM '.$this->db->prefix().'bank b';
		$sql .= ' INNER JOIN '.$this->db->prefix().'bank_account ba ON ba.rowid=b.fk_account';
		$sql .= ' WHERE b.rowid='.$bankId.' AND ba.entity='.$this->entity.' LIMIT 1';
		$resql = $this->db->query($sql);
		$row = $resql ? $this->db->fetch_object($resql) : null;
		if (!$row || trim((string) $row->account_number) === '') {
			throw new RuntimeException('The configured bank account has no accounting account.');
		}
		$invoice->fetch_thirdparty();
		$journal = $this->journal((string) $this->config['bank_journal'], 4);
		$bank = $this->account((string) $row->account_number);
		$customer = $this->account((string) $this->config['customer_account']);
		$amount = (float) $payment->amount;
		$lines = array(
			$this->bookkeepingLine($payment, $bankId, $bank, $amount, true, $journal, $invoice->thirdparty, 'bank'),
			$this->bookkeepingLine($payment, $bankId, $customer, $amount, false, $journal, $invoice->thirdparty, 'bank'),
		);
		$this->writeBalancedLines($lines, $user);
	}

	/** @return array<string,mixed> */
	private function loadConfiguration()
	{
		$config = array(
			'warehouse_id' => getDolGlobalInt('KREAZSGO_WAREHOUSE_ID'),
			'bank_account_id' => getDolGlobalInt('KREAZSGO_BANK_ACCOUNT_ID'),
			'payment_transfer' => getDolGlobalString('KREAZSGO_PAYMENT_MODE_TRANSFER'),
			'payment_card' => getDolGlobalString('KREAZSGO_PAYMENT_MODE_CARD'),
			'product_account' => getDolGlobalString('KREAZSGO_PRODUCT_ACCOUNT'),
			'service_account' => getDolGlobalString('KREAZSGO_SERVICE_ACCOUNT'),
			'vat_account' => getDolGlobalString('KREAZSGO_VAT_ACCOUNT'),
			'customer_account' => getDolGlobalString('KREAZSGO_CUSTOMER_ACCOUNT'),
			'sales_journal' => getDolGlobalString('KREAZSGO_SALES_JOURNAL'),
			'bank_journal' => getDolGlobalString('KREAZSGO_BANK_JOURNAL'),
		);
		foreach ($config as $key => $value) {
			if ($value === '' || $value === 0) {
				throw new RuntimeException('KreaZSGo lifecycle setup is incomplete: '.$key.'.');
			}
		}
		return $config;
	}

	private function assertConfiguration()
	{
		foreach (array('product', 'stock', 'bank', 'accounting') as $module) {
			if (!isModEnabled($module)) {
				throw new RuntimeException('Required Dolibarr module is disabled: '.$module.'.');
			}
		}
		$sql = 'SELECT rowid FROM '.$this->db->prefix().'entrepot WHERE rowid='.(int) $this->config['warehouse_id'];
		$sql .= ' AND entity='.$this->entity.' AND statut=1';
		$resql = $this->db->query($sql);
		if (!$resql || $this->db->num_rows($resql) !== 1) {
			throw new RuntimeException('The configured KreaZSGo warehouse is not active in this entity.');
		}
		$sql = 'SELECT rowid FROM '.$this->db->prefix().'bank_account WHERE rowid='.(int) $this->config['bank_account_id'];
		$sql .= ' AND entity='.$this->entity.' AND clos=0';
		$resql = $this->db->query($sql);
		if (!$resql || $this->db->num_rows($resql) !== 1) {
			throw new RuntimeException('The configured KreaZSGo bank account is not active in this entity.');
		}
		$this->paymentModeId((string) $this->config['payment_transfer']);
		$this->paymentModeId((string) $this->config['payment_card']);
		foreach (array('product_account', 'service_account', 'vat_account', 'customer_account') as $key) {
			$this->account((string) $this->config[$key]);
		}
		$this->journal((string) $this->config['sales_journal'], 2);
		$this->journal((string) $this->config['bank_journal'], 4);
	}

	/** @return AccountingAccount */
	private function account($number)
	{
		$sql = 'SELECT a.rowid FROM '.$this->db->prefix().'accounting_account a';
		$sql .= ' WHERE a.entity='.$this->entity;
		$sql .= " AND a.account_number='".$this->db->escape((string) $number)."'";
		$sql .= ' AND a.active=1';
		$sql .= ' AND a.fk_pcg_version IN (SELECT s.pcg_version';
		$sql .= ' FROM '.$this->db->prefix().'accounting_system s';
		$sql .= ' WHERE s.rowid='.(int) getDolGlobalInt('CHARTOFACCOUNTS').')';
		$resql = $this->db->query($sql);
		if (!$resql || $this->db->num_rows($resql) !== 1) {
			throw new RuntimeException('Invalid active accounting account for entity '.$this->entity.': '.$number.'.');
		}
		$row = $this->db->fetch_object($resql);
		$account = new AccountingAccount($this->db);
		if (!$row || $account->fetch((int) $row->rowid) <= 0 || empty($account->active)) {
			throw new RuntimeException('Invalid active accounting account for entity '.$this->entity.': '.$number.'.');
		}
		return $account;
	}

	/** @return AccountingAccount */
	private function accountById($id)
	{
		$sql = 'SELECT a.rowid FROM '.$this->db->prefix().'accounting_account a';
		$sql .= ' WHERE a.rowid='.(int) $id;
		$sql .= ' AND a.entity='.$this->entity;
		$sql .= ' AND a.active=1';
		$sql .= ' AND a.fk_pcg_version IN (SELECT s.pcg_version';
		$sql .= ' FROM '.$this->db->prefix().'accounting_system s';
		$sql .= ' WHERE s.rowid='.(int) getDolGlobalInt('CHARTOFACCOUNTS').')';
		$resql = $this->db->query($sql);
		if ($id <= 0 || !$resql || $this->db->num_rows($resql) !== 1) {
			throw new RuntimeException('An invoice line has no valid entity accounting binding.');
		}
		$account = new AccountingAccount($this->db);
		if ($account->fetch($id) <= 0 || empty($account->active)) {
			throw new RuntimeException('An invoice line has no valid entity accounting binding.');
		}
		return $account;
	}

	private function accountId($number)
	{
		return (int) $this->account($number)->id;
	}

	/** @return AccountingJournal */
	private function journal($code, $nature)
	{
		$journal = new AccountingJournal($this->db);
		if ($journal->fetch(0, (string) $code) <= 0
			|| (int) $journal->nature !== (int) $nature
			|| empty($journal->active)) {
			throw new RuntimeException('Invalid accounting journal for entity '.$this->entity.': '.$code.'.');
		}
		return $journal;
	}

	private function paymentModeCode($sourceLabel)
	{
		if (stripos($sourceLabel, 'transfer') !== false) {
			return (string) $this->config['payment_transfer'];
		}
		if (stripos($sourceLabel, 'cart') !== false || stripos($sourceLabel, 'card') !== false) {
			return (string) $this->config['payment_card'];
		}
		throw new RuntimeException('No Dolibarr payment-mode mapping exists for ZS GO method '.$sourceLabel.'.');
	}

	private function paymentModeId($code)
	{
		$sql = 'SELECT id FROM '.$this->db->prefix().'c_paiement';
		$sql .= " WHERE code='".$this->db->escape($code)."' AND active=1 ORDER BY id LIMIT 1";
		$resql = $this->db->query($sql);
		$row = $resql ? $this->db->fetch_object($resql) : null;
		if (!$row) {
			throw new RuntimeException('Configured Dolibarr payment mode is not active: '.$code.'.');
		}
		return (int) $row->id;
	}

	private function bookkeepingExists($type, $documentId)
	{
		$sql = 'SELECT rowid FROM '.$this->db->prefix().'accounting_bookkeeping';
		$sql .= ' WHERE entity='.$this->entity;
		$sql .= " AND doc_type='".$this->db->escape($type)."'";
		$sql .= ' AND fk_doc='.(int) $documentId.' LIMIT 1';
		$resql = $this->db->query($sql);
		return $resql && $this->db->num_rows($resql) > 0;
	}

	/** @return BookKeeping */
	private function bookkeepingLine($document, $fkDoc, AccountingAccount $account, $amount, $debit, AccountingJournal $journal, $thirdparty, $docType = 'customer_invoice')
	{
		$line = new BookKeeping($this->db);
		$line->doc_date = isset($document->datepaye) ? $document->datepaye : $document->date;
		$line->date_lim_reglement = isset($document->date_lim_reglement) ? $document->date_lim_reglement : 0;
		$line->doc_ref = isset($document->ref) ? (string) $document->ref : (string) $document->num_payment;
		$line->date_creation = dol_now();
		$line->doc_type = $docType;
		$line->fk_doc = $fkDoc > 0 ? (int) $fkDoc : (int) $document->id;
		$line->fk_docdet = $docType === 'bank' ? (int) $line->fk_doc : 0;
		$line->thirdparty_code = (string) ($thirdparty->code_client ?? '');
		$line->subledger_account = (string) ($thirdparty->code_compta_client ?? $thirdparty->code_compta ?? '');
		$line->subledger_label = (string) ($thirdparty->name ?? '');
		$line->numero_compte = (string) $account->account_number;
		$line->label_compte = (string) $account->label;
		$line->label_operation = 'ZS GO '.$line->doc_ref;
		$line->montant = abs((float) $amount);
		$isDebit = $amount >= 0 ? $debit : !$debit;
		$line->sens = $isDebit ? 'D' : 'C';
		$line->debit = $isDebit ? abs((float) $amount) : 0;
		$line->credit = $isDebit ? 0 : abs((float) $amount);
		$line->code_journal = (string) $journal->code;
		$line->journal_label = (string) $journal->label;
		$line->entity = $this->entity;
		return $line;
	}

	/** @param array<int,BookKeeping> $lines */
	private function writeBalancedLines(array $lines, User $user)
	{
		$debit = 0;
		$credit = 0;
		foreach ($lines as $line) {
			$debit += $this->toCents($line->debit);
			$credit += $this->toCents($line->credit);
		}
		if ($debit !== $credit) {
			throw new RuntimeException('Refused to write an unbalanced KreaZSGo accounting transaction.');
		}
		$this->db->begin();
		foreach ($lines as $line) {
			if ($line->create($user) <= 0) {
				$this->db->rollback();
				$details = method_exists($line, 'errorsToString') ? $line->errorsToString() : (string) $line->error;
				if (KreaZSGoAccountingPendingException::matchesBookkeepingError($details)) {
					throw new KreaZSGoAccountingPendingException('Unable to create a KreaZSGo accounting entry: '.$details);
				}
				throw new RuntimeException('Unable to create a KreaZSGo accounting entry: '.$details);
			}
		}
		$this->db->commit();
		return count($lines);
	}

	private function isoDateToDolTime($date)
	{
		$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
		if (!$parsed || $parsed->format('Y-m-d') !== $date) {
			throw new RuntimeException('ZS GO receipt date is invalid.');
		}
		return dol_mktime(12, 0, 0, (int) $parsed->format('m'), (int) $parsed->format('d'), (int) $parsed->format('Y'));
	}

	private function decimal($value)
	{
		$value = trim(str_replace(',', '.', (string) $value));
		if (!preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/', $value)) {
			throw new InvalidArgumentException('Invalid decimal value in KreaZSGo lifecycle data.');
		}
		return $value;
	}

	private function toCents($value)
	{
		return (int) round((float) $value * 100, 0, PHP_ROUND_HALF_UP);
	}
}
