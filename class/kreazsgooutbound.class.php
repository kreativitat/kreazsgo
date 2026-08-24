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

require_once __DIR__.'/kreazsgoclient.class.php';

/**
 * Permanent conflict that requires an operator decision before any retry.
 */
class KreaZSGoOutboundConflictException extends RuntimeException
{
}

/**
 * Signals that a remote create was attempted and therefore must never enter normal retry.
 */
class KreaZSGoOutboundWriteAttemptedException extends RuntimeException
{
}

/**
 * Transactional payment outbox and post-commit ZS GO receipt worker.
 */
class KreaZSGoOutboundPayment
{
	const STATUS_PENDING = 'pending';
	const STATUS_PROCESSING = 'processing';
	const STATUS_RETRY = 'retry';
	const STATUS_RECONCILE = 'reconcile';
	const STATUS_SUCCEEDED = 'succeeded';
	const STATUS_CONFLICT = 'conflict';
	const STATUS_CANCELED = 'canceled';
	const MAX_BATCH = 20;
	const PROCESSING_TIMEOUT = 900;

	/** @var DoliDB */
	private $db;
	/** @var int */
	private $entity;
	/** @var string */
	private $sourceVat;
	/** @var KreaZSGoClient|null */
	private $client;

	/**
	 * @param DoliDB                  $db Database handler
	 * @param int                     $entity Active entity
	 * @param string                  $sourceVat Entity ZS GO VAT
	 * @param KreaZSGoClient|null     $client Injectable API client
	 */
	public function __construct($db, $entity, $sourceVat, $client = null)
	{
		global $conf;

		$this->db = $db;
		$this->entity = (int) $entity;
		$this->sourceVat = preg_replace('/\D+/', '', (string) $sourceVat);
		$this->client = $client;
		if ($this->entity <= 0 || (int) $conf->entity !== $this->entity || !preg_match('/^[0-9]{9}$/', $this->sourceVat)) {
			throw new InvalidArgumentException('Invalid KreaZSGo outbound entity or source VAT.');
		}
	}

	/**
	 * Enqueue imported-invoice allocations inside Dolibarr's payment transaction.
	 *
	 * @param int  $paymentId Native customer-payment ID
	 * @param User $user Acting user
	 * @return int One when queued, zero when out of scope
	 */
	public function enqueue($paymentId, User $user)
	{
		$paymentId = (int) $paymentId;
		if ($paymentId <= 0 || empty($user->id)) {
			throw new InvalidArgumentException('A persisted payment and acting user are required.');
		}
		$sql = 'SELECT p.rowid, p.ext_payment_site';
		$sql .= ' FROM '.$this->db->prefix().'paiement p';
		$sql .= ' WHERE p.rowid='.$paymentId.' AND p.entity='.$this->entity.' LIMIT 1';
		$resql = $this->db->query($sql);
		$payment = $resql ? $this->db->fetch_object($resql) : null;
		if (!$payment) {
			throw new RuntimeException('Unable to reload the customer payment in the active entity.');
		}
		if ((string) $payment->ext_payment_site === 'kreazsgo') {
			return 0;
		}

		$sql = 'SELECT pf.fk_facture, pf.amount, k.source_uid, k.invoice_no';
		$sql .= ' FROM '.$this->db->prefix().'paiement_facture pf';
		$sql .= ' INNER JOIN '.$this->db->prefix().'facture f ON f.rowid=pf.fk_facture AND f.entity='.$this->entity;
		$sql .= ' INNER JOIN '.$this->db->prefix().'kreazsgo_import k ON k.fk_facture=f.rowid AND k.entity=f.entity';
		$sql .= ' WHERE pf.fk_paiement='.$paymentId;
		$sql .= " AND k.source_kind='api'";
		$sql .= " AND k.source_vat='".$this->db->escape($this->sourceVat)."'";
		$sql .= ' ORDER BY pf.fk_facture';
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Unable to resolve KreaZSGo payment allocations: '.$this->db->lasterror());
		}
		$lines = array();
		while ($row = $this->db->fetch_object($resql)) {
			$amount = (float) price2num($row->amount, 'MT');
			if ($amount <= 0) {
				throw new RuntimeException('KreaZSGo cannot export a zero or negative customer-payment allocation.');
			}
			$lines[] = array(
				'fk_facture' => (int) $row->fk_facture,
				'source_uid' => (string) $row->source_uid,
				'invoice_no' => (string) $row->invoice_no,
				'amount' => $amount,
			);
		}
		if (empty($lines)) {
			return 0;
		}

		$sql = 'SELECT rowid FROM '.$this->db->prefix().'kreazsgo_outbound_payment';
		$sql .= ' WHERE entity='.$this->entity.' AND fk_paiement='.$paymentId.' LIMIT 1';
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Unable to check the KreaZSGo payment outbox: '.$this->db->lasterror());
		}
		if ($this->db->num_rows($resql) > 0) {
			return 0;
		}

		$now = $this->db->idate(dol_now());
		$sql = 'INSERT INTO '.$this->db->prefix().'kreazsgo_outbound_payment';
		$sql .= ' (entity, source_vat, fk_paiement, fk_user_creat, status, attempts, next_attempt, date_creation) VALUES (';
		$sql .= $this->entity.", '".$this->db->escape($this->sourceVat)."', ".$paymentId.', '.(int) $user->id;
		$sql .= ", '".self::STATUS_PENDING."', 0, '".$now."', '".$now."')";
		if (!$this->db->query($sql)) {
			throw new RuntimeException('Unable to enqueue the KreaZSGo payment: '.$this->db->lasterror());
		}
		$outboundId = (int) $this->db->last_insert_id($this->db->prefix().'kreazsgo_outbound_payment');
		foreach ($lines as $line) {
			$sql = 'INSERT INTO '.$this->db->prefix().'kreazsgo_outbound_payment_line';
			$sql .= ' (entity, fk_outbound, fk_paiement, fk_facture, source_invoice_uid, source_invoice_no, amount, date_creation) VALUES (';
			$sql .= $this->entity.', '.$outboundId.', '.$paymentId.', '.(int) $line['fk_facture'].', ';
			$sql .= "'".$this->db->escape($line['source_uid'])."', '".$this->db->escape($line['invoice_no'])."', ";
			$sql .= price2num($line['amount'], 'MT').", '".$now."')";
			if (!$this->db->query($sql)) {
				throw new RuntimeException('Unable to enqueue a KreaZSGo payment allocation: '.$this->db->lasterror());
			}
		}

		return 1;
	}

	/**
	 * Cancel an unsent outbox item or block deletion once the remote result may exist.
	 *
	 * @param int $paymentId Native customer-payment ID
	 * @return int Zero when deletion may proceed
	 */
	public function guardDeletion($paymentId)
	{
		$sql = 'SELECT rowid, status FROM '.$this->db->prefix().'kreazsgo_outbound_payment';
		$sql .= ' WHERE entity='.$this->entity.' AND fk_paiement='.(int) $paymentId.' LIMIT 1 FOR UPDATE';
		$resql = $this->db->query($sql);
		$row = $resql ? $this->db->fetch_object($resql) : null;
		if (!$resql) {
			throw new RuntimeException('Unable to inspect the KreaZSGo payment outbox before deletion.');
		}
		if (!$row || (string) $row->status === self::STATUS_CANCELED) {
			return 0;
		}
		if (in_array((string) $row->status, array(self::STATUS_PENDING, self::STATUS_RETRY), true)) {
			$sql = 'UPDATE '.$this->db->prefix().'kreazsgo_outbound_payment';
			$sql .= " SET status='".self::STATUS_CANCELED."', next_attempt=NULL, last_error='Dolibarr payment deleted before ZS GO export.'";
			$sql .= ' WHERE rowid='.(int) $row->rowid.' AND entity='.$this->entity;
			if (!$this->db->query($sql)) {
				throw new RuntimeException('Unable to cancel the KreaZSGo payment outbox item.');
			}
			return 0;
		}

		throw new RuntimeException('This payment cannot be deleted because its ZS GO receipt was created or may already exist. Reconcile it first.');
	}

	/**
	 * Process a bounded batch after native payment transactions have committed.
	 *
	 * @param User $user Cron execution user
	 * @return array<string,int>
	 */
	public function processQueue(User $user)
	{
		if (!$user->hasRight('kreazsgo', 'payment', 'export')) {
			throw new RuntimeException('The execution user lacks KreaZSGo outbound-payment permission.');
		}
		$this->recoverStaleClaims();
		$summary = array('processed' => 0, 'succeeded' => 0, 'retry' => 0, 'reconcile' => 0, 'conflict' => 0);
		for ($i = 0; $i < self::MAX_BATCH; $i++) {
			$item = $this->claimNext();
			if ($item === null) {
				break;
			}
			$summary['processed']++;
			try {
				$result = $this->processClaim($item);
				$summary[$result]++;
			} catch (KreaZSGoOutboundConflictException $e) {
				$this->markState((int) $item->rowid, self::STATUS_CONFLICT, $e->getMessage());
				$summary['conflict']++;
			} catch (KreaZSGoOutboundWriteAttemptedException $e) {
				$this->markReconcileAfterWrite((int) $item->rowid, '', $e->getMessage());
				$summary['reconcile']++;
			} catch (Throwable $e) {
				$this->markRetry((int) $item->rowid, (int) $item->attempts, $e->getMessage());
				$summary['retry']++;
			}
		}

		return $summary;
	}

	/** @return object|null */
	private function claimNext()
	{
		$this->db->begin();
		$sql = 'SELECT rowid, fk_paiement, attempts, status, zsgo_receipt_uid FROM '.$this->db->prefix().'kreazsgo_outbound_payment';
		$sql .= ' WHERE entity='.$this->entity;
		$sql .= " AND status IN ('".self::STATUS_PENDING."','".self::STATUS_RETRY."','".self::STATUS_RECONCILE."')";
		$sql .= " AND (next_attempt IS NULL OR next_attempt<='".$this->db->idate(dol_now())."')";
		$sql .= ' ORDER BY date_creation, rowid LIMIT 1 FOR UPDATE';
		$resql = $this->db->query($sql);
		$item = $resql ? $this->db->fetch_object($resql) : null;
		if (!$resql) {
			$this->db->rollback();
			throw new RuntimeException('Unable to claim the KreaZSGo payment outbox.');
		}
		if (!$item) {
			$this->db->commit();
			return null;
		}
		$previousStatus = (string) $item->status;
		$sql = 'UPDATE '.$this->db->prefix().'kreazsgo_outbound_payment SET';
		$sql .= " status='".self::STATUS_PROCESSING."', attempts=attempts+1, last_attempt='".$this->db->idate(dol_now())."', next_attempt=NULL";
		$sql .= ' WHERE rowid='.(int) $item->rowid.' AND entity='.$this->entity;
		if (!$this->db->query($sql)) {
			$this->db->rollback();
			throw new RuntimeException('Unable to persist the KreaZSGo payment claim.');
		}
		$this->db->commit();
		$item->attempts = (int) $item->attempts + 1;
		$item->previous_status = $previousStatus;

		return $item;
	}

	/**
	 * @param object $item Claimed outbox row
	 * @return string Summary key
	 */
	private function processClaim($item)
	{
		$prepared = $this->preparePayment((int) $item->rowid, (int) $item->fk_paiement);
		if ((string) $item->previous_status === self::STATUS_RECONCILE && trim((string) $item->zsgo_receipt_uid) !== '') {
			try {
				$receipt = $this->getClient()->fetchCustomerReceipt((string) $item->zsgo_receipt_uid);
				$this->completeReceipt((int) $item->rowid, $prepared, $receipt);
				return self::STATUS_SUCCEEDED;
			} catch (Throwable $e) {
				$this->markState((int) $item->rowid, self::STATUS_RECONCILE, 'The known ZS GO receipt could not yet be verified: '.$e->getMessage());
				return self::STATUS_RECONCILE;
			}
		}
		$existing = $this->findMarkedReceipt($prepared);
		if ($existing !== null) {
			$this->completeReceipt((int) $item->rowid, $prepared, $existing);
			return self::STATUS_SUCCEEDED;
		}
		if ((string) $item->previous_status === self::STATUS_RECONCILE) {
			$this->markState((int) $item->rowid, self::STATUS_RECONCILE, 'The prior ZS GO write result is still ambiguous; no matching receipt was found.');
			return self::STATUS_RECONCILE;
		}
		$prepared['documents'] = $this->prepareDocuments($prepared['customer_uid'], $prepared['lines']);

		$options = $this->getClient()->getReceiptOptions();
		$this->validateConfiguredOptions($options, $prepared['payment_method_uid']);
		$simulation = $this->getClient()->simulateCustomerReceipt($prepared['documents']);
		$this->assertSuccessfulResponse($simulation, 'simulation');
		$simulatedTotal = $this->responseAmount($simulation);
		if ($simulatedTotal === null || abs($simulatedTotal - $prepared['total']) > 0.005) {
			throw new RuntimeException('ZS GO receipt simulation did not reconcile to the Dolibarr payment allocation total.');
		}

		$payload = array(
			'client_id' => $prepared['customer_uid'],
			'nome' => $prepared['customer_name'],
			'clientes_nif' => $prepared['customer_vat'],
			'email' => $prepared['customer_email'],
			'series' => getDolGlobalString('KREAZSGO_OUTBOUND_RECEIPT_SERIES_ID'),
			'doc_type' => getDolGlobalString('KREAZSGO_OUTBOUND_RECEIPT_TYPE_ID'),
			'date' => $prepared['date'],
			'tipo_pagamento' => $prepared['payment_method_uid'],
			'coin' => 'EUR',
			'obs' => $prepared['marker'],
			'total' => $this->decimal($prepared['total']),
			'desconto_tipo' => 0,
			'desconto' => 0,
			'documents' => json_encode($prepared['documents']),
			'page' => 'customers',
		);
		if ($payload['documents'] === false) {
			throw new RuntimeException('Unable to encode ZS GO receipt allocations.');
		}
		$payloadHash = hash('sha256', json_encode($payload));
		$this->persistPayloadHash((int) $item->rowid, $payloadHash);

		try {
			$response = $this->getClient()->createCustomerReceipt($payload);
			$this->assertSuccessfulResponse($response, 'creation');
			$receiptId = $this->responseIdentifier($response);
			try {
				$this->markReconcileAfterWrite((int) $item->rowid, $receiptId, 'ZS GO receipt write completed; final readback is pending.');
			} catch (Throwable $e) {
				throw new KreaZSGoOutboundWriteAttemptedException('ZS GO receipt write was attempted, but its local reconciliation state could not be persisted: '.$e->getMessage());
			}
		} catch (KreaZSGoOutboundWriteAttemptedException $e) {
			throw $e;
		} catch (Throwable $e) {
			try {
				$this->markReconcileAfterWrite((int) $item->rowid, '', 'Ambiguous ZS GO receipt write result: '.$e->getMessage());
			} catch (Throwable $persistError) {
				throw new KreaZSGoOutboundWriteAttemptedException('ZS GO receipt write was attempted and its result is ambiguous; local reconciliation state also failed: '.$persistError->getMessage());
			}
			return self::STATUS_RECONCILE;
		}
		if ($receiptId === '') {
			return self::STATUS_RECONCILE;
		}

		try {
			$receipt = $this->getClient()->fetchCustomerReceipt($receiptId);
			$this->completeReceipt((int) $item->rowid, $prepared, $receipt);
			return self::STATUS_SUCCEEDED;
		} catch (Throwable $e) {
			$this->markReconcileAfterWrite((int) $item->rowid, $receiptId, 'ZS GO receipt readback failed: '.$e->getMessage());
			return self::STATUS_RECONCILE;
		}
	}

	/** @return array<string,mixed> */
	private function preparePayment($outboundId, $paymentId)
	{
		$sql = 'SELECT p.rowid, p.datep, p.amount, p.ext_payment_site, cp.code AS payment_code';
		$sql .= ' FROM '.$this->db->prefix().'paiement p';
		$sql .= ' INNER JOIN '.$this->db->prefix().'c_paiement cp ON cp.id=p.fk_paiement AND cp.active=1';
		$sql .= ' WHERE p.rowid='.$paymentId.' AND p.entity='.$this->entity.' LIMIT 1';
		$resql = $this->db->query($sql);
		$payment = $resql ? $this->db->fetch_object($resql) : null;
		if (!$payment || (string) $payment->ext_payment_site === 'kreazsgo') {
			throw new KreaZSGoOutboundConflictException('The queued Dolibarr payment is missing, inactive, or originated in ZS GO.');
		}
		$sql = 'SELECT l.rowid, l.fk_facture, l.source_invoice_uid, l.source_invoice_no, l.amount, pf.amount AS current_amount';
		$sql .= ' FROM '.$this->db->prefix().'kreazsgo_outbound_payment_line l';
		$sql .= ' INNER JOIN '.$this->db->prefix().'paiement_facture pf ON pf.fk_paiement=l.fk_paiement AND pf.fk_facture=l.fk_facture';
		$sql .= ' WHERE l.entity='.$this->entity.' AND l.fk_outbound='.$outboundId.' AND l.fk_paiement='.$paymentId;
		$sql .= ' ORDER BY l.rowid';
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Unable to load KreaZSGo outbound payment allocations.');
		}
		$lines = array();
		$total = 0.0;
		$customer = null;
		while ($line = $this->db->fetch_object($resql)) {
			$amount = (float) price2num($line->amount, 'MT');
			if ($amount <= 0 || abs((float) $line->current_amount - $amount) > 0.005) {
				throw new KreaZSGoOutboundConflictException('A queued Dolibarr payment allocation changed after it was captured.');
			}
			$invoice = $this->getClient()->fetchInvoice((string) $line->source_invoice_uid);
			if ($customer === null) {
				$customer = $invoice['customer'];
			} elseif ((string) $customer['source_uid'] !== (string) $invoice['customer']['source_uid']) {
				throw new KreaZSGoOutboundConflictException('One Dolibarr payment cannot create a ZS GO receipt for multiple customers.');
			}
			$lines[] = array(
				'rowid' => (int) $line->rowid,
				'fk_facture' => (int) $line->fk_facture,
				'source_uid' => (string) $line->source_invoice_uid,
				'source_no' => (string) $line->source_invoice_no,
				'series' => (string) $invoice['source_series'],
				'number' => (string) $invoice['source_number'],
				'amount' => $amount,
				'receipts' => (array) ($invoice['receipts'] ?? array()),
			);
			$total += $amount;
		}
		if (empty($lines) || !is_array($customer) || trim((string) ($customer['source_uid'] ?? '')) === '') {
			throw new KreaZSGoOutboundConflictException('The queued invoice has no stable ZS GO customer identifier.');
		}

		$paymentCode = (string) $payment->payment_code;
		if ($paymentCode === getDolGlobalString('KREAZSGO_PAYMENT_MODE_TRANSFER')) {
			$methodUid = getDolGlobalString('KREAZSGO_OUTBOUND_PAYMENT_METHOD_TRANSFER_ID');
		} elseif ($paymentCode === getDolGlobalString('KREAZSGO_PAYMENT_MODE_CARD')) {
			$methodUid = getDolGlobalString('KREAZSGO_OUTBOUND_PAYMENT_METHOD_CARD_ID');
		} else {
			throw new KreaZSGoOutboundConflictException('No outbound ZS GO mapping exists for Dolibarr payment mode '.$paymentCode.'.');
		}

		return array(
			'marker' => 'KreaZSGo:'.$this->entity.':payment:'.$paymentId,
			'date' => substr((string) $payment->datep, 0, 10),
			'total' => (float) price2num($total, 'MT'),
			'customer_uid' => (string) $customer['source_uid'],
			'customer_name' => (string) $customer['name'],
			'customer_vat' => (string) $customer['vat'],
			'customer_email' => (string) $customer['email'],
			'payment_method_uid' => $methodUid,
			'lines' => $lines,
			'documents' => array(),
		);
	}

	/**
	 * Resolve each queued allocation against the current ZS GO pending balance.
	 *
	 * @param string                         $customerUid Stable customer identifier
	 * @param array<int,array<string,mixed>> $lines Queued allocations
	 * @return array<int,array<string,mixed>>
	 */
	private function prepareDocuments($customerUid, array $lines)
	{
		$pending = $this->getClient()->listPendingCustomerDocuments($customerUid);
		$documents = array();
		foreach ($lines as $line) {
			$matches = array();
			foreach ($pending as $document) {
				$idMatch = trim((string) ($document['id'] ?? '')) === $line['source_uid'];
				$code = trim((string) ($document['codename'] ?? $document['codname'] ?? ''));
				$seriesMatch = trim((string) ($document['serie'] ?? '')) === $line['series']
					&& trim((string) ($document['numero'] ?? '')) === $line['number'];
				if ($idMatch || $code === $line['source_no'] || $seriesMatch) {
					$matches[] = $document;
				}
			}
			if (count($matches) !== 1) {
				throw new KreaZSGoOutboundConflictException('ZS GO pending-document matching is missing or ambiguous for '.$line['source_no'].'.');
			}
			$pendingAmount = (float) price2num($matches[0]['total_pendente'] ?? '0', 'MT');
			if ($pendingAmount + 0.005 < $line['amount']) {
				throw new KreaZSGoOutboundConflictException('ZS GO pending balance is lower than the Dolibarr allocation for '.$line['source_no'].'.');
			}
			$document = $matches[0];
			$document['key'] = (string) ($document['documento'] ?? 'document').'-'.(string) ($document['id'] ?? $line['source_uid']);
			$document['punit'] = $this->decimal($line['amount']);
			$document['selected'] = true;
			$documents[] = $document;
		}
		return $documents;
	}

	/** @return array<string,mixed>|null */
	private function findMarkedReceipt(array $prepared)
	{
		$ids = array();
		foreach ($prepared['lines'] as $line) {
			foreach ($line['receipts'] as $receipt) {
				if (trim((string) ($receipt['observations'] ?? '')) === $prepared['marker']) {
					$ids[(string) $receipt['source_uid']] = true;
				}
			}
		}
		if (count($ids) > 1) {
			throw new KreaZSGoOutboundConflictException('Multiple ZS GO receipts contain the same Dolibarr idempotency marker.');
		}
		if (count($ids) === 1) {
			return $this->getClient()->fetchCustomerReceipt((string) key($ids));
		}
		return null;
	}

	private function completeReceipt($outboundId, array $prepared, array $receipt)
	{
		if (trim((string) ($receipt['observations'] ?? '')) !== $prepared['marker']
			|| (string) ($receipt['customer_uid'] ?? '') !== $prepared['customer_uid']
			|| (string) ($receipt['payment_method_uid'] ?? '') !== $prepared['payment_method_uid']
			|| (string) ($receipt['date'] ?? '') !== $prepared['date']
			|| abs((float) ($receipt['total'] ?? 0) - $prepared['total']) > 0.005) {
			throw new KreaZSGoOutboundConflictException('ZS GO receipt readback does not match the queued Dolibarr payment.');
		}
		$receiptId = trim((string) ($receipt['source_uid'] ?? ''));
		if ($receiptId === '') {
			throw new KreaZSGoOutboundConflictException('ZS GO receipt readback has no stable identifier.');
		}
		$resolved = array();
		foreach ($prepared['lines'] as $line) {
			$matches = array();
			foreach ((array) ($receipt['allocations'] ?? array()) as $allocation) {
				if ((string) ($allocation['source_series'] ?? '') === $line['series']
					&& (string) ($allocation['source_number'] ?? '') === $line['number']) {
					$matches[] = $allocation;
				}
			}
			if (count($matches) !== 1 || abs((float) $matches[0]['amount'] - $line['amount']) > 0.005) {
				throw new KreaZSGoOutboundConflictException('ZS GO receipt allocation readback does not match '.$line['source_no'].'.');
			}
			$resolved[] = array('rowid' => $line['rowid'], 'allocation_uid' => (string) $matches[0]['allocation_uid']);
		}

		$this->db->begin();
		foreach ($resolved as $line) {
			$sql = 'UPDATE '.$this->db->prefix().'kreazsgo_outbound_payment_line SET';
			$sql .= " zsgo_receipt_uid='".$this->db->escape($receiptId)."'";
			$sql .= ", zsgo_allocation_uid='".$this->db->escape($line['allocation_uid'])."'";
			$sql .= ' WHERE rowid='.(int) $line['rowid'].' AND entity='.$this->entity;
			if (!$this->db->query($sql)) {
				$this->db->rollback();
				throw new RuntimeException('Unable to persist a ZS GO receipt allocation readback.');
			}
		}
		$sql = 'UPDATE '.$this->db->prefix().'kreazsgo_outbound_payment SET';
		$sql .= " status='".self::STATUS_SUCCEEDED."', zsgo_receipt_uid='".$this->db->escape($receiptId)."'";
		$sql .= ", zsgo_receipt_no='".$this->db->escape((string) ($receipt['receipt_no'] ?? ''))."'";
		$sql .= ", date_success='".$this->db->idate(dol_now())."', next_attempt=NULL, last_error=NULL";
		$sql .= ' WHERE rowid='.(int) $outboundId.' AND entity='.$this->entity;
		if (!$this->db->query($sql)) {
			$this->db->rollback();
			throw new RuntimeException('Unable to complete the KreaZSGo payment outbox item.');
		}
		$this->db->commit();
	}

	private function validateConfiguredOptions(array $options, $paymentMethodUid)
	{
		$seriesId = getDolGlobalString('KREAZSGO_OUTBOUND_RECEIPT_SERIES_ID');
		$typeId = getDolGlobalString('KREAZSGO_OUTBOUND_RECEIPT_TYPE_ID');
		if (!$this->optionExists($options['series'], $seriesId)) {
			throw new RuntimeException('The configured ZS GO outbound receipt series is unavailable.');
		}
		if (!$this->optionExists($options['document_types'], $typeId, 'RC')) {
			throw new RuntimeException('The configured ZS GO outbound document type is not RC.');
		}
		if (!$this->optionExists($options['payment_methods'], $paymentMethodUid)) {
			throw new RuntimeException('The configured ZS GO outbound payment method is unavailable.');
		}
	}

	private function optionExists(array $rows, $id, $requiredSigla = '')
	{
		foreach ($rows as $row) {
			if ((string) ($row['id'] ?? '') === (string) $id
				&& ($requiredSigla === '' || strtoupper((string) ($row['sigla'] ?? '')) === $requiredSigla)) {
				return true;
			}
		}
		return false;
	}

	private function recoverStaleClaims()
	{
		$sql = 'UPDATE '.$this->db->prefix().'kreazsgo_outbound_payment SET';
		$sql .= " status='".self::STATUS_RECONCILE."', next_attempt='".$this->db->idate(dol_now())."'";
		$sql .= ", last_error='Stale processing claim requires receipt reconciliation before any retry.'";
		$sql .= ' WHERE entity='.$this->entity." AND status='".self::STATUS_PROCESSING."'";
		$sql .= " AND last_attempt<'".$this->db->idate(dol_now() - self::PROCESSING_TIMEOUT)."'";
		if (!$this->db->query($sql)) {
			throw new RuntimeException('Unable to recover stale KreaZSGo payment claims.');
		}
	}

	private function markRetry($rowid, $attempts, $message)
	{
		$delay = min(21600, 60 * (2 ** min(8, max(0, $attempts - 1))));
		$sql = 'UPDATE '.$this->db->prefix().'kreazsgo_outbound_payment SET';
		$sql .= " status='".self::STATUS_RETRY."', next_attempt='".$this->db->idate(dol_now() + $delay)."'";
		$sql .= ", last_error='".$this->db->escape(dol_trunc($message, 2000))."'";
		$sql .= ' WHERE rowid='.(int) $rowid.' AND entity='.$this->entity;
		if (!$this->db->query($sql)) {
			throw new RuntimeException('Unable to schedule a KreaZSGo payment retry.');
		}
	}

	private function markState($rowid, $status, $message)
	{
		$sql = 'UPDATE '.$this->db->prefix().'kreazsgo_outbound_payment SET';
		$sql .= " status='".$this->db->escape($status)."'";
		$sql .= $status === self::STATUS_RECONCILE
			? ", next_attempt='".$this->db->idate(dol_now() + 300)."'"
			: ', next_attempt=NULL';
		$sql .= ", last_error='".$this->db->escape(dol_trunc($message, 2000))."'";
		$sql .= ' WHERE rowid='.(int) $rowid.' AND entity='.$this->entity;
		if (!$this->db->query($sql)) {
			throw new RuntimeException('Unable to update the KreaZSGo payment outbox state.');
		}
	}

	private function markReconcileAfterWrite($rowid, $receiptId, $message)
	{
		$sql = 'UPDATE '.$this->db->prefix().'kreazsgo_outbound_payment SET';
		$sql .= " status='".self::STATUS_RECONCILE."', next_attempt='".$this->db->idate(dol_now() + 300)."'";
		if ((string) $receiptId !== '') {
			$sql .= ", zsgo_receipt_uid='".$this->db->escape((string) $receiptId)."'";
		}
		$sql .= ", last_error='".$this->db->escape(dol_trunc($message, 2000))."'";
		$sql .= ' WHERE rowid='.(int) $rowid.' AND entity='.$this->entity;
		if (!$this->db->query($sql)) {
			throw new RuntimeException('Unable to preserve the ambiguous ZS GO receipt write state.');
		}
	}

	private function persistPayloadHash($rowid, $hash)
	{
		$sql = 'UPDATE '.$this->db->prefix().'kreazsgo_outbound_payment';
		$sql .= " SET payload_hash='".$this->db->escape($hash)."'";
		$sql .= ' WHERE rowid='.(int) $rowid.' AND entity='.$this->entity;
		if (!$this->db->query($sql)) {
			throw new RuntimeException('Unable to persist the ZS GO receipt payload fingerprint.');
		}
	}

	private function assertSuccessfulResponse(array $response, $operation)
	{
		if (!empty($response['error'])) {
			throw new RuntimeException('ZS GO receipt '.$operation.' returned an application error.');
		}
	}

	/** @return float|null */
	private function responseAmount(array $response)
	{
		$candidates = array($response);
		if (isset($response['data']) && is_array($response['data'])) {
			$candidates[] = $response['data'];
		}
		foreach ($candidates as $candidate) {
			foreach (array('total_geral', 'total', 'total_pago') as $key) {
				if (isset($candidate[$key]) && is_numeric(str_replace(',', '.', (string) $candidate[$key]))) {
					return (float) str_replace(',', '.', (string) $candidate[$key]);
				}
			}
		}
		return null;
	}

	private function responseIdentifier(array $response)
	{
		$candidates = array($response);
		if (isset($response['data']) && is_array($response['data'])) {
			$candidates[] = $response['data'];
			if (isset($response['data']['document']) && is_array($response['data']['document'])) {
				$candidates[] = $response['data']['document'];
			}
		}
		foreach ($candidates as $candidate) {
			foreach (array('id', 'documentos_cc_id') as $key) {
				if (isset($candidate[$key]) && ctype_digit((string) $candidate[$key])) {
					return (string) $candidate[$key];
				}
			}
		}
		return '';
	}

	private function decimal($value)
	{
		return number_format((float) price2num($value, 'MT'), 2, '.', '');
	}

	/** @return KreaZSGoClient */
	private function getClient()
	{
		if ($this->client === null) {
			$this->client = KreaZSGoClient::fromDolibarrConfiguration();
		}
		return $this->client;
	}
}
