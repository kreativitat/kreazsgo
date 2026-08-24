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
 * Authenticated, read-oriented HTTP client for the ZS GO web API.
 */
class KreaZSGoClient
{
	/** @var string */
	private $baseUrl;
	/** @var string */
	private $sourceVat;
	/** @var string */
	private $username;
	/** @var string */
	private $password;
	/** @var bool */
	private $verifyTls;
	/** @var string */
	private $cookieFile;
	/** @var bool */
	private $authenticated = false;
	/** @var array<string,string>|null */
	private $itemTypeMap;
	/** @var array<string,string>|null */
	private $paymentMethodMap;

	/**
	 * @param string $baseUrl ZS GO tenant URL
	 * @param string $sourceVat Tenant VAT identifier
	 * @param string $username Login email
	 * @param string $password Login password
	 * @param bool   $verifyTls Verify server certificates
	 */
	public function __construct($baseUrl, $sourceVat, $username, $password, $verifyTls = true)
	{
		if (!function_exists('curl_init')) {
			throw new RuntimeException('The PHP cURL extension is required.');
		}

		$this->sourceVat = preg_replace('/\D+/', '', (string) $sourceVat);
		$this->baseUrl = rtrim((string) $baseUrl, '/');
		$this->username = trim((string) $username);
		$this->password = (string) $password;
		$this->verifyTls = (bool) $verifyTls;
		$this->validateConfiguration();

		$this->cookieFile = tempnam(sys_get_temp_dir(), 'kreazsgo_cookie_');
		if ($this->cookieFile === false) {
			throw new RuntimeException('Unable to create the protected ZS GO cookie file.');
		}
		@chmod($this->cookieFile, 0600);
	}

	/**
	 * Build a client from current-entity Dolibarr constants.
	 *
	 * @return self
	 */
	public static function fromDolibarrConfiguration()
	{
		return new self(
			getDolGlobalString('KREAZSGO_BASE_URL'),
			getDolGlobalString('KREAZSGO_SOURCE_VAT'),
			getDolGlobalString('KREAZSGO_USERNAME'),
			getDolGlobalString('KREAZSGO_PASSWORD_KEY'),
			(bool) getDolGlobalInt('KREAZSGO_VERIFY_TLS', 1)
		);
	}

	/**
	 * Remove the transient session cookie file.
	 */
	public function __destruct()
	{
		if ($this->cookieFile !== '' && is_file($this->cookieFile)) {
			@unlink($this->cookieFile);
		}
	}

	/**
	 * Verify authentication and invoice read permission.
	 *
	 * @return array{invoice_count:int}
	 */
	public function testConnection()
	{
		$result = $this->listInvoices('', '', 1, 1);
		return array('invoice_count' => (int) $result['total']);
	}

	/**
	 * List invoice headers for a date range.
	 *
	 * @param string $from YYYY-MM-DD or blank
	 * @param string $to YYYY-MM-DD or blank
	 * @param int    $page Page number
	 * @param int    $perPage Page size
	 * @return array{rows:array<int,array<string,mixed>>,total:int,page:int,per_page:int}
	 */
	public function listInvoices($from = '', $to = '', $page = 1, $perPage = 100)
	{
		$page = max(1, (int) $page);
		$perPage = max(1, min(500, (int) $perPage));
		$payload = array('page' => $page, 'perPage' => $perPage, 'tipo' => 0);
		if ($from !== '') {
			$this->assertIsoDate($from);
			$payload['emissao_inicial'] = $from;
		}
		if ($to !== '') {
			$this->assertIsoDate($to);
			$payload['emissao_final'] = $to;
		}

		$path = ($from !== '' || $to !== '') ? '/api/v1/billings/search/' : '/api/v1/billings/latest/';
		$response = $this->requestJson('POST', $path.$page.'/'.$perPage, $payload, true);
		$container = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;
		$rows = $this->extractRows($container);
		$total = $this->extractInteger($container, array('total', 'total_records', 'count'), count($rows));

		return array('rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage);
	}

	/**
	 * Fetch and normalize one invoice detail.
	 *
	 * @param string $sourceId ZS GO UUID
	 * @return array<string,mixed>
	 */
	public function fetchInvoice($sourceId)
	{
		$sourceId = trim((string) $sourceId);
		if (!preg_match('/^[a-f0-9-]{32,40}$/i', $sourceId)) {
			throw new InvalidArgumentException('Invalid ZS GO invoice identifier.');
		}

		$response = $this->requestJson('POST', '/api/v1/billings/view-document', array('page' => 'billings', 'id' => $sourceId), true);
		$data = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;
		$document = isset($data['document']) && is_array($data['document']) ? $data['document'] : $data;
		if (empty($document) || (!isset($document['codename']) && !isset($document['codname']))) {
			throw new RuntimeException('ZS GO returned an incomplete invoice detail response.');
		}

		$this->loadItemTypeMap();
		$invoice = $this->normalizeInvoice($document, $sourceId);
		$invoice['receipts'] = $this->normalizeReceiptAllocations($document);
		return $invoice;
	}

	/**
	 * Return the current receipt-creation options exposed by ZS GO.
	 *
	 * @return array{series:array<int,array<string,mixed>>,document_types:array<int,array<string,mixed>>,payment_methods:array<int,array<string,mixed>>}
	 */
	public function getReceiptOptions()
	{
		$seriesResponse = $this->requestJson(
			'POST',
			'/api/v1/dynamic-options/get-data',
			array('method' => 'getSeriesOptions', 'context' => 'create'),
			true
		);
		$typeResponse = $this->requestJson(
			'POST',
			'/api/v1/dynamic-options/get-data',
			array('method' => 'getDocumentTypesBillings', 'filterSigla' => array('RC', 'RGC')),
			true
		);
		$paymentResponse = $this->requestJson(
			'POST',
			'/api/v1/dynamic-options/get-data',
			array('method' => 'getMethodPaymentsOptions', 'entity' => 'sale'),
			true
		);

		return array(
			'series' => $this->optionRows($seriesResponse),
			'document_types' => $this->optionRows($typeResponse),
			'payment_methods' => $this->optionRows($paymentResponse),
		);
	}

	/**
	 * List customer documents that currently have an allocatable balance.
	 *
	 * @param string $customerId Stable ZS GO customer identifier
	 * @return array<int,array<string,mixed>>
	 */
	public function listPendingCustomerDocuments($customerId)
	{
		$customerId = trim((string) $customerId);
		if ($customerId === '') {
			throw new InvalidArgumentException('The ZS GO customer identifier is required.');
		}
		$response = $this->requestJson('POST', '/api/v1/treasury/get-documents', array('cliente' => $customerId), true);
		return $this->extractRows($response);
	}

	/**
	 * Ask ZS GO to calculate a receipt before the fiscal write.
	 *
	 * @param array<int,array<string,mixed>> $documents Pending-document allocations
	 * @return array<string,mixed>
	 */
	public function simulateCustomerReceipt(array $documents)
	{
		if (empty($documents)) {
			throw new InvalidArgumentException('At least one ZS GO receipt allocation is required.');
		}
		return $this->requestJson('POST', '/api/v1/treasury/simulate', array('documents' => $documents), true);
	}

	/**
	 * Create a ZS GO customer receipt.
	 *
	 * @param array<string,mixed> $payload Validated receipt payload
	 * @return array<string,mixed>
	 */
	public function createCustomerReceipt(array $payload)
	{
		return $this->requestJson('POST', '/api/v1/treasury/customers/create', $payload, true);
	}

	/**
	 * Fetch and normalize one ZS GO customer receipt.
	 *
	 * @param string|int $receiptId Stable receipt identifier
	 * @return array<string,mixed>
	 */
	public function fetchCustomerReceipt($receiptId)
	{
		$receiptId = trim((string) $receiptId);
		if ($receiptId === '' || !ctype_digit($receiptId)) {
			throw new InvalidArgumentException('Invalid ZS GO customer receipt identifier.');
		}
		$response = $this->requestJson(
			'POST',
			'/api/v1/treasury/customers/view-document',
			array('page' => 'customers', 'id' => (int) $receiptId),
			true
		);
		$data = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;
		$receipt = isset($data['document']) && is_array($data['document']) ? $data['document'] : $data;
		if (empty($receipt)) {
			throw new RuntimeException('ZS GO returned an incomplete customer receipt response.');
		}

		return $this->normalizeCustomerReceipt($receipt, $receiptId);
	}

	/**
	 * Start a SAF-T export through the same authenticated API.
	 *
	 * @param array<string,mixed> $payload Validated export payload
	 * @return array<string,mixed>
	 */
	public function requestSaftExport(array $payload)
	{
		return $this->requestJson('POST', '/api/v1/documents/export/saft', $payload, true);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function listSaftExports()
	{
		$response = $this->requestJson('POST', '/api/v1/documents/export/saft/history', array(), true);
		$data = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;
		return $this->extractRows($data);
	}

	/**
	 * Convert a ZS GO document response to the module canonical invoice shape.
	 *
	 * @param array<string,mixed> $document Raw API document
	 * @param string              $sourceId Stable API UUID
	 * @return array<string,mixed>
	 */
	public function normalizeInvoice(array $document, $sourceId)
	{
		$typeData = isset($document['documento_tipo']) && is_array($document['documento_tipo']) ? $document['documento_tipo'] : array();
		$customer = isset($document['cliente']) && is_array($document['cliente']) ? $document['cliente'] : array();
		$statusData = isset($document['status']) && is_array($document['status']) ? $document['status'] : array();
		$lines = array();
		$rawLines = isset($document['vendas_detalhes']) && is_array($document['vendas_detalhes']) ? $document['vendas_detalhes'] : array();
		foreach ($rawLines as $index => $line) {
			if (!is_array($line)) {
				continue;
			}
			$taxData = isset($line['imposto_taxa']) && is_array($line['imposto_taxa']) ? $line['imposto_taxa'] : array();
			$originalProduct = isset($line['original_product']) && is_array($line['original_product']) ? $line['original_product'] : array();
			$itemTypeId = (string) ($originalProduct['itemtype_id'] ?? '');
			$sourceItemType = is_array($this->itemTypeMap) ? (string) ($this->itemTypeMap[$itemTypeId] ?? '') : '';
			$lines[] = array(
				'line_number' => (string) ($line['id'] ?? ($index + 1)),
				'product_source_uid' => (string) ($originalProduct['id'] ?? $line['prod_id'] ?? ''),
				'product_code' => (string) ($line['prod_referencia'] ?? ''),
				'product_barcode' => (string) ($originalProduct['barcode'] ?? ''),
				'description' => trim((string) ($line['prod_descricao'] ?? $line['item_obs'] ?? 'ZS GO invoice line')),
				'quantity' => $this->decimalString($line['prod_qtd'] ?? '0'),
				'unit_price_ht' => $this->decimalString($line['punit_sem_imposto'] ?? '0'),
				'discount_percent' => $this->decimalString($line['desconto_percent'] ?? '0'),
				'vat_rate' => $this->decimalString($taxData['taxa'] ?? '0'),
				'net_total' => $this->decimalString($line['total_liquido'] ?? $line['total'] ?? '0'),
				'line_type' => $sourceItemType === 'S' ? 1 : 0,
			);
		}

		$country = strtoupper(trim((string) ($customer['country_code'] ?? $document['country_code'] ?? 'PT')));
		$vat = (string) ($document['clientes_nif'] ?? $customer['cliente_nif'] ?? '');
		$invoiceType = strtoupper(trim((string) ($typeData['sigla'] ?? $document['sigla'] ?? '')));
		if ($invoiceType === 'FA') {
			$invoiceType = 'FT';
		}

		return array(
			'source_kind' => 'api',
			'source_uid' => (string) $sourceId,
			'source_series' => trim((string) ($document['serie'] ?? '')),
			'source_number' => trim((string) ($document['numero'] ?? '')),
			'invoice_no' => trim((string) ($document['codename'] ?? $document['codname'] ?? '')),
			'invoice_type' => $invoiceType,
			'source_status' => (string) ($document['estado'] ?? $statusData['code'] ?? ''),
			'source_hash' => trim((string) ($document['hash'] ?? '')),
			'date' => substr((string) ($document['data'] ?? ''), 0, 10),
			'due_date' => substr((string) ($document['data_vencimento'] ?? ''), 0, 10),
			'currency' => strtoupper((string) ($document['moeda'] ?? 'EUR')),
			'customer' => array(
				'source_uid' => trim((string) ($customer['id'] ?? $document['clientes_id'] ?? $document['cliente_id'] ?? '')),
				'name' => trim((string) ($document['clientes_nome'] ?? $customer['nome'] ?? 'ZS GO customer')),
				'vat' => preg_replace('/\s+/', '', $vat),
				'country' => $country !== '' ? $country : 'PT',
				'address' => trim((string) ($document['clientes_morada1'] ?? $customer['morada1'] ?? '')),
				'zip' => trim((string) ($document['clientes_codpostal'] ?? $customer['codpostal'] ?? '')),
				'town' => trim((string) ($document['clientes_localidade'] ?? $customer['localidade'] ?? $customer['cidade'] ?? '')),
				'email' => trim((string) ($customer['email'] ?? '')),
			),
			'lines' => $lines,
			'totals' => array(
				'net' => $this->decimalString($document['total_liquido'] ?? '0'),
				'tax' => $this->decimalString($document['total_imposto'] ?? '0'),
				'gross' => $this->decimalString($document['total_geral'] ?? $document['total'] ?? '0'),
			),
		);
	}

	/**
	 * Resolve customer-receipt allocations for this source invoice.
	 *
	 * @param array<string,mixed> $document Raw ZS GO invoice document
	 * @return array<int,array<string,mixed>>
	 */
	private function normalizeReceiptAllocations(array $document)
	{
		$series = trim((string) ($document['serie'] ?? ''));
		$number = trim((string) ($document['numero'] ?? ''));
		$allocations = array();
		foreach ((array) ($document['related'] ?? array()) as $related) {
			if (!is_array($related)) {
				continue;
			}
			$type = isset($related['documento_tipo']) && is_array($related['documento_tipo'])
				? strtoupper(trim((string) ($related['documento_tipo']['sigla'] ?? '')))
				: '';
			if ($type !== 'RC') {
				continue;
			}
			$url = (string) ($related['url'] ?? '');
			if (!preg_match('~/treasury/customers/([0-9]+)$~', $url, $matches)) {
				throw new RuntimeException('ZS GO returned a customer receipt without a stable identifier.');
			}
			$receiptId = (int) $matches[1];
			$receipt = $this->fetchCustomerReceipt($receiptId);
			$this->loadPaymentMethodMap();
			$methodId = trim((string) ($receipt['payment_method_uid'] ?? ''));
			foreach ((array) ($receipt['allocations'] ?? array()) as $detail) {
				if (!is_array($detail)
					|| trim((string) ($detail['source_series'] ?? '')) !== $series
					|| trim((string) ($detail['source_number'] ?? '')) !== $number) {
					continue;
				}
				$allocationId = trim((string) ($detail['allocation_uid'] ?? ''));
				if ($allocationId === '') {
					throw new RuntimeException('ZS GO returned a receipt allocation without a stable identifier.');
				}
				$allocations[] = array(
					'source_uid' => (string) $receiptId,
					'allocation_uid' => $allocationId,
					'receipt_no' => trim((string) ($receipt['receipt_no'] ?? $related['codename'] ?? 'RC')),
					'date' => (string) $receipt['date'],
					'amount' => $this->decimalString($detail['amount'] ?? '0'),
					'payment_method_uid' => $methodId,
					'payment_method' => (string) ($this->paymentMethodMap[$methodId] ?? ''),
					'observations' => (string) ($receipt['observations'] ?? ''),
				);
			}
		}

		return $allocations;
	}

	/**
	 * Normalize a raw customer receipt into stable fiscal and allocation fields.
	 *
	 * @param array<string,mixed> $receipt Raw ZS GO receipt
	 * @param string              $fallbackId Requested receipt identifier
	 * @return array<string,mixed>
	 */
	private function normalizeCustomerReceipt(array $receipt, $fallbackId)
	{
		$allocations = array();
		foreach ((array) ($receipt['detalhes'] ?? array()) as $detail) {
			if (!is_array($detail)) {
				continue;
			}
			$allocationUid = trim((string) ($detail['documentos_cc_detalhes_id'] ?? ''));
			if ($allocationUid === '') {
				throw new RuntimeException('ZS GO returned a receipt allocation without a stable identifier.');
			}
			$allocations[] = array(
				'allocation_uid' => $allocationUid,
				'source_series' => trim((string) ($detail['origem_serie'] ?? '')),
				'source_document' => trim((string) ($detail['origem_doc'] ?? '')),
				'source_number' => trim((string) ($detail['origem_numero'] ?? '')),
				'amount' => $this->decimalString($detail['total_pago'] ?? '0'),
			);
		}

		return array(
			'source_uid' => trim((string) ($receipt['id'] ?? $receipt['documentos_cc_id'] ?? $fallbackId)),
			'receipt_no' => trim((string) ($receipt['codename'] ?? '')),
			'date' => substr((string) ($receipt['data_hora'] ?? $receipt['data'] ?? ''), 0, 10),
			'total' => $this->decimalString($receipt['total_geral'] ?? $receipt['total'] ?? '0'),
			'customer_uid' => trim((string) ($receipt['clientes_id'] ?? '')),
			'customer_vat' => preg_replace('/\s+/', '', (string) ($receipt['clientes_nif'] ?? '')),
			'payment_method_uid' => trim((string) ($receipt['tipo_pagamento'] ?? '')),
			'observations' => trim((string) ($receipt['observacoes'] ?? '')),
			'status' => (string) ($receipt['estado'] ?? ''),
			'allocations' => $allocations,
		);
	}

	/**
	 * @param array<string,mixed> $response Dynamic-options response
	 * @return array<int,array<string,mixed>>
	 */
	private function optionRows(array $response)
	{
		$data = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;
		return $this->extractRows($data);
	}

	/**
	 * Load ZS GO payment-method UUID labels once per authenticated client.
	 */
	private function loadPaymentMethodMap()
	{
		if (is_array($this->paymentMethodMap)) {
			return;
		}
		$response = $this->requestJson('POST', '/api/v1/entities/payments/latest/1/100', array(), true);
		$container = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;
		$rows = $this->extractRows($container);
		$this->paymentMethodMap = array();
		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}
			$id = trim((string) ($row['id'] ?? ''));
			$label = trim((string) ($row['description'] ?? ''));
			if ($id !== '' && $label !== '') {
				$this->paymentMethodMap[$id] = $label;
			}
		}
	}

	/**
	 * Load ZS GO product-type UUID semantics once per authenticated client.
	 */
	private function loadItemTypeMap()
	{
		if (is_array($this->itemTypeMap)) {
			return;
		}
		$response = $this->requestJson(
			'POST',
			'/api/v1/dynamic-options/get-data',
			array('method' => 'getProductTypesOptions'),
			true
		);
		$rows = isset($response['data']) && is_array($response['data']) ? $response['data'] : array();
		$map = array();
		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}
			$id = trim((string) ($row['id'] ?? ''));
			$type = strtoupper(trim((string) ($row['type'] ?? '')));
			if ($id !== '' && in_array($type, array('P', 'S', 'O'), true)) {
				$map[$id] = $type;
			}
		}
		if (empty($map)) {
			throw new RuntimeException('ZS GO returned no usable product-type options.');
		}
		$this->itemTypeMap = $map;
	}

	/**
	 * Authenticate with Laravel Sanctum cookie/CSRF flow.
	 */
	private function authenticate()
	{
		if ($this->authenticated) {
			return;
		}

		$this->requestRaw('GET', '/sanctum/csrf-cookie', null, array(), false);
		$csrf = $this->readXsrfCookie();
		if ($csrf === '') {
			throw new RuntimeException('ZS GO did not issue a CSRF cookie.');
		}

		$response = $this->requestJson(
			'POST',
			'/api/v1/user/auth',
			array('email' => $this->username, 'password' => $this->password),
			false,
			array('X-XSRF-TOKEN: '.$csrf)
		);
		if (!isset($response['data']) && empty($response['redirect'])) {
			throw new RuntimeException('ZS GO authentication returned an unexpected response.');
		}
		$this->authenticated = true;
	}

	/**
	 * @param string              $method HTTP method
	 * @param string              $path Same-tenant path
	 * @param array<string,mixed> $payload JSON body
	 * @param bool                $authenticate Authenticate first
	 * @param array<int,string>   $extraHeaders Additional headers
	 * @return array<string,mixed>
	 */
	protected function requestJson($method, $path, array $payload, $authenticate, array $extraHeaders = array())
	{
		if ($authenticate) {
			$this->authenticate();
			$csrf = $this->readXsrfCookie();
			if ($csrf !== '') {
				$extraHeaders[] = 'X-XSRF-TOKEN: '.$csrf;
			}
		}

		$body = json_encode($payload);
		if ($body === false) {
			throw new RuntimeException('Unable to encode the ZS GO request.');
		}
		$extraHeaders[] = 'Content-Type: application/json';
		$extraHeaders[] = 'Accept: application/json';
		$raw = $this->requestRaw($method, $path, $body, $extraHeaders, true);
		if ($raw === '') {
			return array();
		}
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			throw new RuntimeException('ZS GO returned malformed JSON.');
		}
		return $decoded;
	}

	/**
	 * @param string            $method HTTP method
	 * @param string            $path Same-tenant path
	 * @param string|null       $body Request body
	 * @param array<int,string> $headers HTTP headers
	 * @param bool              $expectBody Whether a body is expected
	 * @return string
	 */
	private function requestRaw($method, $path, $body, array $headers, $expectBody)
	{
		if ($path === '' || $path[0] !== '/') {
			throw new InvalidArgumentException('ZS GO API paths must be relative to the configured tenant.');
		}
		$url = $this->baseUrl.$path;
		$headers[] = 'Origin: '.$this->baseUrl;
		$headers[] = 'Referer: '.$this->baseUrl.'/';
		$headers[] = 'X-Requested-With: XMLHttpRequest';

		$curl = curl_init($url);
		if ($curl === false) {
			throw new RuntimeException('Unable to initialize the ZS GO HTTP request.');
		}
		$options = array(
			CURLOPT_CUSTOMREQUEST => strtoupper($method),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 45,
			CURLOPT_SSL_VERIFYHOST => $this->verifyTls ? 2 : 0,
			CURLOPT_SSL_VERIFYPEER => $this->verifyTls,
			CURLOPT_COOKIEFILE => $this->cookieFile,
			CURLOPT_COOKIEJAR => $this->cookieFile,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_USERAGENT => 'KreaZSGo/1.5.0 Dolibarr',
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
		);
		if ($body !== null) {
			$options[CURLOPT_POSTFIELDS] = $body;
		}
		curl_setopt_array($curl, $options);
		$response = curl_exec($curl);
		$status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
		$error = curl_error($curl);
		curl_close($curl);

		if ($response === false) {
			throw new RuntimeException('ZS GO transport error: '.$error);
		}
		if (strlen($response) > 20 * 1024 * 1024) {
			throw new RuntimeException('ZS GO response exceeded the 20 MiB safety limit.');
		}
		if ($status < 200 || $status >= 300) {
			$message = 'ZS GO API request failed with HTTP '.$status.'.';
			$decoded = json_decode($response, true);
			if (is_array($decoded) && !empty($decoded['message']) && is_string($decoded['message'])) {
				$message .= ' '.dol_trunc(strip_tags($decoded['message']), 180);
			}
			throw new RuntimeException($message);
		}
		if ($expectBody && $response === '') {
			throw new RuntimeException('ZS GO returned an empty response.');
		}
		return (string) $response;
	}

	/**
	 * Enforce the tenant URL/VAT binding to prevent SSRF and cross-company access.
	 */
	private function validateConfiguration()
	{
		$parts = parse_url($this->baseUrl);
		$host = isset($parts['host']) ? strtolower($parts['host']) : '';
		$expectedHost = $this->sourceVat.'.app.zsgo.pt';
		if (($parts['scheme'] ?? '') !== 'https' || $host !== $expectedHost || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
			throw new InvalidArgumentException('The ZS GO URL must be the HTTPS tenant URL matching the configured VAT identifier.');
		}
		if (!preg_match('/^[0-9]{9}$/', $this->sourceVat)) {
			throw new InvalidArgumentException('The ZS GO source VAT identifier must contain exactly nine digits.');
		}
		if (!filter_var($this->username, FILTER_VALIDATE_EMAIL) || $this->password === '') {
			throw new InvalidArgumentException('The ZS GO username or password is not configured.');
		}
	}

	/**
	 * @return string Decoded XSRF token
	 */
	private function readXsrfCookie()
	{
		if (!is_readable($this->cookieFile)) {
			return '';
		}
		$lines = file($this->cookieFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
		if (!is_array($lines)) {
			return '';
		}
		foreach ($lines as $line) {
			if ($line === '' || ($line[0] === '#' && strpos($line, '#HttpOnly_') !== 0)) {
				continue;
			}
			$fields = explode("\t", $line);
			if (count($fields) >= 7 && $fields[5] === 'XSRF-TOKEN') {
				return rawurldecode($fields[6]);
			}
		}
		return '';
	}

	/**
	 * @param array<string,mixed> $container Response container
	 * @return array<int,array<string,mixed>>
	 */
	private function extractRows(array $container)
	{
		foreach (array('data', 'records', 'documents', 'rows') as $key) {
			if (isset($container[$key]) && is_array($container[$key])) {
				$candidate = $container[$key];
				if ($this->isListOfArrays($candidate)) {
					return array_values($candidate);
				}
				if (isset($candidate['data']) && is_array($candidate['data']) && $this->isListOfArrays($candidate['data'])) {
					return array_values($candidate['data']);
				}
			}
		}
		return $this->isListOfArrays($container) ? array_values($container) : array();
	}

	/**
	 * @param array<mixed> $value Value to inspect
	 * @return bool
	 */
	private function isListOfArrays(array $value)
	{
		if ($value === array()) {
			return true;
		}
		foreach ($value as $row) {
			if (!is_array($row)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<string,mixed> $container Response container
	 * @param array<int,string>   $keys Candidate keys
	 * @param int                 $default Default value
	 * @return int
	 */
	private function extractInteger(array $container, array $keys, $default)
	{
		foreach ($keys as $key) {
			if (isset($container[$key]) && is_numeric($container[$key])) {
				return (int) $container[$key];
			}
			if (isset($container['data'][$key]) && is_numeric($container['data'][$key])) {
				return (int) $container['data'][$key];
			}
		}
		return (int) $default;
	}

	/**
	 * @param mixed $value Numeric input
	 * @return string
	 */
	private function decimalString($value)
	{
		$value = trim(str_replace(',', '.', (string) $value));
		if (!preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/', $value)) {
			return '0';
		}
		return $value;
	}

	/**
	 * @param string $date YYYY-MM-DD
	 */
	private function assertIsoDate($date)
	{
		$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
		if (!$parsed || $parsed->format('Y-m-d') !== $date) {
			throw new InvalidArgumentException('Invalid ISO date supplied to the ZS GO API client.');
		}
	}
}
