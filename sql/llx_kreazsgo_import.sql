CREATE TABLE llx_kreazsgo_import (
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
  tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
