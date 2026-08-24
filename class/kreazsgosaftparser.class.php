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
 * Strict Portuguese SAF-T 1.04_01 sales-invoice parser.
 */
class KreaZSGoSaftParser
{
	const NAMESPACE_10401 = 'urn:OECD:StandardAuditFile-Tax:PT_1.04_01';
	const MAX_FILE_SIZE = 52428800;

	/**
	 * @param string $path Source XML or ZIP path
	 * @param string $expectedVat Expected nine-digit company VAT
	 * @return array<string,mixed>
	 */
	public function parseFile($path, $expectedVat)
	{
		$path = (string) $path;
		if (!is_file($path) || !is_readable($path)) {
			throw new RuntimeException('The SAF-T file is not readable.');
		}
		$size = (int) filesize($path);
		if ($size <= 0 || $size > self::MAX_FILE_SIZE) {
			throw new RuntimeException('The SAF-T file is empty or exceeds the 50 MiB safety limit.');
		}

		$raw = $this->readXmlPayload($path);
		$fileSha256 = hash('sha256', $raw);
		$previous = libxml_use_internal_errors(true);
		$xml = simplexml_load_string($raw, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOBLANKS);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if (!$xml instanceof SimpleXMLElement) {
			throw new RuntimeException('The SAF-T XML is malformed.');
		}

		$namespaces = $xml->getNamespaces();
		$namespace = isset($namespaces['']) ? (string) $namespaces[''] : '';
		if ($namespace !== self::NAMESPACE_10401) {
			throw new RuntimeException('Only Portuguese SAF-T version 1.04_01 is supported.');
		}
		$xml->registerXPathNamespace('s', $namespace);

		$header = $this->first($xml->xpath('/s:AuditFile/s:Header'));
		if (!$header instanceof SimpleXMLElement) {
			throw new RuntimeException('The SAF-T header is missing.');
		}
		$sourceVat = $this->normalizeVat((string) $header->TaxRegistrationNumber);
		$expectedVat = $this->normalizeVat($expectedVat);
		if ($sourceVat === '' || $sourceVat !== $expectedVat) {
			throw new RuntimeException('The SAF-T company VAT does not match the active entity configuration.');
		}
		$currency = strtoupper(trim((string) $header->CurrencyCode));
		if ($currency !== 'EUR') {
			throw new RuntimeException('Only EUR SAF-T invoices are supported.');
		}

		$customers = $this->parseCustomers($xml);
		$productTypes = $this->parseProductTypes($xml);
		$invoices = array();
		$invoiceNodes = $xml->xpath('//s:SourceDocuments/s:SalesInvoices/s:Invoice');
		if (!is_array($invoiceNodes)) {
			$invoiceNodes = array();
		}
		foreach ($invoiceNodes as $invoiceNode) {
			$invoices[] = $this->parseInvoice($invoiceNode, $customers, $productTypes, $sourceVat, $currency, $fileSha256);
		}

		return array(
			'header' => array(
				'version' => (string) $header->AuditFileVersion,
				'source_vat' => $sourceVat,
				'company_name' => trim((string) $header->CompanyName),
				'currency' => $currency,
				'start_date' => (string) $header->StartDate,
				'end_date' => (string) $header->EndDate,
				'file_sha256' => $fileSha256,
			),
			'invoices' => $invoices,
		);
	}

	/**
	 * @param string $path XML or ZIP path
	 * @return string
	 */
	private function readXmlPayload($path)
	{
		$prefix = file_get_contents($path, false, null, 0, 4);
		if ($prefix !== false && substr($prefix, 0, 2) === "PK") {
			if (!class_exists('ZipArchive')) {
				throw new RuntimeException('The PHP ZIP extension is required to read compressed SAF-T files.');
			}
			$zip = new ZipArchive();
			if ($zip->open($path) !== true) {
				throw new RuntimeException('Unable to open the SAF-T ZIP archive.');
			}
			$xmlIndex = -1;
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$stat = $zip->statIndex($i);
				$name = is_array($stat) ? (string) ($stat['name'] ?? '') : '';
				if ($name !== '' && substr($name, -1) !== '/' && preg_match('/\.xml$/i', $name)) {
					if ($xmlIndex >= 0) {
						$zip->close();
						throw new RuntimeException('The SAF-T ZIP must contain exactly one XML file.');
					}
					if ((int) ($stat['size'] ?? 0) > self::MAX_FILE_SIZE) {
						$zip->close();
						throw new RuntimeException('The uncompressed SAF-T XML exceeds the 50 MiB safety limit.');
					}
					$xmlIndex = $i;
				}
			}
			if ($xmlIndex < 0) {
				$zip->close();
				throw new RuntimeException('The SAF-T ZIP does not contain an XML file.');
			}
			$raw = $zip->getFromIndex($xmlIndex, self::MAX_FILE_SIZE + 1);
			$zip->close();
		} else {
			$raw = file_get_contents($path);
		}

		if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_FILE_SIZE) {
			throw new RuntimeException('Unable to read a valid SAF-T XML payload.');
		}
		if (stripos($raw, '<!DOCTYPE') !== false || stripos($raw, '<!ENTITY') !== false) {
			throw new RuntimeException('SAF-T files containing DTD or entity declarations are not accepted.');
		}
		return $raw;
	}

	/**
	 * @param SimpleXMLElement $xml Root
	 * @return array<string,array<string,string>>
	 */
	private function parseCustomers(SimpleXMLElement $xml)
	{
		$result = array();
		$nodes = $xml->xpath('//s:MasterFiles/s:Customer');
		if (!is_array($nodes)) {
			return $result;
		}
		foreach ($nodes as $node) {
			$id = trim((string) $node->CustomerID);
			if ($id === '') {
				continue;
			}
			$address = $node->BillingAddress;
			$result[$id] = array(
				'name' => trim((string) $node->CompanyName),
				'vat' => $this->normalizeVat((string) $node->CustomerTaxID),
				'country' => strtoupper(trim((string) $address->Country)),
				'address' => trim((string) $address->AddressDetail),
				'zip' => trim((string) $address->PostalCode),
				'town' => trim((string) $address->City),
				'email' => trim((string) $node->Email),
			);
		}
		return $result;
	}

	/**
	 * @param SimpleXMLElement $xml Root
	 * @return array<string,int>
	 */
	private function parseProductTypes(SimpleXMLElement $xml)
	{
		$result = array();
		$nodes = $xml->xpath('//s:MasterFiles/s:Product');
		if (!is_array($nodes)) {
			return $result;
		}
		foreach ($nodes as $node) {
			$code = trim((string) $node->ProductCode);
			if ($code !== '') {
				$result[$code] = strtoupper(trim((string) $node->ProductType)) === 'S' ? 1 : 0;
			}
		}
		return $result;
	}

	/**
	 * @param SimpleXMLElement                  $node Invoice XML
	 * @param array<string,array<string,string>> $customers Customer map
	 * @param array<string,int>                 $productTypes Product type map
	 * @param string                            $sourceVat Source VAT
	 * @param string                            $currency Currency
	 * @param string                            $fileSha256 File digest
	 * @return array<string,mixed>
	 */
	private function parseInvoice(SimpleXMLElement $node, array $customers, array $productTypes, $sourceVat, $currency, $fileSha256)
	{
		$invoiceNo = trim((string) $node->InvoiceNo);
		$hash = trim((string) $node->Hash);
		$customerId = trim((string) $node->CustomerID);
		$customer = isset($customers[$customerId]) ? $customers[$customerId] : array(
			'name' => 'SAF-T customer '.$customerId,
			'vat' => '',
			'country' => 'PT',
			'address' => '',
			'zip' => '',
			'town' => '',
			'email' => '',
		);
		$lines = array();
		foreach ($node->Line as $index => $line) {
			if (isset($line->SettlementAmount) && (float) $this->decimal((string) $line->SettlementAmount) !== 0.0) {
				throw new RuntimeException('SAF-T line settlement amounts require explicit review before import.');
			}
			$productCode = trim((string) $line->ProductCode);
			$net = isset($line->CreditAmount) ? (string) $line->CreditAmount : (string) $line->DebitAmount;
			$lines[] = array(
				'line_number' => trim((string) $line->LineNumber) !== '' ? trim((string) $line->LineNumber) : (string) ($index + 1),
				'product_code' => $productCode,
				'description' => trim((string) $line->Description) !== '' ? trim((string) $line->Description) : trim((string) $line->ProductDescription),
				'quantity' => $this->decimal((string) $line->Quantity),
				'unit_price_ht' => $this->decimal((string) $line->UnitPrice),
				'discount_percent' => '0',
				'vat_rate' => $this->decimal((string) $line->Tax->TaxPercentage),
				'net_total' => $this->decimal($net),
				'line_type' => (int) ($productTypes[$productCode] ?? 0),
				'tax_exemption_reason' => trim((string) $line->TaxExemptionReason),
				'tax_exemption_code' => trim((string) $line->Tax->TaxExemptionCode),
			);
		}

		return array(
			'source_kind' => 'saft',
			'source_vat' => $sourceVat,
			'source_uid' => $hash !== '' ? $hash : $invoiceNo,
			'invoice_no' => $invoiceNo,
			'invoice_type' => strtoupper(trim((string) $node->InvoiceType)),
			'source_status' => strtoupper(trim((string) $node->DocumentStatus->InvoiceStatus)),
			'source_hash' => $hash,
			'date' => trim((string) $node->InvoiceDate),
			// SAF-T 1.04_01 does not define an invoice due-date element.
			'due_date' => '',
			'currency' => $currency,
			'customer' => $customer,
			'lines' => $lines,
			'totals' => array(
				'net' => $this->decimal((string) $node->DocumentTotals->NetTotal),
				'tax' => $this->decimal((string) $node->DocumentTotals->TaxPayable),
				'gross' => $this->decimal((string) $node->DocumentTotals->GrossTotal),
			),
			'file_sha256' => $fileSha256,
		);
	}

	/**
	 * @param array<int,SimpleXMLElement>|false $nodes XPath result
	 * @return SimpleXMLElement|null
	 */
	private function first($nodes)
	{
		return is_array($nodes) && isset($nodes[0]) ? $nodes[0] : null;
	}

	/**
	 * @param string $value Decimal string
	 * @return string
	 */
	private function decimal($value)
	{
		$value = trim(str_replace(',', '.', (string) $value));
		if (!preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/', $value)) {
			return '0';
		}
		return $value;
	}

	/**
	 * @param string $value VAT value
	 * @return string
	 */
	private function normalizeVat($value)
	{
		$value = strtoupper(trim((string) $value));
		$value = preg_replace('/^PT/', '', $value);
		return preg_replace('/\D+/', '', $value);
	}
}
