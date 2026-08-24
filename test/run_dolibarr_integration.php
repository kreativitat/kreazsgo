#!/usr/bin/env php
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

if (PHP_SAPI !== 'cli') {
	die("CLI only\n");
}

$documentRoot = getenv('DOL_DOCUMENT_ROOT') ?: '/var/www/html';
$_SERVER['DOCUMENT_ROOT'] = $documentRoot;
chdir($documentRoot);
define('NOLOGIN', 1);
require $documentRoot.'/main.inc.php';
require_once __DIR__.'/../core/modules/modKreaZSGo.class.php';
require_once __DIR__.'/../class/kreazsgosaftparser.class.php';
require_once __DIR__.'/../class/kreazsgoimporter.class.php';
require_once __DIR__.'/../class/kreazsgooutbound.class.php';

if (!KreaZSGoAccountingPendingException::matchesBookkeepingError('ErrorBookkeepingDocDateNotOnActiveFiscalPeriod')
	|| !KreaZSGoAccountingPendingException::matchesBookkeepingError('ErrorBookkeepingDocDateIsOnAClosedFiscalPeriod')
	|| KreaZSGoAccountingPendingException::matchesBookkeepingError('ErrorAccountancyCodeNotFound')) {
	throw new RuntimeException('Fiscal-period accounting-pending classification test failed.');
}

class KreaZSGoDraftOnlyTestLifecycle extends KreaZSGoLifecycle
{
	public function __construct()
	{
	}

	public function addSourceLines(Facture $invoice, array $source)
	{
		foreach ($source['lines'] as $line) {
			$result = $invoice->addline(
				(string) $line['description'],
				(float) $line['unit_price_ht'],
				(float) $line['quantity'],
				(float) $line['vat_rate'],
				0,
				0,
				0,
				(float) $line['discount_percent']
			);
			if ($result <= 0) {
				throw new RuntimeException('Unable to add isolated integration-test line: '.$invoice->error);
			}
		}
	}

	public function synchronizeDraftLines(Facture $invoice, array $source, User $user)
	{
		return false;
	}

	public function finalize(Facture $invoice, array $source, User $user)
	{
		return array('validated' => 0, 'payments' => 0, 'bank_entries' => 0, 'accounting_entries' => 0, 'accounting_pending' => 0);
	}
}

$entity = 10;
$conf->setEntityValues($db, $entity);
if ((int) $conf->entity !== $entity) {
	throw new RuntimeException('Unable to activate test entity 10.');
}
if ($user->fetch(1) <= 0) {
	throw new RuntimeException('Unable to load the Dolibarr integration-test user.');
}
$user->getrights();

$moduleDescriptor = new modKreaZSGo($db);
foreach ($moduleDescriptor->const as $constantDefinition) {
	if (!empty($constantDefinition[6])) {
		throw new RuntimeException('Entity-scoped KreaZSGo settings must survive module reactivation.');
	}
}

$temporaryTables = array(
	'CREATE TEMPORARY TABLE '.$db->prefix().'kreazsgo_outbound_payment ('
		.'rowid integer AUTO_INCREMENT PRIMARY KEY, entity integer NOT NULL, source_vat varchar(16) NOT NULL, '
		.'fk_paiement integer NOT NULL, fk_user_creat integer NOT NULL, status varchar(16) NOT NULL, attempts integer NOT NULL, '
		.'next_attempt datetime NULL, last_attempt datetime NULL, last_error text NULL, payload_hash char(64) NULL, '
		.'zsgo_receipt_uid varchar(64) NULL, zsgo_receipt_no varchar(128) NULL, date_creation datetime NOT NULL, '
		.'date_success datetime NULL, UNIQUE KEY uk_payment (entity, fk_paiement)) ENGINE=InnoDB',
	'CREATE TEMPORARY TABLE '.$db->prefix().'kreazsgo_outbound_payment_line ('
		.'rowid integer AUTO_INCREMENT PRIMARY KEY, entity integer NOT NULL, fk_outbound integer NOT NULL, '
		.'fk_paiement integer NOT NULL, fk_facture integer NOT NULL, source_invoice_uid varchar(255) NOT NULL, '
		.'source_invoice_no varchar(128) NOT NULL, amount double(24,8) NOT NULL, zsgo_receipt_uid varchar(64) NULL, '
		.'zsgo_allocation_uid varchar(255) NULL, date_creation datetime NOT NULL, UNIQUE KEY uk_line (entity, fk_paiement, fk_facture)) ENGINE=InnoDB',
);
foreach ($temporaryTables as $temporaryTableSql) {
	if (!$db->query($temporaryTableSql)) {
		throw new RuntimeException('Unable to create an isolated outbound integration-test table: '.$db->lasterror());
	}
}

$beforeInvoices = integrationCount($db, 'facture', $entity);
$beforeThirdparties = integrationCount($db, 'societe', $entity);
$beforeAudits = integrationCount($db, 'kreazsgo_import', $entity);
$beforePayments = integrationCount($db, 'paiement', $entity);
$db->begin();
try {
	$parser = new KreaZSGoSaftParser();
	$parsed = $parser->parseFile(__DIR__.'/fixtures/saft_minimal.xml', '999999990');
	$importer = new KreaZSGoImporter($db, $entity, '999999990', new KreaZSGoDraftOnlyTestLifecycle());
	$result = $importer->importInvoice($parsed['invoices'][0], $user);
	if ($result['status'] !== 'created') {
		throw new RuntimeException('Expected a created integration-test invoice.');
	}
	$invoice = new Facture($db);
	if ($invoice->fetch((int) $result['invoice_id']) <= 0 || (int) $invoice->entity !== $entity || (int) $invoice->status !== Facture::STATUS_DRAFT) {
		throw new RuntimeException('The integration-test invoice is not an entity-10 draft.');
	}
	if ((string) $invoice->total_ht !== '100.00000000' || (string) $invoice->total_tva !== '23.00000000' || (string) $invoice->total_ttc !== '123.00000000') {
		throw new RuntimeException('The integration-test invoice totals are not exact.');
	}
	$duplicate = $importer->importInvoice($parsed['invoices'][0], $user);
	if ($duplicate['status'] !== 'duplicate' || (int) $duplicate['invoice_id'] !== (int) $result['invoice_id']) {
		throw new RuntimeException('The integration-test idempotency check failed.');
	}
	$sql = 'UPDATE '.$db->prefix().'kreazsgo_import SET source_kind=\'api\', source_uid=\'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa\'';
	$sql .= ' WHERE entity='.$entity.' AND fk_facture='.(int) $result['invoice_id'];
	if (!$db->query($sql)) {
		throw new RuntimeException('Unable to prepare the isolated outbound invoice audit row.');
	}
	$resql = $db->query('SELECT id FROM '.$db->prefix().'c_paiement WHERE active=1 AND type IN (0,2) ORDER BY id LIMIT 1');
	$paymentMode = $resql ? $db->fetch_object($resql) : null;
	if (!$paymentMode) {
		throw new RuntimeException('No active incoming payment mode exists for the outbound integration test.');
	}
	$nowSql = $db->idate(dol_now());
	$sql = 'INSERT INTO '.$db->prefix().'paiement (entity, ref, datec, datep, amount, multicurrency_amount, fk_paiement, fk_user_creat) VALUES (';
	$sql .= $entity.", 'KREAZSGO-OUTBOUND-TEST', '".$nowSql."', '".$nowSql."', 123, 123, ".(int) $paymentMode->id.', '.(int) $user->id.')';
	if (!$db->query($sql)) {
		throw new RuntimeException('Unable to create the isolated outbound test payment: '.$db->lasterror());
	}
	$paymentId = (int) $db->last_insert_id($db->prefix().'paiement');
	$sql = 'INSERT INTO '.$db->prefix().'paiement_facture (fk_facture, fk_paiement, amount, multicurrency_amount, multicurrency_code, multicurrency_tx) VALUES (';
	$sql .= (int) $result['invoice_id'].', '.$paymentId.", 123, 123, 'EUR', 1)";
	if (!$db->query($sql)) {
		throw new RuntimeException('Unable to allocate the isolated outbound test payment.');
	}
	$outbound = new KreaZSGoOutboundPayment($db, $entity, '999999990');
	if ($outbound->enqueue($paymentId, $user) !== 1 || $outbound->enqueue($paymentId, $user) !== 0) {
		throw new RuntimeException('Outbound payment transactional enqueue or idempotency failed.');
	}
	$resql = $db->query('SELECT o.status, l.amount FROM '.$db->prefix().'kreazsgo_outbound_payment o'
		.' INNER JOIN '.$db->prefix().'kreazsgo_outbound_payment_line l ON l.fk_outbound=o.rowid AND l.entity=o.entity'
		.' WHERE o.entity='.$entity.' AND o.fk_paiement='.$paymentId);
	$outboundRow = $resql ? $db->fetch_object($resql) : null;
	if (!$outboundRow || (string) $outboundRow->status !== KreaZSGoOutboundPayment::STATUS_PENDING || abs((float) $outboundRow->amount - 123.0) > 0.005) {
		throw new RuntimeException('Outbound payment entity scope or allocation snapshot failed.');
	}
	$outbound->guardDeletion($paymentId);
	$resql = $db->query('SELECT status FROM '.$db->prefix().'kreazsgo_outbound_payment WHERE entity='.$entity.' AND fk_paiement='.$paymentId);
	$outboundRow = $resql ? $db->fetch_object($resql) : null;
	if (!$outboundRow || (string) $outboundRow->status !== KreaZSGoOutboundPayment::STATUS_CANCELED) {
		throw new RuntimeException('Outbound unsent-payment deletion guard failed.');
	}
	$canceled = $parsed['invoices'][0];
	$canceled['source_uid'] = 'TEST-HASH-CANCELED';
	$canceled['invoice_no'] = 'FT TEST/CANCELED';
	$canceled['source_status'] = 'A';
	try {
		$importer->importInvoice($canceled, $user);
		throw new RuntimeException('The canceled SAF-T invoice was not rejected.');
	} catch (InvalidArgumentException $expected) {
		// Expected before any write.
	}
	$db->rollback();
} catch (Throwable $e) {
	$db->rollback();
	throw $e;
}

if (integrationCount($db, 'facture', $entity) !== $beforeInvoices
	|| integrationCount($db, 'societe', $entity) !== $beforeThirdparties
	|| integrationCount($db, 'kreazsgo_import', $entity) !== $beforeAudits
	|| integrationCount($db, 'paiement', $entity) !== $beforePayments) {
	throw new RuntimeException('Integration-test rollback left database residue.');
}

echo "KreaZSGo Dolibarr integration tests: OK (entity 10, exact totals, outbound outbox, duplicate guard, deletion guard, canceled rejection, rollback clean)\n";

function integrationCount($db, $table, $entity)
{
	$sql = 'SELECT COUNT(*) AS total FROM '.$db->prefix().$table.' WHERE entity='.(int) $entity;
	$resql = $db->query($sql);
	$row = $resql ? $db->fetch_object($resql) : null;
	if (!$row) {
		throw new RuntimeException('Unable to count '.$table.': '.$db->lasterror());
	}
	return (int) $row->total;
}
