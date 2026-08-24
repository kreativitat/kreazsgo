ALTER TABLE llx_kreazsgo_import ADD UNIQUE INDEX uk_kreazsgo_import_uid (entity, source_vat, source_uid);
ALTER TABLE llx_kreazsgo_import ADD UNIQUE INDEX uk_kreazsgo_import_invoice (entity, source_vat, invoice_no);
ALTER TABLE llx_kreazsgo_import ADD INDEX idx_kreazsgo_import_facture (fk_facture);
ALTER TABLE llx_kreazsgo_import ADD INDEX idx_kreazsgo_import_soc (fk_soc);
ALTER TABLE llx_kreazsgo_import ADD INDEX idx_kreazsgo_import_date (entity, date_import);
