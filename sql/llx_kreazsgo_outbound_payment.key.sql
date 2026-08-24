ALTER TABLE llx_kreazsgo_outbound_payment ADD UNIQUE INDEX uk_kreazsgo_outbound_payment (entity, fk_paiement);
ALTER TABLE llx_kreazsgo_outbound_payment ADD INDEX idx_kreazsgo_outbound_status (entity, status, next_attempt);
ALTER TABLE llx_kreazsgo_outbound_payment ADD INDEX idx_kreazsgo_outbound_receipt (entity, zsgo_receipt_uid);
