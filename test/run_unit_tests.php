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

echo "KreaZSGo unit tests: OK\n";
