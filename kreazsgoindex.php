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

/**
 * \file kreazsgoindex.php
 * \ingroup kreazsgo
 * \brief API-first ZS GO invoice import and SAF-T fallback page.
 */

$res = 0;
if (!$res && !empty($_SERVER['CONTEXT_DOCUMENT_ROOT'])) {
	$res = @include rtrim((string) $_SERVER['CONTEXT_DOCUMENT_ROOT'], '/').'/main.inc.php';
}
if (!$res && file_exists('../main.inc.php')) {
	$res = @include '../main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once __DIR__.'/class/kreazsgoclient.class.php';
require_once __DIR__.'/class/kreazsgosaftparser.class.php';
require_once __DIR__.'/class/kreazsgoimporter.class.php';

/** @var Conf $conf */
/** @var DoliDB $db */
/** @var Translate $langs */
/** @var User $user */

$langs->loadLangs(array('main', 'bills', 'companies', 'kreazsgo@kreazsgo'));

if (!isModEnabled('kreazsgo')) {
	accessforbidden($langs->trans('ModuleNotEnabled'));
}
if (!$user->hasRight('kreazsgo', 'invoice', 'read')) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$fromDate = GETPOST('from_date', 'alphanohtml');
$toDate = GETPOST('to_date', 'alphanohtml');
if ($fromDate === '') {
	$fromDate = dol_print_date(dol_time_plus_duree(dol_now(), -31, 'd'), '%Y-%m-%d');
}
if ($toDate === '') {
	$toDate = dol_print_date(dol_now(), '%Y-%m-%d');
}

$apiRows = array();
$saftInvoices = array();
$saftToken = GETPOST('saft_token', 'alphanohtml');
$importResults = array();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$postedToken = GETPOST('token', 'alphanohtml');
	if ($postedToken === '' || !function_exists('currentToken') || !hash_equals((string) currentToken(), (string) $postedToken)) {
		accessforbidden('Invalid CSRF token.');
	}
}

kreazsgoCleanupSaftSessions();

try {
	if ($action === 'api_preview') {
		$client = KreaZSGoClient::fromDolibarrConfiguration();
		$response = $client->listInvoices($fromDate, $toDate, 1, 500);
		$apiRows = $response['rows'];
		if ((int) $response['total'] > count($apiRows)) {
			setEventMessages($langs->trans('KreaZSGoApiResultLimited', count($apiRows), (int) $response['total']), null, 'warnings');
		}
	} elseif ($action === 'api_import') {
		if (!$user->hasRight('kreazsgo', 'invoice', 'import')) {
			accessforbidden();
		}
		$selected = GETPOSTISARRAY('selected') ? GETPOST('selected', 'array') : array();
		$selected = array_values(array_unique($selected));
		if (empty($selected) || count($selected) > 100) {
			throw new InvalidArgumentException($langs->trans('KreaZSGoSelectInvoices'));
		}
		$client = KreaZSGoClient::fromDolibarrConfiguration();
		$importer = new KreaZSGoImporter($db, (int) $conf->entity, getDolGlobalString('KREAZSGO_SOURCE_VAT'));
		foreach ($selected as $sourceId) {
			if (!preg_match('/^[a-f0-9-]{32,40}$/i', (string) $sourceId)) {
				$importResults[] = array('status' => 'error', 'label' => (string) $sourceId, 'message' => $langs->trans('KreaZSGoInvalidSourceId'));
				continue;
			}
			try {
				$invoice = $client->fetchInvoice((string) $sourceId);
				$result = $importer->importInvoice($invoice, $user);
				$importResults[] = array('status' => $result['status'], 'label' => $invoice['invoice_no'], 'invoice_id' => $result['invoice_id'], 'accounting_pending' => (int) ($result['accounting_pending'] ?? 0));
			} catch (Throwable $e) {
				$importResults[] = array('status' => 'error', 'label' => (string) $sourceId, 'message' => $e->getMessage());
			}
		}
	} elseif ($action === 'saft_preview') {
		if (empty($_FILES['saft_file']['tmp_name'])) {
			throw new InvalidArgumentException($langs->trans('KreaZSGoNoSaftFile'));
		}
		if ((int) ($_FILES['saft_file']['size'] ?? 0) > KreaZSGoSaftParser::MAX_FILE_SIZE) {
			throw new InvalidArgumentException($langs->trans('KreaZSGoSaftTooLarge'));
		}
		$extension = strtolower(pathinfo((string) ($_FILES['saft_file']['name'] ?? ''), PATHINFO_EXTENSION));
		if (!in_array($extension, array('xml', 'zip'), true)) {
			throw new InvalidArgumentException($langs->trans('KreaZSGoSaftExtension'));
		}
		$saftToken = dolGetRandomBytes(32);
		$tempDir = kreazsgoSaftTempDir();
		if (dol_mkdir($tempDir) < 0) {
			throw new RuntimeException($langs->trans('ErrorFailedToCreateDir', $tempDir));
		}
		$destination = $tempDir.'/'.$saftToken.'.'.$extension;
		$moveResult = dol_move_uploaded_file(
			(string) $_FILES['saft_file']['tmp_name'],
			$destination,
			0,
			0,
			(int) ($_FILES['saft_file']['error'] ?? 0),
			1,
			'saft_file',
			$tempDir.'/'
		);
		if (!is_numeric($moveResult) || (int) $moveResult <= 0) {
			throw new RuntimeException($langs->trans('ErrorFileNotUploaded'));
		}
		@chmod($destination, 0600);
		try {
			$parser = new KreaZSGoSaftParser();
			$parsed = $parser->parseFile($destination, getDolGlobalString('KREAZSGO_SOURCE_VAT'));
		} catch (Throwable $e) {
			@unlink($destination);
			throw $e;
		}
		$_SESSION['kreazsgo_saft'][$saftToken] = array(
			'path' => $destination,
			'entity' => (int) $conf->entity,
			'expires' => dol_now() + 3600,
			'sha256' => $parsed['header']['file_sha256'],
		);
		$saftInvoices = $parsed['invoices'];
	} elseif ($action === 'saft_import') {
		if (!$user->hasRight('kreazsgo', 'invoice', 'import')) {
			accessforbidden();
		}
		$session = kreazsgoGetSaftSession($saftToken);
		$selected = GETPOSTISARRAY('selected') ? GETPOST('selected', 'array') : array();
		$selected = array_values(array_unique($selected));
		if (empty($selected) || count($selected) > 500) {
			throw new InvalidArgumentException($langs->trans('KreaZSGoSelectInvoices'));
		}
		$parser = new KreaZSGoSaftParser();
		$importer = new KreaZSGoImporter($db, (int) $conf->entity, getDolGlobalString('KREAZSGO_SOURCE_VAT'));
		$parsed = $parser->parseFile($session['path'], getDolGlobalString('KREAZSGO_SOURCE_VAT'));
		if (!hash_equals((string) $session['sha256'], (string) $parsed['header']['file_sha256'])) {
			throw new RuntimeException($langs->trans('KreaZSGoSaftChanged'));
		}
		$selectedMap = array_fill_keys($selected, true);
		foreach ($parsed['invoices'] as $invoice) {
			if (!isset($selectedMap[$invoice['source_uid']])) {
				continue;
			}
			try {
				$result = $importer->importInvoice($invoice, $user);
				$importResults[] = array('status' => $result['status'], 'label' => $invoice['invoice_no'], 'invoice_id' => $result['invoice_id'], 'accounting_pending' => (int) ($result['accounting_pending'] ?? 0));
			} catch (Throwable $e) {
				$importResults[] = array('status' => 'error', 'label' => $invoice['invoice_no'], 'message' => $e->getMessage());
			}
		}
		@unlink($session['path']);
		unset($_SESSION['kreazsgo_saft'][$saftToken]);
		$saftToken = '';
	}
} catch (Throwable $e) {
	dol_syslog('KreaZSGo page action '.$action.' failed: '.$e->getMessage(), LOG_ERR);
	setEventMessages($e->getMessage(), null, 'errors');
}

llxHeader('', $langs->trans('KreaZSGoArea'), '', '', 0, 0, array('/kreazsgo/js/kreazsgoimport.js'), '', '', 'mod-kreazsgo');
print load_fiche_titre($langs->trans('KreaZSGoArea'), '', 'file-invoice-dollar');

if (!empty($importResults)) {
	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans('SourceDocument').'</th><th>'.$langs->trans('Status').'</th><th>'.$langs->trans('Result').'</th></tr>';
	foreach ($importResults as $result) {
		print '<tr class="oddeven"><td>'.dol_escape_htmltag($result['label']).'</td><td>';
		if ($result['status'] === 'created') {
			print img_picto('', 'check', 'class="pictofixedwidth"').$langs->trans('KreaZSGoImported');
		} elseif ($result['status'] === 'updated') {
			print img_picto('', 'check', 'class="pictofixedwidth"').$langs->trans('KreaZSGoUpdated');
		} elseif ($result['status'] === 'duplicate') {
			print img_picto('', 'warning', 'class="pictofixedwidth"').$langs->trans('KreaZSGoAlreadyImported');
		} else {
			print img_picto('', 'error', 'class="pictofixedwidth"').$langs->trans('Error');
		}
		print '</td><td>';
		if (!empty($result['accounting_pending'])) {
			print img_picto('', 'warning', 'class="pictofixedwidth"').$langs->trans('KreaZSGoAccountingPending');
			if (!empty($result['invoice_id'])) {
				print ' - <a href="'.DOL_URL_ROOT.'/compta/facture/card.php?facid='.(int) $result['invoice_id'].'">'.$langs->trans('Invoice').' #'.(int) $result['invoice_id'].'</a>';
			}
		} elseif (!empty($result['invoice_id'])) {
			print '<a href="'.DOL_URL_ROOT.'/compta/facture/card.php?facid='.(int) $result['invoice_id'].'">'.$langs->trans('Invoice').' #'.(int) $result['invoice_id'].'</a>';
		} else {
			print dol_escape_htmltag($result['message'] ?? '');
		}
		print '</td></tr>';
	}
	print '</table></div><br>';
}

print '<div class="fichecenter"><div class="fichehalfleft">';
print load_fiche_titre($langs->trans('KreaZSGoApiImport'), '', 'cloud');
print '<div class="opacitymedium">'.$langs->trans('KreaZSGoApiImportHelp').'</div><br>';
print '<form method="post" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="api_preview">';
print '<table class="border centpercent">';
print '<tr><td class="titlefield">'.$langs->trans('DateStart').'</td><td><input class="flat" type="date" name="from_date" value="'.dol_escape_htmltag($fromDate).'" required></td></tr>';
print '<tr><td>'.$langs->trans('DateEnd').'</td><td><input class="flat" type="date" name="to_date" value="'.dol_escape_htmltag($toDate).'" required></td></tr>';
print '</table><div class="center"><button class="button button-search" type="submit">'.$langs->trans('Search').'</button></div></form>';
print '</div><div class="fichehalfright">';
print load_fiche_titre($langs->trans('KreaZSGoSaftFallback'), '', 'file-code');
print '<div class="opacitymedium">'.$langs->trans('KreaZSGoSaftFallbackHelp').'</div><br>';
print '<form method="post" enctype="multipart/form-data" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="saft_preview">';
print '<input type="hidden" name="MAX_FILE_SIZE" value="'.KreaZSGoSaftParser::MAX_FILE_SIZE.'">';
print '<input class="flat" type="file" name="saft_file" accept=".xml,.zip" required> ';
print '<button class="button" type="submit">'.$langs->trans('Preview').'</button>';
print '</form></div></div><div class="clearboth"></div><br>';

if (!empty($apiRows)) {
	print load_fiche_titre($langs->trans('KreaZSGoApiResults', count($apiRows)), '', 'list');
	print '<form method="post" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="api_import">';
	print '<input type="hidden" name="from_date" value="'.dol_escape_htmltag($fromDate).'">';
	print '<input type="hidden" name="to_date" value="'.dol_escape_htmltag($toDate).'">';
	kreazsgoRenderApiRows($apiRows);
	if ($user->hasRight('kreazsgo', 'invoice', 'import')) {
		print '<div class="tabsAction"><button class="butAction kreazsgo-select-all" type="button">'.$langs->trans('SelectAll').'</button> <button class="butAction" type="submit">'.$langs->trans('KreaZSGoImportSelected').'</button></div>';
	}
	print '</form>';
}

if (!empty($saftInvoices)) {
	print load_fiche_titre($langs->trans('KreaZSGoSaftResults', count($saftInvoices)), '', 'list');
	print '<form method="post" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="saft_import">';
	print '<input type="hidden" name="saft_token" value="'.dol_escape_htmltag($saftToken).'">';
	kreazsgoRenderSaftRows($saftInvoices);
	if ($user->hasRight('kreazsgo', 'invoice', 'import')) {
		print '<div class="tabsAction"><button class="butAction kreazsgo-select-all" type="button">'.$langs->trans('SelectAll').'</button> <button class="butAction" type="submit">'.$langs->trans('KreaZSGoImportSelected').'</button></div>';
	}
	print '</form>';
}

llxFooter();
$db->close();

/**
 * Render API invoice rows.
 *
 * @param array<int,array<string,mixed>> $rows API rows
 */
function kreazsgoRenderApiRows(array $rows)
{
	global $db, $conf, $langs;

	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><th class="center"></th><th>'.$langs->trans('Document').'</th><th>'.$langs->trans('Customer').'</th><th>'.$langs->trans('Date').'</th><th>'.$langs->trans('Status').'</th><th class="right">'.$langs->trans('AmountTTC').'</th></tr>';
	foreach ($rows as $row) {
		$sourceId = (string) ($row['id'] ?? '');
		$invoiceNo = (string) ($row['codename'] ?? '');
		$status = (string) ($row['estado'] ?? '');
		$eligible = in_array($status, array('2', '5', '7', 2, 5, 7), true) && $sourceId !== '';
		$imported = kreazsgoImportExists($sourceId, $invoiceNo);
		print '<tr class="oddeven">';
		print '<td class="center">'.($eligible && !$imported ? '<input type="checkbox" name="selected[]" value="'.dol_escape_htmltag($sourceId).'">' : '').'</td>';
		print '<td>'.dol_escape_htmltag($invoiceNo).'</td>';
		print '<td>'.dol_escape_htmltag((string) ($row['clientes_nome'] ?? '')).'</td>';
		print '<td>'.dol_escape_htmltag(substr((string) ($row['data'] ?? ''), 0, 10)).'</td>';
		print '<td>'.dol_escape_htmltag(kreazsgoApiStatusLabel($status)).($imported ? ' - '.$langs->trans('KreaZSGoAlreadyImported') : '').'</td>';
		print '<td class="right">'.price((float) ($row['total'] ?? 0)).'</td>';
		print '</tr>';
	}
	print '</table></div>';
}

/**
 * Render SAF-T invoice rows.
 *
 * @param array<int,array<string,mixed>> $rows Canonical invoices
 */
function kreazsgoRenderSaftRows(array $rows)
{
	global $langs;

	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><th class="center"></th><th>'.$langs->trans('Document').'</th><th>'.$langs->trans('Customer').'</th><th>'.$langs->trans('Date').'</th><th>'.$langs->trans('Status').'</th><th class="right">'.$langs->trans('AmountTTC').'</th></tr>';
	foreach ($rows as $row) {
		$eligible = (string) $row['source_status'] === 'N';
		$imported = kreazsgoImportExists((string) $row['source_uid'], (string) $row['invoice_no']);
		print '<tr class="oddeven">';
		print '<td class="center">'.($eligible && !$imported ? '<input type="checkbox" name="selected[]" value="'.dol_escape_htmltag((string) $row['source_uid']).'">' : '').'</td>';
		print '<td>'.dol_escape_htmltag((string) $row['invoice_no']).'</td>';
		print '<td>'.dol_escape_htmltag((string) $row['customer']['name']).'</td>';
		print '<td>'.dol_escape_htmltag((string) $row['date']).'</td>';
		print '<td>'.($eligible ? $langs->trans('KreaZSGoNormal') : $langs->trans('KreaZSGoCanceled')).($imported ? ' - '.$langs->trans('KreaZSGoAlreadyImported') : '').'</td>';
		print '<td class="right">'.price((float) $row['totals']['gross']).'</td>';
		print '</tr>';
	}
	print '</table></div>';
}

/**
 * @param string $sourceUid Source identity
 * @param string $invoiceNo Invoice number
 * @return bool
 */
function kreazsgoImportExists($sourceUid, $invoiceNo)
{
	global $db, $conf;

	$sql = 'SELECT rowid FROM '.$db->prefix().'kreazsgo_import';
	$sql .= ' WHERE entity='.(int) $conf->entity;
	$sql .= " AND source_vat='".$db->escape(getDolGlobalString('KREAZSGO_SOURCE_VAT'))."'";
	$sql .= " AND (source_uid='".$db->escape($sourceUid)."' OR invoice_no='".$db->escape($invoiceNo)."') LIMIT 1";
	$resql = $db->query($sql);
	return $resql && $db->num_rows($resql) > 0;
}

/**
 * @param string|int $status ZS GO status code
 * @return string
 */
function kreazsgoApiStatusLabel($status)
{
	global $langs;

	$labels = array(
		'1' => $langs->trans('Draft'),
		'2' => $langs->trans('KreaZSGoOpen'),
		'5' => $langs->trans('KreaZSGoFinal'),
		'6' => $langs->trans('KreaZSGoCanceled'),
		'7' => $langs->trans('Paid'),
	);
	return $labels[(string) $status] ?? $langs->trans('Unknown');
}

/**
 * @return string Entity-owned SAF-T temp directory
 */
function kreazsgoSaftTempDir()
{
	global $conf;

	return DOL_DATA_ROOT.((int) $conf->entity > 1 ? '/'.(int) $conf->entity : '').'/kreazsgo/temp';
}

/**
 * @param string $token Session token
 * @return array<string,mixed>
 */
function kreazsgoGetSaftSession($token)
{
	global $conf;

	if (!preg_match('/^[a-f0-9]{32}$/', (string) $token)) {
		throw new InvalidArgumentException('Invalid SAF-T preview token.');
	}
	$session = $_SESSION['kreazsgo_saft'][$token] ?? null;
	if (!is_array($session) || (int) ($session['entity'] ?? 0) !== (int) $conf->entity || (int) ($session['expires'] ?? 0) < dol_now()) {
		throw new RuntimeException('The SAF-T preview expired. Upload the file again.');
	}
	$realPath = realpath((string) ($session['path'] ?? ''));
	$realDir = realpath(kreazsgoSaftTempDir());
	if ($realPath === false || $realDir === false || strpos($realPath, $realDir.DIRECTORY_SEPARATOR) !== 0) {
		throw new RuntimeException('The SAF-T preview file is outside the entity-owned temporary directory.');
	}
	$session['path'] = $realPath;
	return $session;
}

/**
 * Remove expired, session-owned SAF-T temporary files.
 */
function kreazsgoCleanupSaftSessions()
{
	if (empty($_SESSION['kreazsgo_saft']) || !is_array($_SESSION['kreazsgo_saft'])) {
		return;
	}
	foreach ($_SESSION['kreazsgo_saft'] as $token => $session) {
		if (!is_array($session) || (int) ($session['expires'] ?? 0) >= dol_now()) {
			continue;
		}
		$path = (string) ($session['path'] ?? '');
		$realPath = realpath($path);
		$realDir = realpath(kreazsgoSaftTempDir());
		if ($realPath !== false && $realDir !== false && strpos($realPath, $realDir.DIRECTORY_SEPARATOR) === 0) {
			@unlink($realPath);
		}
		unset($_SESSION['kreazsgo_saft'][$token]);
	}
}
