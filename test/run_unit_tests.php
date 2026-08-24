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

require_once __DIR__.'/../class/kreazsgosaftparser.class.php';
require_once __DIR__.'/../class/kreazsgoclient.class.php';

function assertSameValue($expected, $actual, $label)
{
	if ($expected !== $actual) {
		throw new RuntimeException($label.' failed: expected '.var_export($expected, true).', got '.var_export($actual, true));
	}
}

$parser = new KreaZSGoSaftParser();
$parsed = $parser->parseFile(__DIR__.'/fixtures/saft_minimal.xml', '999999990');
assertSameValue('1.04_01', $parsed['header']['version'], 'SAF-T version');
assertSameValue(1, count($parsed['invoices']), 'SAF-T invoice count');
assertSameValue('123.00', $parsed['invoices'][0]['totals']['gross'], 'SAF-T gross');
assertSameValue(1, $parsed['invoices'][0]['lines'][0]['line_type'], 'SAF-T service type');

$client = new KreaZSGoClient('https://999999990.app.zsgo.pt', '999999990', 'test@example.invalid', 'test');
$api = $client->normalizeInvoice(array(
	'id' => '11111111-1111-1111-1111-111111111111',
	'codename' => 'FA TEST/1', 'estado' => 5, 'data' => '2026-08-23', 'data_vencimento' => '2026-09-22',
	'clientes_nome' => 'API Test Customer', 'clientes_nif' => '999999990', 'clientes_morada1' => 'API Street',
	'clientes_codpostal' => '1000-001', 'clientes_localidade' => 'Lisbon', 'country_code' => 'PT',
	'documento_tipo' => array('sigla' => 'FA'), 'total_liquido' => '100.00', 'total_imposto' => '23.00', 'total_geral' => '123.00',
	'vendas_detalhes' => array(array('id' => 1, 'prod_referencia' => 'SVC', 'prod_descricao' => 'Service', 'prod_qtd' => '1', 'punit_sem_imposto' => '100', 'desconto_percent' => '0', 'total_liquido' => '100', 'imposto_taxa' => array('taxa' => '23'))),
), '11111111-1111-1111-1111-111111111111');
assertSameValue('FT', $api['invoice_type'], 'API invoice type mapping');
assertSameValue('API Street', $api['customer']['address'], 'API customer address');
assertSameValue('123.00', $api['totals']['gross'], 'API gross');

class KreaZSGoClientContractFake extends KreaZSGoClient
{
	public $requests = array();

	protected function requestJson($method, $path, array $payload, $authenticate, array $extraHeaders = array())
	{
		$this->requests[] = array('method' => $method, 'path' => $path, 'payload' => $payload);
		if ($path === '/api/v1/dynamic-options/get-data') {
			if ($payload['method'] === 'getProductTypesOptions') {
				return array('data' => array(array('id' => 'service-type', 'type' => 'S')));
			}
			if ($payload['method'] === 'getSeriesOptions') {
				return array('data' => array(array('id' => 5, 'name' => 'A')));
			}
			if ($payload['method'] === 'getDocumentTypesBillings') {
				return array('data' => array(array('id' => 6, 'sigla' => 'RC', 'name' => 'Receipt')));
			}
			if ($payload['method'] === 'getMethodPaymentsOptions') {
				return array('data' => array(array('id' => 'method-transfer', 'name' => 'Transfer')));
			}
		}
		if ($path === '/api/v1/billings/view-document') {
			return array('data' => array('document' => array(
				'codename' => 'FA A/99', 'estado' => 5, 'serie' => 'A', 'numero' => '99',
				'data' => '2026-08-24', 'data_vencimento' => '2026-08-24', 'clientes_id' => 'customer-1',
				'clientes_nome' => 'Customer', 'clientes_nif' => '999999990', 'documento_tipo' => array('sigla' => 'FA'),
				'total_liquido' => '10.00', 'total_imposto' => '2.30', 'total_geral' => '12.30',
				'vendas_detalhes' => array(array(
					'id' => 1, 'prod_descricao' => 'Service', 'prod_qtd' => '1', 'punit_sem_imposto' => '10',
					'total_liquido' => '10', 'imposto_taxa' => array('taxa' => '23'),
					'original_product' => array('id' => 'product-1', 'itemtype_id' => 'service-type'),
				)),
				'related' => array(array('documento_tipo' => array('sigla' => 'RC'), 'url' => '/treasury/customers/123', 'codename' => 'RC A/7')),
			)));
		}
		if ($path === '/api/v1/treasury/customers/view-document') {
			return array('data' => array('document' => array(
				'id' => 123, 'codename' => 'RC A/7', 'data' => '2026-08-24', 'total_geral' => '5.00',
				'clientes_id' => 'customer-1', 'clientes_nif' => '999999990', 'tipo_pagamento' => 'method-transfer',
				'observacoes' => 'KreaZSGo:10:payment:77', 'estado' => 5,
				'detalhes' => array(array(
					'documentos_cc_detalhes_id' => 'allocation-1', 'origem_serie' => 'A', 'origem_doc' => 'FA',
					'origem_numero' => '99', 'total_pago' => '5.00',
				)),
			)));
		}
		if ($path === '/api/v1/entities/payments/latest/1/100') {
			return array('data' => array('data' => array(array('id' => 'method-transfer', 'description' => 'Bank transfer'))));
		}
		if ($path === '/api/v1/treasury/get-documents') {
			return array('documents' => array(array('id' => 'invoice-1', 'codename' => 'FA A/99', 'total_pendente' => '7.30')));
		}
		if ($path === '/api/v1/treasury/simulate') {
			return array('data' => array('total_geral' => '5.00'));
		}
		if ($path === '/api/v1/treasury/customers/create') {
			return array('data' => array('id' => 123));
		}
		throw new RuntimeException('Unexpected fake request '.$path);
	}
}

$contractClient = new KreaZSGoClientContractFake('https://999999990.app.zsgo.pt', '999999990', 'test@example.invalid', 'test');
$receiptOptions = $contractClient->getReceiptOptions();
assertSameValue('5', (string) $receiptOptions['series'][0]['id'], 'Receipt series options');
assertSameValue('RC', $receiptOptions['document_types'][0]['sigla'], 'Receipt document type options');
assertSameValue('method-transfer', $receiptOptions['payment_methods'][0]['id'], 'Receipt payment method options');
$partialInvoice = $contractClient->fetchInvoice('11111111-1111-1111-1111-111111111111');
assertSameValue('customer-1', $partialInvoice['customer']['source_uid'], 'API customer source identifier');
assertSameValue('A', $partialInvoice['source_series'], 'API invoice source series');
assertSameValue(1, count($partialInvoice['receipts']), 'Partial receipt discovery on unpaid invoice');
assertSameValue('5.00', $partialInvoice['receipts'][0]['amount'], 'Partial receipt allocation');
assertSameValue('KreaZSGo:10:payment:77', $partialInvoice['receipts'][0]['observations'], 'Receipt idempotency marker');
assertSameValue(1, count($contractClient->listPendingCustomerDocuments('customer-1')), 'Pending customer documents');
assertSameValue('5.00', $contractClient->simulateCustomerReceipt(array(array('punit' => '5.00')))['data']['total_geral'], 'Receipt simulation');
assertSameValue(123, $contractClient->createCustomerReceipt(array('total' => '5.00'))['data']['id'], 'Receipt creation contract');
$receipt = $contractClient->fetchCustomerReceipt(123);
assertSameValue('allocation-1', $receipt['allocations'][0]['allocation_uid'], 'Receipt allocation readback');
assertSameValue('KreaZSGo:10:payment:77', $receipt['observations'], 'Receipt note readback');

echo "KreaZSGo unit tests: OK\n";
