USE finance_tracker;

-- What a bank line's text means: the merchant to call it and its category, or the account of yours the money moved to
-- or from. When Fluent adds a line from a statement, the rule whose text the line contains decides: the longest text
-- wins, and a rule for that one account comes before a rule for every account.
CREATE TABLE IF NOT EXISTS merchant_rules (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  account_id BIGINT UNSIGNED NULL,
  pattern VARCHAR(120) NOT NULL,
  merchant VARCHAR(120) NULL,
  category_id BIGINT UNSIGNED NULL,
  transfer_account_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_rules_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_rules_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
  CONSTRAINT fk_rules_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL,
  CONSTRAINT fk_rules_transfer FOREIGN KEY (transfer_account_id) REFERENCES accounts(id) ON DELETE CASCADE,
  INDEX idx_rules_user (user_id)
) ENGINE=InnoDB;

-- The cards that spend from an account, by their last four digits, and when each was in use, so a receipt or an order
-- that names its card points at the account its charge is in.
CREATE TABLE IF NOT EXISTS account_cards (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  account_id BIGINT UNSIGNED NOT NULL,
  last4 CHAR(4) NOT NULL,
  label VARCHAR(60) NULL,
  active_from DATE NULL,
  active_until DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cards_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_cards_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
  UNIQUE KEY uq_cards_account_last4 (account_id, last4),
  INDEX idx_cards_user (user_id)
) ENGINE=InnoDB;
