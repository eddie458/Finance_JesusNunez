USE finance_tracker;

-- Files kept with a purchase, one of its items, a transaction or a bank statement: receipts, statement PDFs, product
-- photos and invoices. Each row belongs to exactly one of the four; the API checks that. The file itself is saved once
-- per person under its SHA-256, in the folder FILES_DIR names in api/.env, outside the public website, so the same photo
-- on three items, or a statement PDF that covers two accounts, is stored once. Deleting what a file belongs to deletes
-- its row, and the API deletes the stored file once no row uses it.
CREATE TABLE IF NOT EXISTS attachments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  purchase_id BIGINT UNSIGNED NULL,
  item_id BIGINT UNSIGNED NULL,
  transaction_id BIGINT UNSIGNED NULL,
  statement_id BIGINT UNSIGNED NULL,
  kind ENUM('receipt','statement','photo','invoice','other') NOT NULL DEFAULT 'other',
  file_name VARCHAR(255) NOT NULL,
  mime_type VARCHAR(100) NOT NULL,
  size_bytes INT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,
  note VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_attachments_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_attachments_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON DELETE CASCADE,
  CONSTRAINT fk_attachments_item FOREIGN KEY (item_id) REFERENCES purchase_items(id) ON DELETE CASCADE,
  CONSTRAINT fk_attachments_transaction FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CONSTRAINT fk_attachments_statement FOREIGN KEY (statement_id) REFERENCES statements(id) ON DELETE CASCADE,
  INDEX idx_attachments_user_hash (user_id, sha256)
) ENGINE=InnoDB;
