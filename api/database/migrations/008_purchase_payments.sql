USE finance_tracker;

-- Which transactions paid for each purchase, and how much of each: one charge can pay several orders, and one order
-- can be charged more than once. Deleting either side removes the link, never the other side.
CREATE TABLE IF NOT EXISTS purchase_payments (
  purchase_id BIGINT UNSIGNED NOT NULL,
  transaction_id BIGINT UNSIGNED NOT NULL,
  amount_cents BIGINT NOT NULL,
  PRIMARY KEY (purchase_id, transaction_id),
  INDEX idx_purchase_payments_transaction (transaction_id),
  CONSTRAINT fk_purchase_payments_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON DELETE CASCADE,
  CONSTRAINT fk_purchase_payments_transaction FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CHECK (amount_cents > 0)
) ENGINE=InnoDB;
