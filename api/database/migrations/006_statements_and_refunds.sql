USE finance_tracker;

-- What the bank says about each transaction, refunds tied to the purchase they undo, and one-off purchases
-- kept apart from day-to-day spending. Every new column is optional, so existing rows keep their meaning.
ALTER TABLE transactions
  ADD COLUMN original_currency CHAR(3) NULL AFTER amount_cents,
  ADD COLUMN original_amount_cents BIGINT NULL AFTER original_currency,
  ADD COLUMN posted_on DATE NULL AFTER occurred_on,
  ADD COLUMN refund_of_id BIGINT UNSIGNED NULL AFTER category_id,
  ADD COLUMN source ENUM('manual','import','statement','store','receipt') NOT NULL DEFAULT 'manual' AFTER note,
  ADD COLUMN external_ref VARCHAR(120) NULL AFTER source,
  ADD COLUMN spending_scope ENUM('day_to_day','one_off') NOT NULL DEFAULT 'day_to_day' AFTER exclude_from_insights,
  ADD CONSTRAINT fk_transactions_refund_of FOREIGN KEY (refund_of_id) REFERENCES transactions(id) ON DELETE SET NULL,
  ADD INDEX idx_txn_user_refund (user_id, refund_of_id),
  ADD INDEX idx_txn_user_ref (user_id, external_ref);

-- One row per bank statement: what the bank says an account held when the statement closed.
CREATE TABLE IF NOT EXISTS statements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  account_id BIGINT UNSIGNED NOT NULL,
  period_start DATE NULL,
  period_end DATE NOT NULL,
  opening_balance_cents BIGINT NULL,
  closing_balance_cents BIGINT NOT NULL,
  note VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_statements_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_statements_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
  UNIQUE KEY uq_statements_account_end (account_id, period_end),
  INDEX idx_statements_user (user_id)
) ENGINE=InnoDB;
