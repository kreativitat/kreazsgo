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
 * \file core/modules/modKreaZSGo.class.php
 * \ingroup kreazsgo
 * \brief Module descriptor for the ZS GO invoice integration.
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Module descriptor for KreaZSGo.
 */
class modKreaZSGo extends DolibarrModules
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf;

		$this->db = $db;
		// Stable module ID in the registered Kreativität Works range (156550-156599).
		$this->numero = 156569;
		$this->rights_class = 'kreazsgo';
		$this->family = 'Kreativität Works';
		$this->module_position = '90';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'ModuleKreaZSGoDesc';
		$this->descriptionlong = 'ModuleKreaZSGoDescLong';
		$this->editor_name = 'Kreativität Works';
		$this->editor_url = 'https://kreativitat.com';
		$this->version = '1.5.2';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'file-invoice-dollar';

		$this->module_parts = array(
			'triggers' => 1,
			'login' => 0,
			'substitutions' => 0,
			'menus' => 0,
			'tpl' => 0,
			'barcode' => 0,
			'models' => 0,
			'printing' => 0,
			'theme' => 0,
			'css' => array(),
			'js' => array(),
			'hooks' => array(),
			'moduleforexternal' => 0,
		);

		$this->dirs = array('/kreazsgo/temp');
		$this->config_page_url = array('setup.php@kreazsgo');
		$this->hidden = getDolGlobalInt('MODULE_KREAZSGO_DISABLED');
		$this->depends = array('modSociete', 'modFacture', 'modProduct', 'modStock', 'modBanque', 'modAccounting');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('kreazsgo@kreazsgo');
		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(19, 0);
		$this->need_javascript_ajax = 0;
		$this->warnings_activation = array();
		$this->warnings_activation_ext = array();
		$this->const = array(
			1 => array('KREAZSGO_VERIFY_TLS', 'yesno', '1', 'Verify TLS certificates for ZS GO API calls', 0, 'current', 0),
			2 => array('KREAZSGO_CRON_ENABLED', 'yesno', '0', 'Enable automatic ZS GO invoice import', 0, 'current', 0),
			3 => array('KREAZSGO_CRON_INTERVAL_MINUTES', 'integer', '15', 'Automatic import interval in minutes', 0, 'current', 0),
			4 => array('KREAZSGO_CRON_LOOKBACK_DAYS', 'integer', '31', 'Number of source invoice days rechecked by automatic import', 0, 'current', 0),
			5 => array('KREAZSGO_CRON_MAX_IMPORTS', 'integer', '100', 'Maximum new invoices created by one automatic import run', 0, 'current', 0),
			6 => array('KREAZSGO_WAREHOUSE_ID', 'integer', '0', 'Warehouse used by native invoice validation and stock movements', 0, 'current', 0),
			7 => array('KREAZSGO_BANK_ACCOUNT_ID', 'integer', '0', 'Bank account receiving imported customer payments', 0, 'current', 0),
			8 => array('KREAZSGO_PAYMENT_MODE_TRANSFER', 'chaine', 'TRF', 'Dolibarr payment mode for ZS GO bank transfers', 0, 'current', 0),
			9 => array('KREAZSGO_PAYMENT_MODE_CARD', 'chaine', 'CDB', 'Dolibarr payment mode for ZS GO card receipts', 0, 'current', 0),
			10 => array('KREAZSGO_PRODUCT_ACCOUNT', 'chaine', '7121', 'Accounting account for product sales', 0, 'current', 0),
			11 => array('KREAZSGO_SERVICE_ACCOUNT', 'chaine', '721', 'Accounting account for service sales', 0, 'current', 0),
			12 => array('KREAZSGO_VAT_ACCOUNT', 'chaine', '2433', 'Accounting account for sales VAT', 0, 'current', 0),
			13 => array('KREAZSGO_CUSTOMER_ACCOUNT', 'chaine', '21', 'General customer accounting account', 0, 'current', 0),
			14 => array('KREAZSGO_SALES_JOURNAL', 'chaine', 'VT', 'Sales accounting journal', 0, 'current', 0),
			15 => array('KREAZSGO_BANK_JOURNAL', 'chaine', 'BQ', 'Bank accounting journal', 0, 'current', 0),
			16 => array('KREAZSGO_OUTBOUND_PAYMENT_ENABLED', 'yesno', '0', 'Create ZS GO receipts for Dolibarr customer payments', 0, 'current', 0),
			17 => array('KREAZSGO_OUTBOUND_RECEIPT_SERIES_ID', 'chaine', '', 'ZS GO receipt series identifier', 0, 'current', 0),
			18 => array('KREAZSGO_OUTBOUND_RECEIPT_TYPE_ID', 'chaine', '', 'ZS GO RC document-type identifier', 0, 'current', 0),
			19 => array('KREAZSGO_OUTBOUND_PAYMENT_METHOD_TRANSFER_ID', 'chaine', '', 'ZS GO bank-transfer method identifier', 0, 'current', 0),
			20 => array('KREAZSGO_OUTBOUND_PAYMENT_METHOD_CARD_ID', 'chaine', '', 'ZS GO card method identifier', 0, 'current', 0),
		);

		if (!isModEnabled('kreazsgo')) {
			$conf->kreazsgo = new stdClass();
			$conf->kreazsgo->enabled = 0;
		}

		$this->tabs = array();
		$this->dictionaries = array();
		$this->boxes = array();
		$cronInterval = (int) getDolGlobalInt('KREAZSGO_CRON_INTERVAL_MINUTES', 15);
		if (!in_array($cronInterval, array(5, 15, 30, 60, 180), true)) {
			$cronInterval = 15;
		}
		$this->cronjobs = array(
			0 => array(
				'label' => 'KreaZSGoAutomaticInvoiceImport',
				'jobtype' => 'method',
				'class' => '/kreazsgo/class/kreazsgocron.class.php',
				'objectname' => 'KreaZSGoCron',
				'method' => 'importLatestInvoices',
				'parameters' => '',
				'comment' => 'Synchronize eligible ZS GO invoices through products, validation, stock, payment, bank, and accounting lifecycles.',
				'frequency' => $cronInterval,
				'unitfrequency' => 60,
				'priority' => 40,
				'status' => 1,
				'test' => 'isModEnabled("kreazsgo") && isModEnabled("cron") && getDolGlobalInt("KREAZSGO_CRON_ENABLED", 0)',
				'datestart' => dol_now() + 300,
			),
			1 => array(
				'label' => 'KreaZSGoOutboundPaymentSync',
				'jobtype' => 'method',
				'class' => '/kreazsgo/class/kreazsgocron.class.php',
				'objectname' => 'KreaZSGoCron',
				'method' => 'exportCustomerPayments',
				'parameters' => '',
				'comment' => 'Create and reconcile ZS GO customer receipts queued by native Dolibarr payments.',
				'frequency' => 5,
				'unitfrequency' => 60,
				'priority' => 35,
				'status' => 1,
				'test' => 'isModEnabled("kreazsgo") && isModEnabled("cron") && getDolGlobalInt("KREAZSGO_OUTBOUND_PAYMENT_ENABLED", 0)',
				'datestart' => dol_now() + 300,
			),
		);

		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = 15656901;
		$this->rights[$r][1] = 'Read ZS GO invoices and SAF-T previews';
		$this->rights[$r][4] = 'invoice';
		$this->rights[$r][5] = 'read';
		$r++;
		$this->rights[$r][0] = 15656902;
		$this->rights[$r][1] = 'Synchronize ZS GO invoices through native Dolibarr lifecycles';
		$this->rights[$r][4] = 'invoice';
		$this->rights[$r][5] = 'import';
		$r++;
		$this->rights[$r][0] = 15656903;
		$this->rights[$r][1] = 'Export Dolibarr customer payments as ZS GO receipts';
		$this->rights[$r][4] = 'payment';
		$this->rights[$r][5] = 'export';

		$this->menu = array();
		$this->menu[] = array(
			'fk_menu' => 'fk_mainmenu=tools',
			'type' => 'left',
			'titre' => 'KreaZSGoManualImport',
			'prefix' => img_picto('', $this->picto, 'class="pictofixedwidth valignmiddle"'),
			'mainmenu' => 'tools',
			'leftmenu' => 'kreazsgo',
			'url' => '/kreazsgo/kreazsgoindex.php?mainmenu=tools&leftmenu=kreazsgo',
			'langs' => 'kreazsgo@kreazsgo',
			'position' => 1000,
			'enabled' => "isModEnabled('kreazsgo')",
			'perms' => '$user->hasRight("kreazsgo", "invoice", "read")',
			'target' => '',
			'user' => 0,
		);
	}

	/**
	 * @param string $options Activation options
	 * @return int
	 */
	public function init($options = '')
	{
		$result = $this->_load_tables('/kreazsgo/sql/');
		if ($result < 0) {
			return -1;
		}

		$this->remove($options);
		return $this->_init(array($this->getCronJobActivationRepairSql(0), $this->getCronJobActivationRepairSql(1)), $options);
	}

	/**
	 * Normalize a same-label cron row without discarding execution history.
	 *
	 * @param int $index Cron descriptor index
	 * @return string Activation SQL
	 */
	private function getCronJobActivationRepairSql($index)
	{
		$cronJob = $this->cronjobs[(int) $index];
		$sql = 'UPDATE '.MAIN_DB_PREFIX.'cronjob SET';
		$sql .= " jobtype='".$this->db->escape($cronJob['jobtype'])."'";
		$sql .= ", classesname='".$this->db->escape($cronJob['class'])."'";
		$sql .= ", objectname='".$this->db->escape($cronJob['objectname'])."'";
		$sql .= ", methodename='".$this->db->escape($cronJob['method'])."'";
		$sql .= ", params='".$this->db->escape($cronJob['parameters'])."'";
		$sql .= ", module_name='".$this->db->escape($this->rights_class)."'";
		$sql .= ', priority='.(int) $cronJob['priority'];
		$sql .= ', frequency='.(int) $cronJob['frequency'];
		$sql .= ", unitfrequency='".$this->db->escape($cronJob['unitfrequency'])."'";
		$sql .= ", note='".$this->db->escape($cronJob['comment'])."'";
		$sql .= ", test='".$this->db->escape($cronJob['test'])."'";
		$sql .= ' WHERE entity=__ENTITY__';
		$sql .= " AND label='".$this->db->escape($cronJob['label'])."'";

		return $sql;
	}

	/**
	 * @param string $options Removal options
	 * @return int
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
