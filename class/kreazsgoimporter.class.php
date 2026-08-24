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

require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once __DIR__.'/kreazsgolifecycle.class.php';

/**
 * Transactional canonical-invoice importer.
 */
class KreaZSGoImporter
{
	/** @var DoliDB */
	private $db;
	/** @var int */
	private $entity;
	/** @var string */
	private $sourceVat;
	/** @var KreaZSGoLifecycle */
	private $lifecycle;

	/**
	 * @param DoliDB $db Database handler
	 * @param int     $entity Active Dolibarr entity
	 * @param string              $sourceVat Configured ZS GO VAT
	 * @param KreaZSGoLifecycle|null $lifecycle Lifecycle service, injectable for isolated tests
	 */
	public function __construct($db, $entity, $sourceVat, $lifecycle = null)
	{
		global $conf;

		$this->db = $db;
		$this->entity = (int) $entity;
		$this->sourceVat = $this->normalizeVat($sourceVat);
		if ($this->entity <= 0 || (int) $conf->entity !== $this->entity) {
			throw new InvalidArgumentException('The importer entity must match the active Dolibarr entity.');
		}
		if (!preg_match('/^[0-9]{9}$/', $this->sourceVat)) {
			throw new InvalidArgumentException('The configured ZS GO VAT identifier is invalid.');
		}
		if ($lifecycle !== null && !($lifecycle instanceof KreaZSGoLifecycle)) {
			throw new InvalidArgumentException('Invalid KreaZSGo lifecycle service.');
		}
		$this->lifecycle = $lifecycle ?: new KreaZSGoLifecycle($db, $this->entity);
	}

	/**
	 * Import or reconcile one canonical invoice through the native Dolibarr lifecycle.
	 *
	 * @param array<string,mixed> $invoice Canonical source invoice
	 * @param User                $user Importing Dolibarr user
	 * @return array{status:string,invoice_id:int,thirdparty_id:int,thirdparty_created:bool,accounting_pending:int}
	 */
	public function importInvoice(array $invoice, $user)
	{
		$this->assertUserPermissions($user);
		$this->validateInvoice($invoice);
		$sourceKind = (string) $invoice['source_kind'];
		$sourceUid = (string) $invoice['source_uid'];
		$invoiceNo = (string) $invoice['invoice_no'];
		$fileSha256 = (string) ($invoice['file_sha256'] ?? '');

		$this->db->begin();
		try {
			$existing = $this->findImport($sourceUid, $invoiceNo, true);
			if ($existing !== null) {
				$this->db->rollback();
				return $this->synchronizeExistingInvoice($existing, $invoice, $user);
			}

			$thirdpartyCreated = false;
			$thirdpartyId = $this->resolveThirdparty($invoice['customer'], $user, $thirdpartyCreated);
			$facture = $this->createDraftInvoice($invoice, $thirdpartyId, $user);
			$this->verifyCreatedInvoice($facture, $invoice);

			$sql = 'INSERT INTO '.$this->db->prefix().'kreazsgo_import (';
			$sql .= 'entity, source_kind, source_vat, source_uid, invoice_no, source_hash, source_status, source_invoice_type,';
			$sql .= ' fk_facture, fk_soc, file_sha256, fk_user_import, date_import';
			$sql .= ') VALUES (';
			$sql .= $this->entity.', ';
			$sql .= "'".$this->db->escape($sourceKind)."', ";
			$sql .= "'".$this->db->escape($this->sourceVat)."', ";
			$sql .= "'".$this->db->escape($sourceUid)."', ";
			$sql .= "'".$this->db->escape($invoiceNo)."', ";
			$sql .= $invoice['source_hash'] !== '' ? "'".$this->db->escape((string) $invoice['source_hash'])."', " : 'NULL, ';
			$sql .= "'".$this->db->escape((string) $invoice['source_status'])."', ";
			$sql .= "'".$this->db->escape((string) $invoice['invoice_type'])."', ";
			$sql .= (int) $facture->id.', '.(int) $thirdpartyId.', ';
			$sql .= $fileSha256 !== '' ? "'".$this->db->escape($fileSha256)."', " : 'NULL, ';
			$sql .= (int) $user->id.", '".$this->db->idate(dol_now())."')";
			if (!$this->db->query($sql)) {
				throw new RuntimeException('Unable to persist the KreaZSGo import audit row: '.$this->db->lasterror());
			}

			$this->db->commit();
			$lifecycleResult = $this->lifecycle->finalize($facture, $invoice, $user);
			return array(
				'status' => 'created',
				'invoice_id' => (int) $facture->id,
				'thirdparty_id' => (int) $thirdpartyId,
				'thirdparty_created' => $thirdpartyCreated,
				'accounting_pending' => (int) ($lifecycleResult['accounting_pending'] ?? 0),
			);
		} catch (Throwable $e) {
			$this->db->rollback();
			dol_syslog('KreaZSGo invoice lifecycle failed for '.$invoiceNo.': '.$e->getMessage(), LOG_ERR);
			throw $e;
		}
	}

	/**
	 * Require the native rights exercised by the complete lifecycle.
	 *
	 * @param User $user Acting user
	 */
	private function assertUserPermissions(User $user)
	{
		$required = array(
			array('kreazsgo', 'invoice', 'import'),
			array('facture', 'creer', null),
			array('facture', 'paiement', null),
			array('produit', 'creer', null),
			array('service', 'creer', null),
			array('banque', 'modifier', null),
			array('accounting', 'bind', 'write'),
			array('accounting', 'mouvements', 'creer'),
		);
		if (getDolGlobalString('MAIN_USE_ADVANCED_PERMS')) {
			$required[] = array('facture', 'invoice_advance', 'validate');
		}
		foreach ($required as $right) {
			if (!$user->hasRight($right[0], $right[1], $right[2])) {
				throw new RuntimeException('The execution user lacks required native permission '.$right[0].'/'.$right[1].($right[2] ? '/'.$right[2] : '').'.');
			}
		}
	}

	/**
	 * Determine whether an imported invoice still needs a source refresh.
	 *
	 * @param string $sourceUid Stable source identifier
	 * @param string $invoiceNo Source invoice number
	 * @param string $sourceStatus Current source status from list API
	 * @return bool
	 */
	public function shouldSynchronize($sourceUid, $invoiceNo, $sourceStatus)
	{
		$sql = 'SELECT k.source_status, f.rowid, f.fk_statut,';
		$sql .= ' (SELECT COUNT(*) FROM '.$this->db->prefix().'facturedet fd';
		$sql .= ' WHERE fd.fk_facture=f.rowid AND (fd.fk_product<=0 OR fd.fk_code_ventilation<=0)) AS unlinked,';
		$sql .= ' (SELECT COUNT(*) FROM '.$this->db->prefix().'accounting_bookkeeping ab';
		$sql .= " WHERE ab.entity=k.entity AND ab.doc_type='customer_invoice' AND ab.fk_doc=f.rowid) AS accounting_lines";
		$sql .= ' FROM '.$this->db->prefix().'kreazsgo_import k';
		$sql .= ' INNER JOIN '.$this->db->prefix().'facture f ON f.rowid=k.fk_facture AND f.entity=k.entity';
		$sql .= ' WHERE k.entity='.$this->entity;
		$sql .= " AND k.source_vat='".$this->db->escape($this->sourceVat)."'";
		$sql .= " AND (k.source_uid='".$this->db->escape($sourceUid)."' OR k.invoice_no='".$this->db->escape($invoiceNo)."') LIMIT 1";
		$resql = $this->db->query($sql);
		$row = $resql ? $this->db->fetch_object($resql) : null;
		if (!$row) {
			return true;
		}
		if ((string) $row->source_status !== (string) $sourceStatus
			|| (int) $row->fk_statut === Facture::STATUS_DRAFT
			|| (int) $row->unlinked > 0
			|| (int) $row->accounting_lines === 0) {
			return true;
		}
		if ((string) $sourceStatus === '7') {
			$invoice = new Facture($this->db);
			return $invoice->fetch((int) $row->rowid) <= 0 || (float) $invoice->getRemainToPay() > 0.005;
		}
		return false;
	}

	/**
	 * Check whether a source invoice is already recorded for this entity.
	 *
	 * @param string $sourceUid Stable source identifier
	 * @param string $invoiceNo Source invoice number
	 * @return bool
	 */
	public function isImported($sourceUid, $invoiceNo)
	{
		if (trim((string) $sourceUid) === '' || trim((string) $invoiceNo) === '') {
			return false;
		}

		return $this->findImport((string) $sourceUid, (string) $invoiceNo, false) !== null;
	}

	/**
	 * List API imports that require a detail refresh outside the date lookback window.
	 *
	 * Unpaid source invoices remain in this list until ZS GO reports them paid. Paid
	 * invoices remain only while their Dolibarr lifecycle is incomplete.
	 *
	 * @param int $limit Hard safety limit
	 * @return array<int,array{source_uid:string,invoice_no:string}>
	 */
	public function listTrackedInvoicesForRefresh($limit = 1000)
	{
		$limit = max(1, min(5000, (int) $limit));
		$sql = 'SELECT k.source_uid, k.invoice_no';
		$sql .= ' FROM '.$this->db->prefix().'kreazsgo_import k';
		$sql .= ' INNER JOIN '.$this->db->prefix().'facture f ON f.rowid=k.fk_facture AND f.entity=k.entity';
		$sql .= ' WHERE k.entity='.$this->entity;
		$sql .= " AND k.source_kind='api'";
		$sql .= " AND k.source_vat='".$this->db->escape($this->sourceVat)."'";
		$sql .= ' AND (';
		$sql .= "k.source_status NOT IN ('7','PAID')";
		$sql .= ' OR f.fk_statut='.Facture::STATUS_DRAFT;
		$sql .= " OR (f.paye=0 AND k.source_status IN ('7','PAID'))";
		$sql .= ' OR EXISTS (SELECT 1 FROM '.$this->db->prefix().'facturedet fd';
		$sql .= ' WHERE fd.fk_facture=f.rowid AND (fd.fk_product<=0 OR fd.fk_code_ventilation<=0))';
		$sql .= ' OR NOT EXISTS (SELECT 1 FROM '.$this->db->prefix().'accounting_bookkeeping ab';
		$sql .= " WHERE ab.entity=k.entity AND ab.doc_type='customer_invoice' AND ab.fk_doc=f.rowid)";
		$sql .= ') ORDER BY k.rowid ASC LIMIT '.($limit + 1);
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Unable to list tracked KreaZSGo invoices: '.$this->db->lasterror());
		}
		$rows = array();
		while ($row = $this->db->fetch_object($resql)) {
			$rows[] = array('source_uid' => (string) $row->source_uid, 'invoice_no' => (string) $row->invoice_no);
		}
		if (count($rows) > $limit) {
			throw new RuntimeException('Tracked KreaZSGo invoice refresh exceeded the '.$limit.' row safety limit.');
		}
		return $rows;
	}

	/**
	 * @param array<string,mixed> $invoice Canonical invoice
	 */
	private function validateInvoice(array $invoice)
	{
		foreach (array('source_kind', 'source_uid', 'invoice_no', 'invoice_type', 'source_status', 'date', 'currency', 'customer', 'lines', 'totals') as $key) {
			if (!array_key_exists($key, $invoice)) {
				throw new InvalidArgumentException('Canonical invoice field is missing: '.$key);
			}
		}

		$sourceKind = (string) $invoice['source_kind'];
		if (!in_array($sourceKind, array('api', 'saft'), true)) {
			throw new InvalidArgumentException('Unsupported invoice source kind.');
		}
		if (trim((string) $invoice['source_uid']) === '' || trim((string) $invoice['invoice_no']) === '') {
			throw new InvalidArgumentException('The source invoice identity is incomplete.');
		}
		if (strlen((string) $invoice['source_uid']) > 255
			|| strlen((string) $invoice['invoice_no']) > 128
			|| strlen((string) ($invoice['source_hash'] ?? '')) > 255) {
			throw new InvalidArgumentException('The source invoice identity exceeds the supported audit length.');
		}
		if (isset($invoice['source_vat']) && $this->normalizeVat($invoice['source_vat']) !== $this->sourceVat) {
			throw new InvalidArgumentException('The source invoice VAT does not match the active entity configuration.');
		}

		$type = strtoupper(trim((string) $invoice['invoice_type']));
		if (!in_array($type, array('FT', 'FS', 'FR', 'NC'), true)) {
			throw new InvalidArgumentException('Unsupported Portuguese invoice type: '.$type);
		}
		$status = strtoupper(trim((string) $invoice['source_status']));
		if ($sourceKind === 'api' && !in_array($status, array('2', '5', '7', 'OPEN', 'FINAL', 'PAID'), true)) {
			throw new InvalidArgumentException('Only open, final, or paid ZS GO invoices can be imported.');
		}
		if ($sourceKind === 'saft' && $status !== 'N') {
			throw new InvalidArgumentException('Only normal SAF-T invoices can be imported; canceled or summary documents are excluded.');
		}
		if (strtoupper((string) $invoice['currency']) !== 'EUR') {
			throw new InvalidArgumentException('Only EUR invoices can be imported.');
		}
		$this->isoDateToDolTime((string) $invoice['date']);
		if (!empty($invoice['due_date'])) {
			$this->isoDateToDolTime((string) $invoice['due_date']);
		}
		if (!is_array($invoice['customer']) || !is_array($invoice['lines']) || empty($invoice['lines']) || !is_array($invoice['totals'])) {
			throw new InvalidArgumentException('The source invoice customer, lines, or totals are incomplete.');
		}
		if (!preg_match('/^[0-9]{9}$/', $this->normalizeVat((string) ($invoice['customer']['vat'] ?? '')))) {
			throw new InvalidArgumentException('The source customer must have a valid nine-digit Portuguese VAT identifier.');
		}

		$lineNetCents = 0;
		foreach ($invoice['lines'] as $line) {
			if (!is_array($line)) {
				throw new InvalidArgumentException('The source invoice contains a malformed line.');
			}
			$qty = (float) $this->decimal($line['quantity'] ?? '0');
			$price = (float) $this->decimal($line['unit_price_ht'] ?? '0');
			$discount = (float) $this->decimal($line['discount_percent'] ?? '0');
			$vat = (float) $this->decimal($line['vat_rate'] ?? '0');
			if ($qty <= 0 || $price < 0 || $discount < 0 || $discount > 100 || $vat < 0 || $vat > 100) {
				throw new InvalidArgumentException('The source invoice contains an invalid quantity, price, discount, or VAT rate.');
			}
			$lineNetCents += $this->toCents($line['net_total'] ?? '0');
		}

		$net = $this->toCents($invoice['totals']['net'] ?? '0');
		$tax = $this->toCents($invoice['totals']['tax'] ?? '0');
		$gross = $this->toCents($invoice['totals']['gross'] ?? '0');
		if ($net < 0 || $tax < 0 || $gross < 0 || $lineNetCents !== $net || $net + $tax !== $gross) {
			throw new InvalidArgumentException('The source invoice monetary evidence does not reconcile exactly.');
		}
	}

	/**
	 * @param string $sourceUid Stable source ID
	 * @param string $invoiceNo Source invoice number
	 * @param bool   $lock Lock row for import transaction
	 * @return array<string,mixed>|null
	 */
	private function findImport($sourceUid, $invoiceNo, $lock)
	{
		$sql = 'SELECT rowid, fk_facture, fk_soc, source_status FROM '.$this->db->prefix().'kreazsgo_import';
		$sql .= ' WHERE entity='.$this->entity;
		$sql .= " AND source_vat='".$this->db->escape($this->sourceVat)."'";
		$sql .= " AND (source_uid='".$this->db->escape($sourceUid)."' OR invoice_no='".$this->db->escape($invoiceNo)."')";
		$sql .= ' ORDER BY rowid ASC LIMIT 1';
		if ($lock) {
			$sql .= ' FOR UPDATE';
		}
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Unable to check KreaZSGo import idempotency: '.$this->db->lasterror());
		}
		$row = $this->db->fetch_object($resql);
		return $row ? (array) $row : null;
	}

	/**
	 * @param array<string,string> $customer Canonical customer
	 * @param User                 $user User
	 * @param bool                 $created Output creation flag
	 * @return int
	 */
	private function resolveThirdparty(array $customer, $user, &$created)
	{
		$vat = $this->normalizeVat((string) ($customer['vat'] ?? ''));
		$entities = getEntity('societe');
		$sql = 'SELECT rowid, entity, tva_intra FROM '.$this->db->prefix().'societe';
		$sql .= ' WHERE entity IN ('.$entities.') AND tva_intra IS NOT NULL AND tva_intra<>\'\'';
		$sql .= ' ORDER BY CASE WHEN entity='.$this->entity.' THEN 0 ELSE 1 END, rowid ASC';
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Unable to resolve the source customer: '.$this->db->lasterror());
		}
		$matches = array();
		while ($row = $this->db->fetch_object($resql)) {
			if ($this->normalizeVat((string) $row->tva_intra) === $vat) {
				$matches[] = array('rowid' => (int) $row->rowid, 'entity' => (int) $row->entity);
			}
		}
		foreach ($matches as $match) {
			if ($match['entity'] === $this->entity) {
				$created = false;
				return $match['rowid'];
			}
		}
		if (count($matches) === 1) {
			$created = false;
			return $matches[0]['rowid'];
		}
		if (count($matches) > 1) {
			throw new RuntimeException('The customer VAT matches multiple shared third parties; resolve the ambiguity before importing.');
		}

		$thirdparty = new Societe($this->db);
		$thirdparty->entity = $this->entity;
		$thirdparty->name = trim((string) ($customer['name'] ?? 'ZS GO customer'));
		$thirdparty->client = 1;
		$thirdparty->code_client = -1;
		$thirdparty->tva_intra = 'PT'.$vat;
		$thirdparty->address = trim((string) ($customer['address'] ?? ''));
		$thirdparty->zip = trim((string) ($customer['zip'] ?? ''));
		$thirdparty->town = trim((string) ($customer['town'] ?? ''));
		$thirdparty->email = trim((string) ($customer['email'] ?? ''));
		$countryCode = strtoupper(trim((string) ($customer['country'] ?? 'PT')));
		$thirdparty->country_id = $this->countryId($countryCode);
		$id = $thirdparty->create($user);
		if ($id <= 0) {
			throw new RuntimeException('Unable to create the source customer: '.$thirdparty->error);
		}
		$created = true;
		return (int) $id;
	}

	/**
	 * @param array<string,mixed> $invoice Canonical invoice
	 * @param int                 $thirdpartyId Customer ID
	 * @param User                $user User
	 * @return Facture
	 */
	private function createDraftInvoice(array $invoice, $thirdpartyId, $user)
	{
		$type = strtoupper((string) $invoice['invoice_type']) === 'NC' ? Facture::TYPE_CREDIT_NOTE : Facture::TYPE_STANDARD;
		$facture = new Facture($this->db);
		$facture->entity = $this->entity;
		$facture->socid = (int) $thirdpartyId;
		$facture->type = $type;
		$facture->date = $this->isoDateToDolTime((string) $invoice['date']);
		$facture->date_lim_reglement = !empty($invoice['due_date']) ? $this->isoDateToDolTime((string) $invoice['due_date']) : $facture->date;
		$facture->ref_client = (string) $invoice['invoice_no'];
		$facture->ref_ext = (string) $invoice['source_uid'];
		$facture->multicurrency_code = 'EUR';
		$facture->multicurrency_tx = 1;
		$notes = array(
			'Imported from ZS GO through the native invoice lifecycle.',
			'Source document: '.(string) $invoice['invoice_no'],
			'Source identifier: '.(string) $invoice['source_uid'],
			'Source status: '.(string) $invoice['source_status'],
		);
		if (!empty($invoice['source_hash'])) {
			$notes[] = 'Fiscal hash: '.(string) $invoice['source_hash'];
		}
		$facture->note_private = implode("\n", $notes);

		$id = $facture->create($user);
		if ($id <= 0) {
			throw new RuntimeException('Unable to create the Dolibarr invoice draft: '.$facture->error);
		}
		if ($facture->fetch_thirdparty() <= 0) {
			throw new RuntimeException('Unable to load the invoice customer after draft creation.');
		}

		$this->lifecycle->addSourceLines($facture, $invoice);

		if ($facture->fetch((int) $facture->id) <= 0) {
			throw new RuntimeException('Unable to reload the created Dolibarr invoice.');
		}
		return $facture;
	}

	/**
	 * Synchronize a previously imported draft or source-status transition.
	 *
	 * @param array<string,mixed> $existing Existing audit row
	 * @param array<string,mixed> $source Canonical invoice
	 * @param User                $user Acting user
	 * @return array{status:string,invoice_id:int,thirdparty_id:int,thirdparty_created:bool,accounting_pending:int}
	 */
	private function synchronizeExistingInvoice(array $existing, array $source, User $user)
	{
		$invoice = new Facture($this->db);
		if ($invoice->fetch((int) $existing['fk_facture']) <= 0 || (int) $invoice->entity !== $this->entity) {
			throw new RuntimeException('The existing KreaZSGo invoice is missing or belongs to another entity.');
		}
		$linesChanged = $this->lifecycle->synchronizeDraftLines($invoice, $source, $user);
		$result = $this->lifecycle->finalize($invoice, $source, $user);
		$statusChanged = (string) ($existing['source_status'] ?? '') !== (string) $source['source_status'];
		$sql = 'UPDATE '.$this->db->prefix().'kreazsgo_import SET';
		$sql .= " source_status='".$this->db->escape((string) $source['source_status'])."'";
		$sql .= ' WHERE rowid='.(int) $existing['rowid'].' AND entity='.$this->entity;
		if (!$this->db->query($sql)) {
			throw new RuntimeException('Unable to update the KreaZSGo source status: '.$this->db->lasterror());
		}
		$completedLifecycleSteps = (int) ($result['validated'] ?? 0)
			+ (int) ($result['payments'] ?? 0)
			+ (int) ($result['bank_entries'] ?? 0)
			+ (int) ($result['accounting_entries'] ?? 0);
		$changed = $linesChanged || $statusChanged || $completedLifecycleSteps > 0;
		return array(
			'status' => $changed ? 'updated' : 'duplicate',
			'invoice_id' => (int) $invoice->id,
			'thirdparty_id' => (int) $existing['fk_soc'],
			'thirdparty_created' => false,
			'accounting_pending' => (int) ($result['accounting_pending'] ?? 0),
		);
	}

	/**
	 * @param Facture             $facture Created invoice
	 * @param array<string,mixed> $source Canonical invoice
	 */
	private function verifyCreatedInvoice(Facture $facture, array $source)
	{
		if ((int) $facture->entity !== $this->entity || (int) $facture->status !== Facture::STATUS_DRAFT) {
			throw new RuntimeException('The created invoice escaped the target entity or draft lifecycle.');
		}
		$expectedNet = $this->toCents($source['totals']['net']);
		$expectedTax = $this->toCents($source['totals']['tax']);
		$expectedGross = $this->toCents($source['totals']['gross']);
		if ($this->toCents($facture->total_ht) !== $expectedNet
			|| $this->toCents($facture->total_tva) !== $expectedTax
			|| $this->toCents($facture->total_ttc) !== $expectedGross) {
			throw new RuntimeException('Dolibarr invoice totals do not match the exact source totals; the import was rolled back.');
		}

		$lineNet = 0;
		foreach ($facture->lines as $line) {
			$lineNet += $this->toCents($line->total_ht);
		}
		if ($lineNet !== $expectedNet) {
			throw new RuntimeException('Dolibarr invoice line totals do not reconcile with the source header; the import was rolled back.');
		}
	}

	/**
	 * @param string $code ISO country code
	 * @return int
	 */
	private function countryId($code)
	{
		if (!preg_match('/^[A-Z]{2}$/', $code)) {
			return 0;
		}
		$sql = 'SELECT rowid FROM '.$this->db->prefix().'c_country';
		$sql .= " WHERE code='".$this->db->escape($code)."' AND active=1 LIMIT 1";
		$resql = $this->db->query($sql);
		$row = $resql ? $this->db->fetch_object($resql) : null;
		return $row ? (int) $row->rowid : 0;
	}

	/**
	 * @param string $date YYYY-MM-DD
	 * @return int
	 */
	private function isoDateToDolTime($date)
	{
		$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
		if (!$parsed || $parsed->format('Y-m-d') !== $date) {
			throw new InvalidArgumentException('The source invoice contains an invalid date.');
		}
		return dol_mktime(12, 0, 0, (int) $parsed->format('m'), (int) $parsed->format('d'), (int) $parsed->format('Y'));
	}

	/**
	 * Convert decimal monetary input to cents using commercial half-up rounding.
	 *
	 * @param mixed $value Decimal value
	 * @return int
	 */
	private function toCents($value)
	{
		$value = $this->decimal($value);
		$negative = isset($value[0]) && $value[0] === '-';
		if ($negative) {
			$value = substr($value, 1);
		}
		$parts = explode('.', $value, 2);
		$whole = ltrim($parts[0], '0');
		$whole = $whole === '' ? '0' : $whole;
		$fraction = str_pad($parts[1] ?? '', 3, '0');
		$cents = ((int) $whole * 100) + (int) substr($fraction, 0, 2);
		if ((int) $fraction[2] >= 5) {
			$cents++;
		}
		return $negative ? -$cents : $cents;
	}

	/**
	 * @param mixed $value Decimal value
	 * @return string
	 */
	private function decimal($value)
	{
		$value = trim(str_replace(',', '.', (string) $value));
		if (!preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/', $value)) {
			throw new InvalidArgumentException('Invalid decimal value in source invoice.');
		}
		return $value;
	}

	/**
	 * @param string $value VAT identifier
	 * @return string
	 */
	private function normalizeVat($value)
	{
		$value = strtoupper(trim((string) $value));
		$value = preg_replace('/^PT/', '', $value);
		return preg_replace('/\D+/', '', $value);
	}
}
