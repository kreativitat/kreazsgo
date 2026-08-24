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
 * \file admin/setup.php
 * \ingroup kreazsgo
 * \brief Entity-scoped KreaZSGo configuration.
 */

$res = 0;
if (!$res && !empty($_SERVER['CONTEXT_DOCUMENT_ROOT'])) {
	$res = @include rtrim((string) $_SERVER['CONTEXT_DOCUMENT_ROOT'], '/').'/main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formsetup.class.php';
require_once __DIR__.'/../lib/kreazsgo.lib.php';
require_once __DIR__.'/../class/kreazsgoclient.class.php';
require_once __DIR__.'/../class/kreazsgocron.class.php';

/** @var Conf $conf */
/** @var DoliDB $db */
/** @var Translate $langs */
/** @var User $user */

$langs->loadLangs(array('admin', 'kreazsgo@kreazsgo'));
$action = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');

if (!$user->admin) {
	accessforbidden();
}
if (!isModEnabled('kreazsgo')) {
	accessforbidden($langs->trans('ModuleNotEnabled'));
}

$warehouseOptions = array();
$resql = $db->query('SELECT rowid, ref, lieu FROM '.$db->prefix().'entrepot WHERE entity='.(int) $conf->entity.' AND statut=1 ORDER BY ref');
while ($resql && ($row = $db->fetch_object($resql))) {
	$warehouseOptions[(string) $row->rowid] = $row->ref.($row->lieu ? ' - '.$row->lieu : '');
}
$bankOptions = array();
$resql = $db->query('SELECT rowid, ref, label FROM '.$db->prefix().'bank_account WHERE entity='.(int) $conf->entity.' AND clos=0 ORDER BY ref');
while ($resql && ($row = $db->fetch_object($resql))) {
	$bankOptions[(string) $row->rowid] = $row->ref.($row->label ? ' - '.$row->label : '');
}
$paymentOptions = array();
$resql = $db->query('SELECT code, libelle FROM '.$db->prefix().'c_paiement WHERE active=1 ORDER BY code');
while ($resql && ($row = $db->fetch_object($resql))) {
	$paymentOptions[(string) $row->code] = $row->code.' - '.$row->libelle;
}
$productAccountOptions = array();
$vatAccountOptions = array();
$customerAccountOptions = array();
$resql = $db->query('SELECT account_number, label FROM '.$db->prefix().'accounting_account WHERE entity='.(int) $conf->entity.' AND active=1 ORDER BY account_number');
while ($resql && ($row = $db->fetch_object($resql))) {
	$number = (string) $row->account_number;
	$label = $number.' - '.$row->label;
	if (strpos($number, '7') === 0) {
		$productAccountOptions[$number] = $label;
	}
	if (strpos($number, '243') === 0) {
		$vatAccountOptions[$number] = $label;
	}
	if (strpos($number, '21') === 0) {
		$customerAccountOptions[$number] = $label;
	}
}
$salesJournalOptions = array();
$bankJournalOptions = array();
$resql = $db->query('SELECT code, label, nature FROM '.$db->prefix().'accounting_journal WHERE entity='.(int) $conf->entity.' AND active=1 ORDER BY code');
while ($resql && ($row = $db->fetch_object($resql))) {
	if ((int) $row->nature === 2) {
		$salesJournalOptions[(string) $row->code] = $row->code.' - '.$langs->trans($row->label);
	} elseif ((int) $row->nature === 4) {
		$bankJournalOptions[(string) $row->code] = $row->code.' - '.$langs->trans($row->label);
	}
}
$hasOpenFiscalPeriod = false;
$resql = $db->query('SELECT rowid FROM '.$db->prefix().'accounting_fiscalyear WHERE entity='.(int) $conf->entity.' AND statut=0 LIMIT 1');
if ($resql && $db->num_rows($resql) > 0) {
	$hasOpenFiscalPeriod = true;
}

$zsgoSeriesOptions = array();
$zsgoReceiptTypeOptions = array();
$zsgoPaymentMethodOptions = array();
$outboundOptionWarning = '';
$currentSeries = getDolGlobalString('KREAZSGO_OUTBOUND_RECEIPT_SERIES_ID');
if ($currentSeries !== '') {
	$zsgoSeriesOptions[$currentSeries] = $currentSeries.' - '.$langs->trans('KreaZSGoConfiguredValue');
}
$currentReceiptType = getDolGlobalString('KREAZSGO_OUTBOUND_RECEIPT_TYPE_ID');
if ($currentReceiptType !== '') {
	$zsgoReceiptTypeOptions[$currentReceiptType] = $currentReceiptType.' - '.$langs->trans('KreaZSGoConfiguredValue');
}
foreach (array(
	getDolGlobalString('KREAZSGO_OUTBOUND_PAYMENT_METHOD_TRANSFER_ID'),
	getDolGlobalString('KREAZSGO_OUTBOUND_PAYMENT_METHOD_CARD_ID'),
) as $currentPaymentMethod) {
	if ($currentPaymentMethod !== '') {
		$zsgoPaymentMethodOptions[$currentPaymentMethod] = $currentPaymentMethod.' - '.$langs->trans('KreaZSGoConfiguredValue');
	}
}
if (getDolGlobalString('KREAZSGO_BASE_URL') !== ''
	&& getDolGlobalString('KREAZSGO_SOURCE_VAT') !== ''
	&& getDolGlobalString('KREAZSGO_USERNAME') !== ''
	&& getDolGlobalString('KREAZSGO_PASSWORD_KEY') !== '') {
	try {
		$receiptOptions = KreaZSGoClient::fromDolibarrConfiguration()->getReceiptOptions();
		foreach ($receiptOptions['series'] as $row) {
			$id = trim((string) ($row['id'] ?? ''));
			$label = trim((string) ($row['name'] ?? $row['description'] ?? $row['label'] ?? ''));
			if ($id !== '') {
				$zsgoSeriesOptions[$id] = $id.($label !== '' ? ' - '.$label : '');
			}
		}
		foreach ($receiptOptions['document_types'] as $row) {
			$id = trim((string) ($row['id'] ?? ''));
			$sigla = strtoupper(trim((string) ($row['sigla'] ?? '')));
			$label = trim((string) ($row['name'] ?? $row['description'] ?? ''));
			if ($id !== '' && $sigla === 'RC') {
				$zsgoReceiptTypeOptions[$id] = $id.' - RC'.($label !== '' ? ' - '.$label : '');
			}
		}
		foreach ($receiptOptions['payment_methods'] as $row) {
			$id = trim((string) ($row['id'] ?? ''));
			$label = trim((string) ($row['name'] ?? $row['description'] ?? $row['label'] ?? ''));
			if ($id !== '') {
				$zsgoPaymentMethodOptions[$id] = $id.($label !== '' ? ' - '.$label : '');
			}
		}
	} catch (Throwable $e) {
		$outboundOptionWarning = $langs->trans('KreaZSGoOutboundOptionsUnavailable', $e->getMessage());
		dol_syslog('KreaZSGo setup could not load receipt options: '.$e->getMessage(), LOG_WARNING);
	}
}

if ($action === 'update') {
	$validSelections = array(
		'KREAZSGO_CRON_INTERVAL_MINUTES' => array(5, 15, 30, 60, 180),
		'KREAZSGO_CRON_LOOKBACK_DAYS' => array(1, 7, 14, 31, 90, 365),
		'KREAZSGO_CRON_MAX_IMPORTS' => array(25, 50, 100, 250, 500, 1000),
	);
	foreach ($validSelections as $name => $allowed) {
		if (!GETPOSTISSET($name) || !in_array(GETPOSTINT($name), $allowed, true)) {
			setEventMessages($langs->trans('KreaZSGoInvalidCronConfiguration'), null, 'errors');
			$action = '';
			break;
		}
	}
	$configSelections = array(
		'KREAZSGO_WAREHOUSE_ID' => $warehouseOptions,
		'KREAZSGO_BANK_ACCOUNT_ID' => $bankOptions,
		'KREAZSGO_PAYMENT_MODE_TRANSFER' => $paymentOptions,
		'KREAZSGO_PAYMENT_MODE_CARD' => $paymentOptions,
		'KREAZSGO_PRODUCT_ACCOUNT' => $productAccountOptions,
		'KREAZSGO_SERVICE_ACCOUNT' => $productAccountOptions,
		'KREAZSGO_VAT_ACCOUNT' => $vatAccountOptions,
		'KREAZSGO_CUSTOMER_ACCOUNT' => $customerAccountOptions,
		'KREAZSGO_SALES_JOURNAL' => $salesJournalOptions,
		'KREAZSGO_BANK_JOURNAL' => $bankJournalOptions,
	);
	foreach ($configSelections as $name => $allowed) {
		$value = GETPOST($name, 'alphanohtml');
		if ($value === '' || !array_key_exists($value, $allowed)) {
			setEventMessages($langs->trans('KreaZSGoInvalidLifecycleConfiguration'), null, 'errors');
			$action = '';
			break;
		}
	}
	if ($action === 'update' && GETPOSTINT('KREAZSGO_OUTBOUND_PAYMENT_ENABLED')) {
		$outboundSelections = array(
			'KREAZSGO_OUTBOUND_RECEIPT_SERIES_ID' => $zsgoSeriesOptions,
			'KREAZSGO_OUTBOUND_RECEIPT_TYPE_ID' => $zsgoReceiptTypeOptions,
			'KREAZSGO_OUTBOUND_PAYMENT_METHOD_TRANSFER_ID' => $zsgoPaymentMethodOptions,
			'KREAZSGO_OUTBOUND_PAYMENT_METHOD_CARD_ID' => $zsgoPaymentMethodOptions,
		);
		foreach ($outboundSelections as $name => $allowed) {
			$value = GETPOST($name, 'alphanohtml');
			if ($value === '' || !array_key_exists($value, $allowed)) {
				setEventMessages($langs->trans('KreaZSGoInvalidOutboundConfiguration'), null, 'errors');
				$action = '';
				break;
			}
		}
	}
}

$formSetup = new FormSetup($db);

$item = $formSetup->newItem('KREAZSGO_BASE_URL');
$item->fieldParams['isMandatory'] = 1;
$item->fieldAttr['placeholder'] = 'https://999999990.app.zsgo.pt';
$item->cssClass = 'minwidth500';
$item->helpText = $langs->transnoentities('KREAZSGO_BASE_URLTooltip');

$item = $formSetup->newItem('KREAZSGO_SOURCE_VAT');
$item->fieldParams['isMandatory'] = 1;
$item->fieldAttr['placeholder'] = '999999990';
$item->helpText = $langs->transnoentities('KREAZSGO_SOURCE_VATTooltip');

$item = $formSetup->newItem('KREAZSGO_USERNAME');
$item->fieldParams['isMandatory'] = 1;
$item->cssClass = 'minwidth300';

$item = $formSetup->newItem('KREAZSGO_PASSWORD_KEY')->setAsSecureKey();
$item->fieldParams['isMandatory'] = 1;
$item->helpText = $langs->transnoentities('KREAZSGO_PASSWORD_KEYTooltip');

$item = $formSetup->newItem('KREAZSGO_VERIFY_TLS')->setAsYesNo();
$item->helpText = $langs->transnoentities('KREAZSGO_VERIFY_TLSTooltip');

$item = $formSetup->newItem('KREAZSGO_CRON_ENABLED')->setAsYesNo();
$item->helpText = $langs->transnoentities('KREAZSGO_CRON_ENABLEDTooltip');

$item = $formSetup->newItem('KREAZSGO_CRON_INTERVAL_MINUTES')->setAsSelect(array(
	'5' => $langs->trans('KreaZSGoMinutes', 5),
	'15' => $langs->trans('KreaZSGoMinutes', 15),
	'30' => $langs->trans('KreaZSGoMinutes', 30),
	'60' => $langs->trans('KreaZSGoMinutes', 60),
	'180' => $langs->trans('KreaZSGoMinutes', 180),
));
$item->helpText = $langs->transnoentities('KREAZSGO_CRON_INTERVAL_MINUTESTooltip');

$item = $formSetup->newItem('KREAZSGO_CRON_LOOKBACK_DAYS')->setAsSelect(array(
	'1' => $langs->trans('KreaZSGoDays', 1),
	'7' => $langs->trans('KreaZSGoDays', 7),
	'14' => $langs->trans('KreaZSGoDays', 14),
	'31' => $langs->trans('KreaZSGoDays', 31),
	'90' => $langs->trans('KreaZSGoDays', 90),
	'365' => $langs->trans('KreaZSGoDays', 365),
));
$item->helpText = $langs->transnoentities('KREAZSGO_CRON_LOOKBACK_DAYSTooltip');

$item = $formSetup->newItem('KREAZSGO_CRON_MAX_IMPORTS')->setAsSelect(array(
	'25' => '25',
	'50' => '50',
	'100' => '100',
	'250' => '250',
	'500' => '500',
	'1000' => '1000',
));
$item->helpText = $langs->transnoentities('KREAZSGO_CRON_MAX_IMPORTSTooltip');

$item = $formSetup->newItem('KREAZSGO_WAREHOUSE_ID')->setAsSelect($warehouseOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_WAREHOUSE_IDTooltip');

$item = $formSetup->newItem('KREAZSGO_BANK_ACCOUNT_ID')->setAsSelect($bankOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_BANK_ACCOUNT_IDTooltip');

$item = $formSetup->newItem('KREAZSGO_PAYMENT_MODE_TRANSFER')->setAsSelect($paymentOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_PAYMENT_MODE_TRANSFERTooltip');

$item = $formSetup->newItem('KREAZSGO_PAYMENT_MODE_CARD')->setAsSelect($paymentOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_PAYMENT_MODE_CARDTooltip');

$item = $formSetup->newItem('KREAZSGO_PRODUCT_ACCOUNT')->setAsSelect($productAccountOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_PRODUCT_ACCOUNTTooltip');

$item = $formSetup->newItem('KREAZSGO_SERVICE_ACCOUNT')->setAsSelect($productAccountOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_SERVICE_ACCOUNTTooltip');

$item = $formSetup->newItem('KREAZSGO_VAT_ACCOUNT')->setAsSelect($vatAccountOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_VAT_ACCOUNTTooltip');

$item = $formSetup->newItem('KREAZSGO_CUSTOMER_ACCOUNT')->setAsSelect($customerAccountOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_CUSTOMER_ACCOUNTTooltip');

$item = $formSetup->newItem('KREAZSGO_SALES_JOURNAL')->setAsSelect($salesJournalOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_SALES_JOURNALTooltip');

$item = $formSetup->newItem('KREAZSGO_BANK_JOURNAL')->setAsSelect($bankJournalOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_BANK_JOURNALTooltip');

$item = $formSetup->newItem('KREAZSGO_OUTBOUND_PAYMENT_ENABLED')->setAsYesNo();
$item->helpText = $langs->transnoentities('KREAZSGO_OUTBOUND_PAYMENT_ENABLEDTooltip');

$item = $formSetup->newItem('KREAZSGO_OUTBOUND_RECEIPT_SERIES_ID')->setAsSelect($zsgoSeriesOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_OUTBOUND_RECEIPT_SERIES_IDTooltip');

$item = $formSetup->newItem('KREAZSGO_OUTBOUND_RECEIPT_TYPE_ID')->setAsSelect($zsgoReceiptTypeOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_OUTBOUND_RECEIPT_TYPE_IDTooltip');

$item = $formSetup->newItem('KREAZSGO_OUTBOUND_PAYMENT_METHOD_TRANSFER_ID')->setAsSelect($zsgoPaymentMethodOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_OUTBOUND_PAYMENT_METHOD_TRANSFER_IDTooltip');

$item = $formSetup->newItem('KREAZSGO_OUTBOUND_PAYMENT_METHOD_CARD_ID')->setAsSelect($zsgoPaymentMethodOptions);
$item->helpText = $langs->transnoentities('KREAZSGO_OUTBOUND_PAYMENT_METHOD_CARD_IDTooltip');

if ($action === 'testconnection') {
	$postedToken = GETPOST('token', 'alphanohtml');
	if ($postedToken === '' || !function_exists('currentToken') || !hash_equals((string) currentToken(), (string) $postedToken)) {
		accessforbidden('Invalid CSRF token.');
	}

	try {
		$client = KreaZSGoClient::fromDolibarrConfiguration();
		$result = $client->testConnection();
		setEventMessages($langs->trans('KreaZSGoConnectionSuccess', (int) $result['invoice_count']), null, 'mesgs');
	} catch (Throwable $e) {
		dol_syslog('KreaZSGo setup connection test failed: '.$e->getMessage(), LOG_ERR);
		setEventMessages($langs->trans('KreaZSGoConnectionFailed', $e->getMessage()), null, 'errors');
	}
}

include DOL_DOCUMENT_ROOT.'/core/actions_setmoduleoptions.inc.php';

if ($action === 'update') {
	$conf->setEntityValues($db, (int) $conf->entity);
	$syncResult = KreaZSGoCron::synchronizeSchedule(
		$db,
		(int) $conf->entity,
		(int) getDolGlobalInt('KREAZSGO_CRON_INTERVAL_MINUTES', KreaZSGoCron::DEFAULT_INTERVAL_MINUTES)
	);
	if ($syncResult < 0) {
		setEventMessages($langs->trans('KreaZSGoCronScheduleUpdateFailed', $db->lasterror()), null, 'errors');
	} elseif ($syncResult === 0) {
		setEventMessages($langs->trans('KreaZSGoCronMissing'), null, 'warnings');
	}
}

$helpUrl = '';
$title = 'KreaZSGoSetup';
llxHeader('', $langs->trans($title), $helpUrl, '', 0, 0, '', '', '', 'mod-kreazsgo page-admin');

$linkback = '<a href="'.($backtopage ? $backtopage : DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">';
$linkback .= img_picto($langs->trans('BackToModuleList'), 'back', 'class="pictofixedwidth"');
$linkback .= '<span class="hideonsmartphone">'.$langs->trans('BackToModuleList').'</span></a>';
print load_fiche_titre($langs->trans($title), $linkback, 'title_setup');

$head = kreazsgoAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans($title), -1, 'kreazsgo@kreazsgo');
print '<div class="opacitymedium">'.$langs->trans('KreaZSGoSetupPage').'</div><br>';
print $formSetup->generateOutput(true);

if ($outboundOptionWarning !== '') {
	print '<div class="warning">'.img_picto('', 'warning', 'class="pictofixedwidth"');
	print dol_escape_htmltag($outboundOptionWarning).'</div><br>';
}

if (!$hasOpenFiscalPeriod) {
	print '<div class="warning">'.img_picto('', 'warning', 'class="pictofixedwidth"');
	print $langs->trans('KreaZSGoNoOpenFiscalPeriod').'</div><br>';
}

print '<div class="info">';
print $langs->trans(
	'KreaZSGoCronSummary',
	(int) getDolGlobalInt('KREAZSGO_CRON_INTERVAL_MINUTES', KreaZSGoCron::DEFAULT_INTERVAL_MINUTES),
	(int) getDolGlobalInt('KREAZSGO_CRON_LOOKBACK_DAYS', KreaZSGoCron::DEFAULT_LOOKBACK_DAYS),
	(int) getDolGlobalInt('KREAZSGO_CRON_MAX_IMPORTS', KreaZSGoCron::DEFAULT_MAX_IMPORTS)
);
if (isModEnabled('cron')) {
	print ' <a href="'.DOL_URL_ROOT.'/cron/list.php?mainmenu=tools&amp;leftmenu=cron">'.$langs->trans('KreaZSGoOpenCronJobs').'</a>';
}
print '</div>';

print '<div class="tabsAction">';
print '<form method="post" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="testconnection">';
print '<button class="butAction" type="submit">'.$langs->trans('KreaZSGoTestConnection').'</button>';
print '</form>';
print '</div>';

print dol_get_fiche_end();
llxFooter();
$db->close();
