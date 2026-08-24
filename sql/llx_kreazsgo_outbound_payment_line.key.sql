ALTER TABLE llx_kreazsgo_outbound_payment_line ADD UNIQUE INDEX uk_kreazsgo_outbound_line (entity, fk_paiement, fk_facture);
ALTER TABLE llx_kreazsgo_outbound_payment_line ADD UNIQUE INDEX uk_kreazsgo_outbound_allocation (entity, zsgo_receipt_uid, zsgo_allocation_uid);
ALTER TABLE llx_kreazsgo_outbound_payment_line ADD INDEX idx_kreazsgo_outbound_line_parent (entity, fk_outbound);
ALTER TABLE llx_kreazsgo_outbound_payment_line ADD INDEX idx_kreazsgo_outbound_line_invoice (entity, fk_facture);
ALTER TABLE llx_kreazsgo_outbound_payment_line ADD INDEX idx_kreazsgo_outbound_line_source (entity, source_invoice_uid);
