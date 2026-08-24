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
require_once __DIR__.'/../class/kreazsgosaftparser.class.php';
require_once __DIR__.'/../class/kreazsgoimporter.class.php';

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

$beforeInvoices = integrationCount($db, 'facture', $entity);
$beforeThirdparties = integrationCount($db, 'societe', $entity);
$beforeAudits = integrationCount($db, 'kreazsgo_import', $entity);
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
	|| integrationCount($db, 'kreazsgo_import', $entity) !== $beforeAudits) {
	throw new RuntimeException('Integration-test rollback left database residue.');
}

echo "KreaZSGo Dolibarr integration tests: OK (entity 10, exact totals, duplicate guard, canceled rejection, rollback clean)\n";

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
