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

$documentRoot = getenv('DOL_DOCUMENT_ROOT') ?: '/var/www/html';
$_SERVER['DOCUMENT_ROOT'] = $documentRoot;
chdir($documentRoot);
define('NOLOGIN', 1);
require $documentRoot.'/main.inc.php';
require_once __DIR__.'/../class/kreazsgocron.class.php';

class KreaZSGoCronHarness extends KreaZSGoCron
{
	private $client;
	private $importer;
	private $outbound;

	public function __construct($db, $client, $importer, $outbound = null)
	{
		parent::__construct($db);
		$this->client = $client;
		$this->importer = $importer;
		$this->outbound = $outbound;
	}

	protected function createClient()
	{
		return $this->client;
	}

	protected function createImporter($entity)
	{
		return $this->importer;
	}

	protected function createOutbound($entity)
	{
		return $this->outbound;
	}
}

class KreaZSGoCronFakeClient
{
	private $rows;
	private $failFetch;
	public $fetchCount = 0;

	public function __construct(array $rows, $failFetch = false)
	{
		$this->rows = $rows;
		$this->failFetch = $failFetch;
	}

	public function listInvoices($from, $to, $page, $perPage)
	{
		return array('rows' => $page === 1 ? $this->rows : array(), 'total' => count($this->rows));
	}

	public function fetchInvoice($sourceId)
	{
		$this->fetchCount++;
		if ($this->failFetch) {
			throw new RuntimeException('Synthetic source failure');
		}

		return array('source_uid' => $sourceId, 'invoice_no' => 'synthetic');
	}
}

class KreaZSGoCronFakeImporter
{
	private $duplicates;
	private $tracked;
	public $created = array();

	public function __construct(array $duplicates, array $tracked = array())
	{
		$this->duplicates = array_fill_keys($duplicates, true);
		$this->tracked = $tracked;
	}

	public function listTrackedInvoicesForRefresh($limit)
	{
		return $this->tracked;
	}

	public function isImported($sourceId, $invoiceNo)
	{
		return isset($this->duplicates[$sourceId]);
	}

	public function shouldSynchronize($sourceId, $invoiceNo, $sourceStatus)
	{
		return false;
	}

	public function importInvoice(array $invoice, $user)
	{
		$this->created[] = $invoice['source_uid'];
		$status = isset($this->duplicates[$invoice['source_uid']]) ? 'updated' : 'created';
		return array('status' => $status, 'invoice_id' => 1, 'thirdparty_id' => 1, 'thirdparty_created' => false, 'accounting_pending' => 1);
	}
}

class KreaZSGoCronFakeOutbound
{
	private $result;

	public function __construct(array $result)
	{
		$this->result = $result;
	}

	public function processQueue($user)
	{
		return $this->result;
	}
}

$conf->setEntityValues($db, 10);
$user->fetch(1);
$user->getrights();
$conf->global->KREAZSGO_CRON_ENABLED = 1;
$conf->global->KREAZSGO_CRON_LOOKBACK_DAYS = 31;
$conf->global->KREAZSGO_CRON_MAX_IMPORTS = 1;

$rows = array(
	array('id' => '11111111-1111-1111-1111-111111111111', 'codename' => 'FA TEST/NEW-1', 'estado' => 5),
	array('id' => '22222222-2222-2222-2222-222222222222', 'codename' => 'FA TEST/DUP', 'estado' => 7),
	array('id' => '33333333-3333-3333-3333-333333333333', 'codename' => 'FA TEST/CANCELED', 'estado' => 6),
	array('id' => '44444444-4444-4444-4444-444444444444', 'codename' => 'FA TEST/NEW-2', 'estado' => 2),
);
$client = new KreaZSGoCronFakeClient($rows);
$importer = new KreaZSGoCronFakeImporter(array('22222222-2222-2222-2222-222222222222'));
$cron = new KreaZSGoCronHarness($db, $client, $importer);
$cron->entity = 10;
$result = $cron->importLatestInvoices();
if ($result !== 0
	|| $client->fetchCount !== 1
	|| $importer->created !== array('11111111-1111-1111-1111-111111111111')
	|| strpos($cron->output, 'created=1') === false
	|| strpos($cron->output, 'duplicates=1') === false
	|| strpos($cron->output, 'ineligible=1') === false
	|| strpos($cron->output, 'accounting_pending=1') === false
	|| strpos($cron->output, 'creation limit reached=1') === false) {
	throw new RuntimeException('Cron orchestration, idempotency, eligibility, or creation-limit test failed. Output: '.$cron->output);
}

$errorClient = new KreaZSGoCronFakeClient(array(
	array('id' => '55555555-5555-5555-5555-555555555555', 'codename' => 'FA TEST/ERROR', 'estado' => 5),
), true);
$errorCron = new KreaZSGoCronHarness($db, $errorClient, new KreaZSGoCronFakeImporter(array()));
$errorCron->entity = 10;
if ($errorCron->importLatestInvoices() !== -1 || strpos($errorCron->error, 'FA TEST/ERROR') === false) {
	throw new RuntimeException('Cron error reporting test failed.');
}

$trackedId = '66666666-6666-6666-6666-666666666666';
$trackedClient = new KreaZSGoCronFakeClient(array(
	array('id' => $trackedId, 'codename' => 'FA TEST/TRACKED', 'estado' => 7),
));
$trackedImporter = new KreaZSGoCronFakeImporter(
	array($trackedId),
	array(array('source_uid' => $trackedId, 'invoice_no' => 'FA TEST/TRACKED'))
);
$trackedCron = new KreaZSGoCronHarness($db, $trackedClient, $trackedImporter);
$trackedCron->entity = 10;
if ($trackedCron->importLatestInvoices() !== 0
	|| $trackedClient->fetchCount !== 1
	|| $trackedImporter->created !== array($trackedId)
	|| strpos($trackedCron->output, 'tracked=1') === false
	|| strpos($trackedCron->output, 'updated=1') === false
	|| strpos($trackedCron->output, 'accounting_pending=1') === false) {
	throw new RuntimeException('Tracked unpaid-to-paid reconciliation test failed. Output: '.$trackedCron->output);
}

$conf->global->KREAZSGO_OUTBOUND_PAYMENT_ENABLED = 1;
$outboundCron = new KreaZSGoCronHarness(
	$db,
	null,
	null,
	new KreaZSGoCronFakeOutbound(array('processed' => 2, 'succeeded' => 2, 'retry' => 0, 'reconcile' => 0, 'conflict' => 0))
);
$outboundCron->entity = 10;
if ($outboundCron->exportCustomerPayments() !== 0
	|| strpos($outboundCron->output, 'processed=2') === false
	|| strpos($outboundCron->output, 'succeeded=2') === false) {
	throw new RuntimeException('Outbound payment cron success reporting test failed. Output: '.$outboundCron->output);
}
$outboundFailureCron = new KreaZSGoCronHarness(
	$db,
	null,
	null,
	new KreaZSGoCronFakeOutbound(array('processed' => 1, 'succeeded' => 0, 'retry' => 0, 'reconcile' => 1, 'conflict' => 0))
);
$outboundFailureCron->entity = 10;
if ($outboundFailureCron->exportCustomerPayments() !== -1 || strpos($outboundFailureCron->error, 'reconcile=1') === false) {
	throw new RuntimeException('Outbound payment cron attention-state reporting test failed.');
}

echo "KreaZSGo cron tests: OK (entity scope, tracked paid transition, outbound receipts, eligibility, duplicate skip, cap, and error reporting)\n";
