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
require_once __DIR__.'/kreazsgoimporter.class.php';
require_once __DIR__.'/kreazsgooutbound.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';

/**
 * Entity-scoped automatic ZS GO invoice importer.
 */
class KreaZSGoCron
{
	const JOB_LABEL = 'KreaZSGoAutomaticInvoiceImport';
	const OUTBOUND_JOB_LABEL = 'KreaZSGoOutboundPaymentSync';
	const DEFAULT_INTERVAL_MINUTES = 15;
	const DEFAULT_LOOKBACK_DAYS = 31;
	const DEFAULT_MAX_IMPORTS = 100;
	const PAGE_SIZE = 200;
	const MAX_PAGES = 50;
	const MAX_TRACKED_REFRESH = 1000;

	/** @var DoliDB */
	private $db;
	/** @var int Entity assigned by Dolibarr's cron runner */
	public $entity = 0;
	/** @var string */
	public $error = '';
	/** @var array<int,string> */
	public $errors = array();
	/** @var string */
	public $output = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Reconcile tracked invoices and import recent eligible invoices.
	 *
	 * @return int Zero on success, negative on failure
	 */
	public function importLatestInvoices()
	{
		global $conf, $user;

		if (!getDolGlobalInt('KREAZSGO_CRON_ENABLED', 0)) {
			$this->output = 'KreaZSGo automatic invoice import is disabled for entity '.(int) $conf->entity.'.';
			return 0;
		}
		if ((int) $conf->entity <= 0 || ($this->entity > 0 && (int) $this->entity !== (int) $conf->entity)) {
			return $this->fail('KreaZSGo cron entity does not match the active Dolibarr entity.');
		}
		if (empty($user->id)) {
			return $this->fail('KreaZSGo cron requires a valid Dolibarr execution user.');
		}

		$lookbackDays = (int) getDolGlobalInt('KREAZSGO_CRON_LOOKBACK_DAYS', self::DEFAULT_LOOKBACK_DAYS);
		if ($lookbackDays < 1 || $lookbackDays > 365) {
			$lookbackDays = self::DEFAULT_LOOKBACK_DAYS;
		}
		$maxImports = (int) getDolGlobalInt('KREAZSGO_CRON_MAX_IMPORTS', self::DEFAULT_MAX_IMPORTS);
		if ($maxImports < 1 || $maxImports > 1000) {
			$maxImports = self::DEFAULT_MAX_IMPORTS;
		}
		$dateEnd = dol_print_date(dol_now(), '%Y-%m-%d');
		$dateStart = dol_print_date(dol_time_plus_duree(dol_now(), -($lookbackDays - 1), 'd'), '%Y-%m-%d');
		$created = 0;
		$duplicates = 0;
		$updated = 0;
		$ineligible = 0;
		$failed = 0;
		$scanned = 0;
		$trackedScanned = 0;
		$accountingPending = 0;
		$limitReached = false;
		$errorDetails = array();

		try {
			$client = $this->createClient();
			$importer = $this->createImporter((int) $conf->entity);
			$seen = array();
			foreach ($importer->listTrackedInvoicesForRefresh(self::MAX_TRACKED_REFRESH) as $tracked) {
				$trackedScanned++;
				$sourceId = (string) $tracked['source_uid'];
				$invoiceNo = (string) $tracked['invoice_no'];
				$seen[$sourceId] = true;
				try {
					$invoice = $client->fetchInvoice($sourceId);
					$result = $importer->importInvoice($invoice, $user);
					$accountingPending += (int) ($result['accounting_pending'] ?? 0);
					if ($result['status'] === 'updated') {
						$updated++;
					} else {
						$duplicates++;
					}
				} catch (Throwable $e) {
					$failed++;
					if (count($errorDetails) < 10) {
						$errorDetails[] = $invoiceNo.': '.$e->getMessage();
					}
					dol_syslog('KreaZSGo cron tracked invoice '.$invoiceNo.' failed: '.$e->getMessage(), LOG_ERR);
				}
			}
			for ($page = 1; $page <= self::MAX_PAGES; $page++) {
				$response = $client->listInvoices($dateStart, $dateEnd, $page, self::PAGE_SIZE);
				$rows = isset($response['rows']) && is_array($response['rows']) ? $response['rows'] : array();
				foreach ($rows as $row) {
					$scanned++;
					$sourceId = trim((string) ($row['id'] ?? ''));
					$invoiceNo = trim((string) ($row['codename'] ?? ''));
					$status = (string) ($row['estado'] ?? '');
					if ($sourceId !== '' && isset($seen[$sourceId])) {
						continue;
					}
					if (!in_array($status, array('2', '5', '7'), true)) {
						$ineligible++;
						continue;
					}
					if ($sourceId === '' || $invoiceNo === '') {
						$failed++;
						$errorDetails[] = 'Incomplete source invoice header on page '.$page;
						continue;
					}
					try {
						$imported = $importer->isImported($sourceId, $invoiceNo);
						if ($imported && !$importer->shouldSynchronize($sourceId, $invoiceNo, $status)) {
							$duplicates++;
							continue;
						}
						if (!$imported && $created >= $maxImports) {
							$limitReached = true;
							break 2;
						}
						$invoice = $client->fetchInvoice($sourceId);
						$result = $importer->importInvoice($invoice, $user);
						$accountingPending += (int) ($result['accounting_pending'] ?? 0);
							if ($result['status'] === 'created') {
								$created++;
							} elseif ($result['status'] === 'updated') {
								$updated++;
							} else {
							$duplicates++;
						}
					} catch (Throwable $e) {
						$failed++;
						if (count($errorDetails) < 10) {
							$errorDetails[] = $invoiceNo.': '.$e->getMessage();
						}
						dol_syslog('KreaZSGo cron invoice '.$invoiceNo.' failed: '.$e->getMessage(), LOG_ERR);
					}
				}
				if (count($rows) < self::PAGE_SIZE) {
					break;
				}
			}
			if (!$limitReached && $page > self::MAX_PAGES && count($rows) >= self::PAGE_SIZE) {
				$failed++;
				$errorDetails[] = 'Source pagination exceeded the '.(self::MAX_PAGES * self::PAGE_SIZE).' row safety limit.';
			}
		} catch (Throwable $e) {
			return $this->fail('KreaZSGo automatic import failed: '.$e->getMessage());
		}

		$summary = 'KreaZSGo automatic import entity '.(int) $conf->entity;
		$summary .= ' ['.$dateStart.' to '.$dateEnd.']:';
		$summary .= ' tracked='.$trackedScanned.', recent='.$scanned.', created='.$created.', updated='.$updated.', duplicates='.$duplicates;
		$summary .= ', ineligible='.$ineligible.', accounting_pending='.$accountingPending.', failed='.$failed;
		if ($limitReached) {
			$summary .= ', creation limit reached='.$maxImports;
		}
		$this->output = $summary.'.';
		dol_syslog($this->output, $failed > 0 ? LOG_ERR : LOG_INFO);

		if ($failed > 0) {
			$this->error = $summary.'. '.implode('; ', $errorDetails);
			$this->errors = $errorDetails;
			return -1;
		}

		return 0;
	}

	/**
	 * Create or reconcile ZS GO receipts queued by committed Dolibarr payments.
	 *
	 * @return int Zero on success, negative when an item needs attention
	 */
	public function exportCustomerPayments()
	{
		global $conf, $user;

		if (!getDolGlobalInt('KREAZSGO_OUTBOUND_PAYMENT_ENABLED', 0)) {
			$this->output = 'KreaZSGo outbound customer-payment synchronization is disabled for entity '.(int) $conf->entity.'.';
			return 0;
		}
		if ((int) $conf->entity <= 0 || ($this->entity > 0 && (int) $this->entity !== (int) $conf->entity)) {
			return $this->fail('KreaZSGo outbound cron entity does not match the active Dolibarr entity.');
		}
		if (empty($user->id)) {
			return $this->fail('KreaZSGo outbound cron requires a valid Dolibarr execution user.');
		}
		try {
			$outbound = $this->createOutbound((int) $conf->entity);
			$result = $outbound->processQueue($user);
		} catch (Throwable $e) {
			return $this->fail('KreaZSGo outbound payment synchronization failed: '.$e->getMessage());
		}

		$this->output = 'KreaZSGo outbound payments entity '.(int) $conf->entity.': processed='.$result['processed'];
		$this->output .= ', succeeded='.$result['succeeded'].', retry='.$result['retry'];
		$this->output .= ', reconcile='.$result['reconcile'].', conflict='.$result['conflict'].'.';
		$failed = (int) $result['retry'] + (int) $result['reconcile'] + (int) $result['conflict'];
		dol_syslog($this->output, $failed > 0 ? LOG_ERR : LOG_INFO);
		if ($failed > 0) {
			$this->error = $this->output;
			$this->errors = array($this->output);
			return -1;
		}

		return 0;
	}

	/**
	 * Update the persisted schedule after setup changes without changing job state/history.
	 *
	 * @param DoliDB $db Database handler
	 * @param int     $entity Entity
	 * @param int     $minutes Interval in minutes
	 * @return int Number of updated rows, negative on failure
	 */
	public static function synchronizeSchedule($db, $entity, $minutes)
	{
		$allowed = array(5, 15, 30, 60, 180);
		$minutes = (int) $minutes;
		if (!in_array($minutes, $allowed, true)) {
			$minutes = self::DEFAULT_INTERVAL_MINUTES;
		}
		$sql = 'UPDATE '.$db->prefix().'cronjob SET frequency='.$minutes.', unitfrequency=60';
		$sql .= ' WHERE entity='.(int) $entity;
		$sql .= " AND label='".$db->escape(self::JOB_LABEL)."'";
		$resql = $db->query($sql);
		if (!$resql) {
			return -1;
		}

		$sql = 'SELECT rowid FROM '.$db->prefix().'cronjob';
		$sql .= ' WHERE entity='.(int) $entity;
		$sql .= " AND label='".$db->escape(self::JOB_LABEL)."' LIMIT 1";
		$resql = $db->query($sql);
		if (!$resql) {
			return -1;
		}

		return (int) $db->num_rows($resql);
	}

	/**
	 * @return KreaZSGoClient
	 */
	protected function createClient()
	{
		return KreaZSGoClient::fromDolibarrConfiguration();
	}

	/**
	 * @param int $entity Entity
	 * @return KreaZSGoImporter
	 */
	protected function createImporter($entity)
	{
		return new KreaZSGoImporter($this->db, $entity, getDolGlobalString('KREAZSGO_SOURCE_VAT'));
	}

	/**
	 * @param int $entity Entity
	 * @return KreaZSGoOutboundPayment
	 */
	protected function createOutbound($entity)
	{
		return new KreaZSGoOutboundPayment($this->db, $entity, getDolGlobalString('KREAZSGO_SOURCE_VAT'));
	}

	/**
	 * @param string $message Error message
	 * @return int
	 */
	private function fail($message)
	{
		$this->error = $message;
		$this->errors[] = $message;
		$this->output = $message;
		dol_syslog($message, LOG_ERR);

		return -1;
	}
}
