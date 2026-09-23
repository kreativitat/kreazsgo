# KreaZSGo for Dolibarr

KreaZSGo imports customer invoices from a ZS GO tenant into Dolibarr. It reads
the authenticated ZS GO API first and retains Portuguese SAF-T 1.04_01 XML/ZIP
upload as a controlled fallback.

It can also create the corresponding ZS GO customer receipt when a native
Dolibarr customer payment is allocated to an API-imported invoice.

Published by [Kreativität Works](https://kreativitat.com). The module appears in
the **Kreativität Works** family and uses stable module ID **156569** within the
[registered publisher range 156550–156599](https://wiki.dolibarr.org/index.php/List_of_modules_id).

## Safety model

- Every import is scoped to the active Dolibarr entity and configured source VAT.
- Products and services are resolved or created only in the active entity.
- Imported invoices are validated through Dolibarr's native lifecycle with the configured warehouse.
- ZS GO receipts create idempotent Dolibarr payments and bank entries; paid source invoices must finish with no remaining balance.
- Sales and bank entries require valid entity accounts, journals, and an active fiscal period; fiscal-period date rejections are reported as pending and retried idempotently.
- Net, VAT, and gross totals must reconcile to the cent before the transaction commits.
- A dedicated entity-scoped audit table prevents duplicate source imports.
- Draft, canceled, malformed, non-EUR, and unsupported source documents are rejected.
- Outbound receipt creation uses a transactional local outbox and a separate
  cron worker; an uncertain remote write is reconciled and is never blindly repeated.

## Requirements

- Dolibarr 19.0 or newer
- PHP 7.4 or newer with cURL, SimpleXML, and ZIP extensions
- Customer, Invoice, Product, Stock, Bank, and Accounting modules enabled
- An active entity warehouse, bank account with an accounting account, and active accounting fiscal period

## Installation and configuration

Install this directory as `custom/kreazsgo`, enable the module, and open its
setup page. Configure the HTTPS tenant URL, nine-digit company VAT, login email,
password, warehouse, bank account, payment modes, ledger accounts, and journals
separately in every Dolibarr entity that uses the integration.
Dolibarr stores the password as an encrypted secure-key constant.

When upgrading an already enabled installation from before 1.5.0, disable and re-enable
the module once in each intended entity so Dolibarr installs the outbox tables,
payment trigger, and both cron jobs. Then review the setup before enabling either
automatic direction.

The 1.5.2 branding update requires no database migration or module reactivation
when upgrading from 1.5.1. Refresh the Modules setup page to see the new family;
the module ID and permission IDs are unchanged.

Grant the read and import permissions only to the relevant users. The import
page can preview API invoices by date or preview a SAF-T XML/ZIP before selected
documents are imported. Both previews provide a form-scoped **Select all** button.

Outbound payment synchronization is disabled by default. Before enabling it,
select an active ZS GO receipt series, the `RC` document type, and explicit ZS GO
payment methods for the configured Dolibarr transfer and card modes. Grant the
KreaZSGo payment-export permission to the five-minute cron execution user.

The payment trigger does not call ZS GO. It records eligible allocations in the
same database transaction as the native payment. After commit, the cron worker
preflights the current ZS GO pending balance, simulates one receipt per Dolibarr
payment, creates it, and verifies the resulting fiscal receipt and allocations by
direct readback. Partial payments and payments covering multiple imported
invoices for the same ZS GO customer are supported. Allocations to invoices that
were not imported from the API remain local.

The manual importer is available under **Tools → ZS GO invoice import**. The
module setup page can enable Dolibarr's native automatic-import job and select
its interval, including a three-hour option, source-date lookback, and maximum number of new invoices per run.
Automatic runs use the same eligibility, idempotency, entity, transaction, and
exact-total checks as manual imports. They also recheck tracked unpaid API
invoices outside the lookback until ZS GO reports them paid.

The execution user must have KreaZSGo import permission plus native permissions
for invoices, validation, products/services, payments, bank writes, accounting
binding, and ledger movements. Dolibarr stock and fiscal-period safeguards are
never bypassed: insufficient stock remains a validation error, while an invoice
date outside an active fiscal period leaves only bookkeeping pending for a later
retry and does not duplicate completed invoice, payment, or bank steps.

## Documentation

- [ZS GO API invoice integration manual](docs/ZS_GO_API_INVOICE_MANUAL.md)

## License

GPL-3.0-or-later. See `LICENSE`.
