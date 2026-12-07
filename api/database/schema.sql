CREATE DATABASE IF NOT EXISTS finance_tracker CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE finance_tracker;

CREATE TABLE users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(255) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  base_currency CHAR(3) NOT NULL DEFAULT 'MXN',
  role ENUM('user','admin') NOT NULL DEFAULT 'user',
  skip_balances_by_default BOOLEAN NOT NULL DEFAULT FALSE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE accounts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  type ENUM('cash','savings','debit','credit','investment') NOT NULL,
  opening_balance_cents BIGINT NOT NULL DEFAULT 0,
  is_archived BOOLEAN NOT NULL DEFAULT FALSE,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_accounts_user FOREIGN KEY (user_id) REFERENCES users(id),
  INDEX idx_accounts_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE credit_card_details (
  account_id BIGINT UNSIGNED PRIMARY KEY,
  credit_limit_cents BIGINT NOT NULL,
  statement_day TINYINT UNSIGNED NOT NULL,
  due_day TINYINT UNSIGNED NOT NULL,
  CONSTRAINT fk_card_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
  CHECK (statement_day BETWEEN 1 AND 31), CHECK (due_day BETWEEN 1 AND 31)
) ENGINE=InnoDB;

CREATE TABLE categories (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(60) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_categories_user FOREIGN KEY (user_id) REFERENCES users(id),
  UNIQUE KEY uq_categories_user_name (user_id, name)
) ENGINE=InnoDB;

CREATE TABLE transactions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  type ENUM('expense','income','transfer') NOT NULL,
  amount_cents BIGINT NOT NULL,
  original_currency CHAR(3) NULL,
  original_amount_cents BIGINT NULL,
  occurred_on DATE NOT NULL,
  posted_on DATE NULL,
  is_historical BOOLEAN NOT NULL DEFAULT FALSE,
  exclude_from_insights BOOLEAN NOT NULL DEFAULT FALSE,
  spending_scope ENUM('day_to_day','one_off') NOT NULL DEFAULT 'day_to_day',
  from_account_id BIGINT UNSIGNED NULL,
  to_account_id BIGINT UNSIGNED NULL,
  category_id BIGINT UNSIGNED NULL,
  refund_of_id BIGINT UNSIGNED NULL,
  merchant VARCHAR(120) NULL,
  note TEXT NULL,
  source ENUM('manual','import','statement','store','receipt') NOT NULL DEFAULT 'manual',
  external_ref VARCHAR(120) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_transactions_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_transactions_from FOREIGN KEY (from_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_transactions_to FOREIGN KEY (to_account_id) REFERENCES accounts(id),
  CONSTRAINT fk_transactions_category FOREIGN KEY (category_id) REFERENCES categories(id),
  CONSTRAINT fk_transactions_refund_of FOREIGN KEY (refund_of_id) REFERENCES transactions(id) ON DELETE SET NULL,
  CHECK (amount_cents > 0),
  INDEX idx_txn_user_date (user_id, occurred_on),
  INDEX idx_txn_user_cat (user_id, category_id),
  INDEX idx_txn_user_from (user_id, from_account_id),
  INDEX idx_txn_user_to (user_id, to_account_id),
  INDEX idx_txn_user_refund (user_id, refund_of_id),
  INDEX idx_txn_user_ref (user_id, external_ref)
) ENGINE=InnoDB;

-- One row per bank statement: what the bank says an account held when the statement closed.
CREATE TABLE statements (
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

-- A store order or a receipt, and what was in it. A purchase never adds money on its own: the transactions that paid
-- for it already count that money, and purchase_payments links them.
CREATE TABLE purchases (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  store VARCHAR(80) NOT NULL,
  channel ENUM('online','in_store') NOT NULL DEFAULT 'online',
  order_ref VARCHAR(80) NULL,
  seller VARCHAR(120) NULL,
  ordered_on DATE NOT NULL,
  status ENUM('completed','pending','cancelled','returned','refunded') NOT NULL DEFAULT 'completed',
  total_cents BIGINT NOT NULL,
  shipping_cents BIGINT NULL,
  tax_cents BIGINT NULL,
  discount_cents BIGINT NULL,
  refunded_cents BIGINT NULL,
  original_currency CHAR(3) NULL,
  original_total_cents BIGINT NULL,
  card_last4 CHAR(4) NULL,
  note VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_purchases_user FOREIGN KEY (user_id) REFERENCES users(id),
  CHECK (total_cents >= 0),
  UNIQUE KEY uq_purchases_order (user_id, store, order_ref),
  INDEX idx_purchases_user_date (user_id, ordered_on)
) ENGINE=InnoDB;

CREATE TABLE purchase_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  purchase_id BIGINT UNSIGNED NOT NULL,
  position SMALLINT UNSIGNED NOT NULL,
  name VARCHAR(255) NOT NULL,
  variant VARCHAR(120) NULL,
  quantity DECIMAL(10,3) NOT NULL DEFAULT 1,
  unit_price_cents BIGINT NULL,
  total_cents BIGINT NOT NULL,
  list_price_cents BIGINT NULL,
  status ENUM('delivered','pending','cancelled','returned','refunded') NOT NULL DEFAULT 'delivered',
  product_ref VARCHAR(60) NULL,
  url VARCHAR(1000) NULL,
  CONSTRAINT fk_purchase_items_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON DELETE CASCADE,
  UNIQUE KEY uq_purchase_items_position (purchase_id, position)
) ENGINE=InnoDB;

-- Which transactions paid for each purchase, and how much of each: one charge can pay several orders, and one order
-- can be charged more than once. Deleting either side removes the link, never the other side.
CREATE TABLE purchase_payments (
  purchase_id BIGINT UNSIGNED NOT NULL,
  transaction_id BIGINT UNSIGNED NOT NULL,
  amount_cents BIGINT NOT NULL,
  PRIMARY KEY (purchase_id, transaction_id),
  INDEX idx_purchase_payments_transaction (transaction_id),
  CONSTRAINT fk_purchase_payments_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON DELETE CASCADE,
  CONSTRAINT fk_purchase_payments_transaction FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE CASCADE,
  CHECK (amount_cents > 0)
) ENGINE=InnoDB;

-- The people you buy things for. A share is one person's part of one purchase item: share_cents is what they owe for it
-- (0 for a gift), and paid_cents of that has come back to you, from paid_by_id (null when no one was named). When the
-- payback came into one of your accounts, payback_transaction_id is the income that brought it. A payback lowers what the
-- charge for its item cost, and the part of an income that brought paybacks never counts as income.
CREATE TABLE people (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(60) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_people_user FOREIGN KEY (user_id) REFERENCES users(id),
  UNIQUE KEY uq_people_user_name (user_id, name)
) ENGINE=InnoDB;

CREATE TABLE item_shares (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  item_id BIGINT UNSIGNED NOT NULL,
  person_id BIGINT UNSIGNED NOT NULL,
  share_cents BIGINT NOT NULL,
  paid_cents BIGINT NOT NULL DEFAULT 0,
  paid_by_id BIGINT UNSIGNED NULL,
  payback_transaction_id BIGINT UNSIGNED NULL,
  note VARCHAR(255) NULL,
  CONSTRAINT fk_item_shares_item FOREIGN KEY (item_id) REFERENCES purchase_items(id) ON DELETE CASCADE,
  CONSTRAINT fk_item_shares_person FOREIGN KEY (person_id) REFERENCES people(id),
  CONSTRAINT fk_item_shares_paid_by FOREIGN KEY (paid_by_id) REFERENCES people(id) ON DELETE SET NULL,
  CONSTRAINT fk_item_shares_payback FOREIGN KEY (payback_transaction_id) REFERENCES transactions(id) ON DELETE SET NULL,
  UNIQUE KEY uq_item_shares_person (item_id, person_id),
  INDEX idx_item_shares_payback (payback_transaction_id),
  CHECK (share_cents >= 0),
  CHECK (paid_cents >= 0 AND paid_cents <= share_cents)
) ENGINE=InnoDB;

-- Files kept with a purchase, one of its items, a transaction or a bank statement. Each row belongs to exactly one of the
-- four. The file itself is saved once per person under its SHA-256, in the folder FILES_DIR names, outside the website.
CREATE TABLE attachments (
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

-- What a bank line's text means: the merchant to call it and its category, or the account of yours the money moved to
-- or from. The longest text a line contains wins, and a rule for that one account comes before a rule for every account.
CREATE TABLE merchant_rules (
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

-- The cards that spend from an account, by their last four digits, and when each was in use.
CREATE TABLE account_cards (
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

-- Sign-ins. The API also creates this table the first time it needs it.
CREATE TABLE sessions (
  id VARCHAR(256) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  data BLOB NOT NULL,
  last_active INT UNSIGNED NOT NULL,
  INDEX idx_sessions_last_active (last_active)
) ENGINE=InnoDB;
