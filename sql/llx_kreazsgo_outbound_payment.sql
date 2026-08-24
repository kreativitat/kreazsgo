CREATE TABLE llx_kreazsgo_outbound_payment (
  rowid integer AUTO_INCREMENT PRIMARY KEY,
  entity integer NOT NULL,
  source_vat varchar(16) NOT NULL,
  fk_paiement integer NOT NULL,
  fk_user_creat integer NOT NULL,
  status varchar(16) NOT NULL,
  attempts integer DEFAULT 0 NOT NULL,
  next_attempt datetime DEFAULT NULL,
  last_attempt datetime DEFAULT NULL,
  last_error text DEFAULT NULL,
  payload_hash char(64) DEFAULT NULL,
  zsgo_receipt_uid varchar(64) DEFAULT NULL,
  zsgo_receipt_no varchar(128) DEFAULT NULL,
  date_creation datetime NOT NULL,
  date_success datetime DEFAULT NULL,
  tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
