CREATE TABLE llx_kreazsgo_outbound_payment_line (
  rowid integer AUTO_INCREMENT PRIMARY KEY,
  entity integer NOT NULL,
  fk_outbound integer NOT NULL,
  fk_paiement integer NOT NULL,
  fk_facture integer NOT NULL,
  source_invoice_uid varchar(255) NOT NULL,
  source_invoice_no varchar(128) NOT NULL,
  amount double(24,8) NOT NULL,
  zsgo_receipt_uid varchar(64) DEFAULT NULL,
  zsgo_allocation_uid varchar(255) DEFAULT NULL,
  date_creation datetime NOT NULL,
  tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
