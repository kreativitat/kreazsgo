-- KreaZSGo 1.1.0 idempotent upgrade: source import audit table.
CREATE TABLE IF NOT EXISTS llx_kreazsgo_import (
  rowid integer AUTO_INCREMENT PRIMARY KEY,
  entity integer NOT NULL,
  source_kind varchar(16) NOT NULL,
  source_vat varchar(16) NOT NULL,
  source_uid varchar(255) NOT NULL,
  invoice_no varchar(128) NOT NULL,
  source_hash varchar(255) DEFAULT NULL,
  source_status varchar(32) NOT NULL,
  source_invoice_type varchar(16) NOT NULL,
  fk_facture integer NOT NULL,
  fk_soc integer NOT NULL,
  file_sha256 char(64) DEFAULT NULL,
  fk_user_import integer NOT NULL,
  date_import datetime NOT NULL,
  tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uk_kreazsgo_import_uid (entity, source_vat, source_uid),
  UNIQUE KEY uk_kreazsgo_import_invoice (entity, source_vat, invoice_no),
  KEY idx_kreazsgo_import_facture (fk_facture),
  KEY idx_kreazsgo_import_soc (fk_soc),
  KEY idx_kreazsgo_import_date (entity, date_import)
) ENGINE=innodb;

ALTER TABLE llx_kreazsgo_import MODIFY source_uid varchar(255) NOT NULL;
