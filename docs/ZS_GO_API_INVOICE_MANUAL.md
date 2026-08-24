# ZS GO API Invoice Integration Manual

Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>

This manual documents the ZS GO API calls implemented by KreaZSGo 1.5.1 and
the invoice data that the module consumes. It is an implementation reference,
not an official ZS GO API specification. Upstream response formats may change.

## Scope

KreaZSGo uses the authenticated ZS GO web API to:

- test access to an entity-specific tenant;
- discover invoice headers, optionally within a date range;
- retrieve full invoice details;
- resolve ZS GO product-type UUIDs as products or services;
- resolve customer receipts and payment-method UUIDs;
- create and verify ZS GO customer receipts for eligible Dolibarr payments; and
- synchronize eligible documents through native Dolibarr invoice, stock,
  payment, bank, and accounting lifecycles.

Invoice intake remains read-only. When explicitly enabled, the outbound payment
worker creates ZS GO `RC` customer receipts; it does not edit or cancel existing
ZS GO fiscal documents. Dolibarr writes remain limited to the configured entity
and use native business-object lifecycles.

## Tenant and configuration model

Each Dolibarr entity has its own configuration:

| Dolibarr constant | Purpose |
| --- | --- |
| `KREAZSGO_BASE_URL` | Tenant URL, exactly `https://<SOURCE_VAT>.app.zsgo.pt` |
| `KREAZSGO_SOURCE_VAT` | Nine-digit VAT number identifying the tenant |
| `KREAZSGO_USERNAME` | ZS GO login email |
| `KREAZSGO_PASSWORD_KEY` | ZS GO password stored as a Dolibarr secure key |
| `KREAZSGO_VERIFY_TLS` | Enables TLS certificate and hostname verification |
| `KREAZSGO_WAREHOUSE_ID` | Warehouse used by native invoice validation |
| `KREAZSGO_BANK_ACCOUNT_ID` | Bank account receiving imported receipts |
| `KREAZSGO_PAYMENT_MODE_TRANSFER` | Dolibarr payment mode for bank transfers |
| `KREAZSGO_PAYMENT_MODE_CARD` | Dolibarr payment mode for card receipts |
| `KREAZSGO_PRODUCT_ACCOUNT` | Product sales account |
| `KREAZSGO_SERVICE_ACCOUNT` | Service sales account |
| `KREAZSGO_VAT_ACCOUNT` | Sales VAT account |
| `KREAZSGO_CUSTOMER_ACCOUNT` | Customer control account |
| `KREAZSGO_SALES_JOURNAL` | Sales journal |
| `KREAZSGO_BANK_JOURNAL` | Bank journal |
| `KREAZSGO_OUTBOUND_PAYMENT_ENABLED` | Enables transactional queuing and post-commit ZS GO receipt creation |
| `KREAZSGO_OUTBOUND_RECEIPT_SERIES_ID` | Explicit ZS GO series for outbound receipts |
| `KREAZSGO_OUTBOUND_RECEIPT_TYPE_ID` | Explicit ZS GO document type; it must resolve to `RC` |
| `KREAZSGO_OUTBOUND_PAYMENT_METHOD_TRANSFER_ID` | ZS GO method UUID for the configured Dolibarr transfer mode |
| `KREAZSGO_OUTBOUND_PAYMENT_METHOD_CARD_ID` | ZS GO method UUID for the configured Dolibarr card mode |

The client rejects URLs that do not use HTTPS or whose hostname does not match
the configured VAT. User information and custom ports are not accepted. API
paths remain relative to that tenant, and HTTP redirects are not followed.

Never place real credentials, session cookies, or CSRF tokens in source code,
fixtures, logs, support tickets, or documentation.

## Authentication sequence

ZS GO uses a Laravel Sanctum cookie and CSRF flow. One client instance keeps a
temporary cookie jar for its lifetime and performs the following sequence once:

1. `GET /sanctum/csrf-cookie`
2. Read and URL-decode the `XSRF-TOKEN` cookie.
3. `POST /api/v1/user/auth` with the email and password.
4. Send the session cookies and `X-XSRF-TOKEN` header with later API requests.

Authentication request body:

```json
{
  "email": "api-user@example.invalid",
  "password": "<PASSWORD>"
}
```

Every request sends these same-tenant headers:

```http
Origin: https://<SOURCE_VAT>.app.zsgo.pt
Referer: https://<SOURCE_VAT>.app.zsgo.pt/
X-Requested-With: XMLHttpRequest
```

JSON requests also send:

```http
Accept: application/json
Content-Type: application/json
```

The client treats authentication as successful only when the JSON response has
a `data` value or a non-empty `redirect` value.

## Endpoint reference

| Method and path | Purpose | Current module use |
| --- | --- | --- |
| `GET /sanctum/csrf-cookie` | Starts the Sanctum CSRF session | All authenticated operations |
| `POST /api/v1/user/auth` | Authenticates the configured ZS GO user | All authenticated operations |
| `POST /api/v1/billings/latest/{page}/{perPage}` | Lists recent invoice headers without date filters | Setup connection test |
| `POST /api/v1/billings/search/{page}/{perPage}` | Lists invoice headers within a source-date range | Manual preview and automatic import |
| `POST /api/v1/billings/view-document` | Retrieves one complete invoice | Selected manual and automatic imports |
| `POST /api/v1/dynamic-options/get-data` | Resolves product-type UUID semantics | First invoice detail retrieved by a client instance |
| `POST /api/v1/treasury/customers/view-document` | Retrieves a related customer receipt and its invoice allocations | Paid-state reconciliation |
| `POST /api/v1/entities/payments/latest/{page}/{perPage}` | Resolves payment-method UUID descriptions | Payment-mode mapping |
| `POST /api/v1/treasury/get-documents` | Lists a customer's currently allocatable documents | Outbound receipt preflight |
| `POST /api/v1/treasury/simulate` | Calculates the selected receipt allocations | Outbound exact-total preflight |
| `POST /api/v1/treasury/customers/create` | Creates an `RC` customer receipt | Explicitly enabled outbound payment worker |
| `POST /api/v1/dynamic-options/get-data` | Resolves receipt series, document types, and sale payment methods | Setup and pre-write validation |
| `POST /api/v1/documents/export/saft` | Requests a SAF-T export | Client method available; not exposed by the current UI |
| `POST /api/v1/documents/export/saft/history` | Lists SAF-T export history | Client method available; not exposed by the current UI |

### List recent invoices

```http
POST /api/v1/billings/latest/1/100
```

```json
{
  "page": 1,
  "perPage": 100,
  "tipo": 0
}
```

`page` starts at 1. The client limits `perPage` to between 1 and 500.

### Search invoices by issue date

```http
POST /api/v1/billings/search/1/200
```

```json
{
  "page": 1,
  "perPage": 200,
  "tipo": 0,
  "emissao_inicial": "2026-08-01",
  "emissao_final": "2026-08-31"
}
```

Dates must use the strict `YYYY-MM-DD` format. Supplying either date makes the
client use the search endpoint. The manual preview requests at most 500 rows.
The automatic importer requests 200 rows per page, with a safety limit of 50
pages.

The client accepts list rows under `data`, `records`, `documents`, or `rows`,
including a nested `data.data` list. It reads the total count from `total`,
`total_records`, or `count`, falling back to the number of returned rows.

Invoice-header fields used by the module:

| Field | Use |
| --- | --- |
| `id` | Stable source UUID used to retrieve details and prevent duplicates |
| `codename` | Source invoice number |
| `estado` | Eligibility and status display |
| `data` | Invoice date display |
| `clientes_nome` | Customer display |
| `total` | Gross total display |

### Retrieve one invoice

```http
POST /api/v1/billings/view-document
```

```json
{
  "page": "billings",
  "id": "11111111-1111-1111-1111-111111111111"
}
```

The source identifier must contain 32 to 40 hexadecimal or hyphen characters.
The client accepts the invoice object directly, in `data`, or in
`data.document`. A usable response must contain `codename` or `codname`.

Header fields consumed during normalization:

| ZS GO field | Canonical or Dolibarr use |
| --- | --- |
| `codename` or `codname` | Source invoice number and Dolibarr `ref_client` |
| Detail request UUID | Source UID and Dolibarr `ref_ext` |
| `documento_tipo.sigla` or `sigla` | Portuguese invoice type; `FA` becomes `FT` |
| `estado` or `status.code` | Source status |
| `hash` | Fiscal hash recorded in the private note and audit row |
| `data` | Invoice date |
| `data_vencimento` | Due date; invoice date is used when absent |
| `moeda` | Currency; only `EUR` is accepted |
| `total_liquido` | Net total |
| `total_imposto` | VAT total |
| `total_geral` or `total` | Gross total |

Customer fields consumed:

| Preferred field | Fallback | Use |
| --- | --- | --- |
| `clientes_nome` | `cliente.nome` | Third-party name |
| `clientes_nif` | `cliente.cliente_nif` | Portuguese VAT number |
| `clientes_morada1` | `cliente.morada1` | Address |
| `clientes_codpostal` | `cliente.codpostal` | Postal code |
| `clientes_localidade` | `cliente.localidade` or `cliente.cidade` | Town |
| `cliente.email` | None | Email |
| `cliente.country_code` | Document `country_code`, then `PT` | Country |

Invoice lines are read from `vendas_detalhes`:

| ZS GO field | Canonical use |
| --- | --- |
| `id` | Source line number |
| `prod_referencia` | Product reference, prefixed to the Dolibarr description |
| `prod_descricao` or `item_obs` | Description |
| `prod_qtd` | Quantity |
| `punit_sem_imposto` | Unit price excluding VAT |
| `desconto_percent` | Discount percentage |
| `imposto_taxa.taxa` | VAT rate |
| `total_liquido` or `total` | Line net total used for reconciliation |
| `original_product.itemtype_id` | UUID resolved as a product or service type |

### Resolve product and service types

```http
POST /api/v1/dynamic-options/get-data
```

```json
{
  "method": "getProductTypesOptions"
}
```

The response is expected in `data` as rows containing `id` and `type`. Supported
types are:

| ZS GO type | Dolibarr line type |
| --- | --- |
| `S` | Service (`1`) |
| `P` | Product (`0`) |
| `O` | Product (`0`) |

The type map is loaded once per authenticated client instance. The importer
matches products only inside the active entity. It first uses the stable ZS GO
product identifier, then the normalized source reference, and creates a new
entity-local product or service when no match exists. A reference owned by a
different visible entity is never reused.

### Resolve customer receipts

Related `RC` documents are retrieved for both fully and partially paid invoices from
`/api/v1/treasury/customers/view-document`. Each matching allocation uses
`documentos_cc_detalhes_id` as its stable idempotency key and provides the
receipt date and exact amount. The receipt payment-method UUID is resolved
through `/api/v1/entities/payments/latest/1/100` and mapped to the configured
Dolibarr transfer or card payment mode.

### Create a receipt from a Dolibarr payment

`PAYMENT_CUSTOMER_CREATE` never makes an HTTP request. While Dolibarr still owns
the payment transaction, the KreaZSGo trigger stores the payment and its eligible
API-imported invoice allocations in the entity-scoped outbound outbox. A separate
five-minute native cron method, `KreaZSGoCron::exportCustomerPayments()`, performs
the remote work only after that transaction has committed.

The worker resolves current ZS GO options through `dynamic-options/get-data`:

- `getSeriesOptions` with `context=create`;
- `getDocumentTypesBillings` filtered to `RC` and `RGC`, while accepting only
  the configured `RC` type; and
- `getMethodPaymentsOptions` with `entity=sale`.

For each queued payment, `POST /api/v1/treasury/get-documents` receives the
stable source customer identifier in `cliente`. Every queued invoice must match
exactly one pending row by stable ID, exact document number, or exact
series/number, and its current `total_pendente` must cover the allocation.

The module then calls `POST /api/v1/treasury/simulate` with the selected pending
document rows. Each row retains the upstream fields and adds `key`, `punit`, and
`selected=true`. The simulated total must equal the tracked Dolibarr allocation
total to the cent.

Only after those checks does it call `POST /api/v1/treasury/customers/create`:

```json
{
  "client_id": "<ZS_GO_CUSTOMER_ID>",
  "nome": "Customer name",
  "clientes_nif": "999999990",
  "email": "customer@example.invalid",
  "series": "<CONFIGURED_SERIES_ID>",
  "doc_type": "<CONFIGURED_RC_TYPE_ID>",
  "date": "2026-08-24",
  "tipo_pagamento": "<CONFIGURED_METHOD_UUID>",
  "coin": "EUR",
  "obs": "KreaZSGo:<ENTITY>:payment:<PAYMENT_ID>",
  "total": "100.00",
  "desconto_tipo": 0,
  "desconto": 0,
  "documents": "<JSON_ENCODED_SELECTED_DOCUMENT_ROWS>",
  "page": "customers"
}
```

The `obs` marker is the remote idempotency marker. The worker directly reads the
created receipt and verifies its customer, date, method, total, marker, and every
allocation ID/amount before marking the outbox item successful.

One ZS GO receipt is created per Dolibarr payment. It may contain partial
allocations across multiple API-imported invoices, but all tracked invoices must
belong to the same stable ZS GO customer. Any allocation to a non-imported invoice
is deliberately excluded from the ZS GO receipt.

If transport or readback becomes ambiguous after the create attempt, the item
enters `reconcile`. It searches related receipts for the exact marker and never
automatically repeats the create request. Missing/ambiguous pending documents,
changed Dolibarr allocations, unsupported payment modes, or conflicting remote
balances enter `conflict` and require operator review. A Dolibarr payment may be
deleted while its item is only `pending` or `retry`; deletion is blocked once a
receipt exists or may exist.

### SAF-T export endpoints

`KreaZSGoClient` provides `requestSaftExport()` and `listSaftExports()` for the
two SAF-T endpoints. The current module does not define or validate a SAF-T
export request schema and does not expose these calls in the UI or cron job.
Do not build operational automation around them until the accepted payload and
response contract have been verified against the target ZS GO tenant.

The manual SAF-T fallback in KreaZSGo is separate: an operator uploads an
existing SAF-T 1.04_01 XML or ZIP file to Dolibarr for preview and import.

## Invoice eligibility

Observed ZS GO status values:

| Code | Meaning | Importable |
| --- | --- | --- |
| `1` | Draft | No |
| `2` | Open | Yes |
| `5` | Final | Yes |
| `6` | Canceled | No |
| `7` | Paid | Yes |

The importer also accepts the textual API statuses `OPEN`, `FINAL`, and `PAID`
after normalization. Supported Portuguese invoice types are `FT`, `FS`, `FR`,
and `NC`; source `FA` is normalized to `FT`. Only EUR documents with a valid
nine-digit Portuguese customer VAT number are accepted.

Before writing, the importer requires:

- at least one valid line;
- positive quantity, non-negative price, discount from 0 to 100, and VAT from
  0 to 100;
- sum of line net totals equal to the header net total; and
- net plus VAT equal to gross, exactly to the cent.

Each native lifecycle step is idempotent. A later failure leaves completed
native steps available for safe reconciliation on the next run.

## Manual import procedure

1. Enable KreaZSGo and configure it separately in the intended Dolibarr entity.
2. On the setup page, use **Test connection**. This authenticates and requests
   one recent invoice header without importing anything.
3. Grant **Read ZS GO invoices and SAF-T previews** to preview users.
4. Grant the KreaZSGo import right and all native lifecycle permissions only to
   import operators.
5. Open **Tools -> ZS GO invoice import**.
6. Select the issue-date range and search. The page returns at most 500 headers.
7. Select eligible, not-yet-imported documents and import them. One manual
   submission accepts at most 100 API invoice UUIDs.
8. Review the resulting invoice, product link, payment/bank state, and ledger
   entries.

Each document is retrieved in detail immediately before import. Existing audit
records are checked by entity, source VAT, source UID, or invoice number.

## Automatic import behavior

The native cron method is
`KreaZSGoCron::importLatestInvoices()` in
`class/kreazsgocron.class.php`. It:

- runs in the active cron entity only;
- refreshes tracked unpaid API invoices even when they are outside the date lookback;
- searches the configured overlapping issue-date window for new invoices;
- skips ineligible headers and audit-record duplicates before detail retrieval;
- creates no more than the configured number of new invoices per run; and
- retries incomplete native lifecycle steps idempotently.

A failed document is reported without undoing earlier successful documents. Any
document failure makes the cron result nonzero for operator visibility.

## Resulting Dolibarr records

For each accepted document, KreaZSGo:

1. Resolves a visible third party by VAT, preferring an entity-local match.
2. Creates an entity-local customer third party only when no visible match
   exists.
3. Resolves or creates entity-local products/services and binds invoice lines
   to the configured sales accounts.
4. Reloads the draft and verifies its entity, status, line net, net, VAT, and
   gross totals.
5. Writes an entity-scoped `llx_kreazsgo_import` audit row.
6. Validates the invoice with the configured warehouse, allowing Dolibarr's
   stock triggers to create movements for stockable products.
7. Creates idempotent customer payments and bank entries from receipt
   allocations, and requires paid source invoices to have zero remaining balance.
8. Writes balanced sales and bank bookkeeping entries through native
   `BookKeeping` objects.

The source number is stored as `ref_client`, the source UUID as `ref_ext`, and
source identity/status information is retained in the private note and audit
row. Dolibarr's negative-stock and fiscal-period controls remain authoritative.

## Transport and error handling

The client enforces:

- HTTPS-only requests to the configured tenant hostname;
- TLS verification by default;
- no HTTP redirect following;
- 10-second connection and 45-second total timeouts;
- HTTPS-only cURL protocols;
- a 20 MiB response-size limit;
- HTTP 2xx status codes; and
- valid, non-empty JSON for API responses that require a body.

Common failures:

| Error | Check |
| --- | --- |
| Tenant URL does not match the VAT | Confirm the exact `https://<VAT>.app.zsgo.pt` URL and nine-digit source VAT in the active entity |
| No CSRF cookie | Confirm the tenant is reachable and still uses the Sanctum flow |
| HTTP 401 or 419 | Recheck credentials, cookie handling, and the decoded `X-XSRF-TOKEN` header |
| HTTP 403 | Confirm the ZS GO account can read billing documents |
| Empty or malformed JSON | Confirm the upstream endpoint and response contract have not changed |
| Incomplete invoice detail | Confirm the response contains `codename` or `codname` and invoice data |
| No product-type options | Verify `getProductTypesOptions` still returns `id` and `type` rows |
| Exact-total reconciliation failure | Compare line net totals with document net, VAT, and gross values before retrying |
| Duplicate result | Inspect the entity-scoped KreaZSGo audit row and linked Dolibarr invoice; do not bypass idempotency |
| Insufficient warehouse stock | Add legitimate stock or change the source product classification; the module does not invent opening stock or bypass negative-stock policy |
| No active fiscal period | Create or open the correct fiscal period in native Accounting setup, then rerun synchronization |

Do not log full responses in production because invoice/customer data may be
personal or financially sensitive.

## Maintainer verification checklist

When the upstream API changes, verify all of the following against a controlled
tenant before releasing code:

- Sanctum authentication and cookie/CSRF handling;
- list pagination, total count, date filtering, and status values;
- invoice detail container and every consumed header, customer, and line field;
- product-type UUID mapping;
- exact-cent normalization and post-create Dolibarr readback;
- entity isolation and duplicate prevention; and
- both manual rendered UI behavior and the native cron result.

This document is licensed under GPL-3.0-or-later with the KreaZSGo module.
