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
 * \file core/triggers/interface_99_modKreaZSGo_KreaZSGoTriggers.class.php
 * \ingroup kreazsgo
 * \brief Capture native customer payments in the transactional outbound outbox.
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';
require_once dirname(__DIR__, 2).'/class/kreazsgooutbound.class.php';

/**
 * KreaZSGo native payment trigger handler.
 */
class InterfaceKreaZSGoTriggers extends DolibarrTriggers
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		parent::__construct($db);
		$this->name = 'KreaZSGoTriggers';
		$this->family = 'kreazsgo';
		$this->description = 'Queues Dolibarr customer payments for safe ZS GO receipt synchronization.';
		$this->version = '1.5.0';
		$this->picto = 'file-invoice-dollar';
	}

	/**
	 * @param string    $action Trigger action
	 * @param object    $object Native payment object
	 * @param User      $user Acting user
	 * @param Translate $langs Translation handler
	 * @param Conf      $conf Configuration handler
	 * @return int Negative on error, zero when out of scope, positive when queued
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('kreazsgo') || !getDolGlobalInt('KREAZSGO_OUTBOUND_PAYMENT_ENABLED', 0)) {
			return 0;
		}
		if (!in_array($action, array('PAYMENT_CUSTOMER_CREATE', 'PAYMENT_CUSTOMER_DELETE'), true)) {
			return 0;
		}
		$paymentId = (int) ($object->id ?? $object->rowid ?? 0);
		try {
			$outbound = new KreaZSGoOutboundPayment(
				$this->db,
				(int) $conf->entity,
				getDolGlobalString('KREAZSGO_SOURCE_VAT')
			);
			if ($action === 'PAYMENT_CUSTOMER_CREATE') {
				return $outbound->enqueue($paymentId, $user);
			}
			return $outbound->guardDeletion($paymentId);
		} catch (Throwable $e) {
			$this->error = $e->getMessage();
			$this->errors = array($this->error);
			dol_syslog(__METHOD__.': '.$this->error, LOG_ERR);
			return -1;
		}
	}
}
