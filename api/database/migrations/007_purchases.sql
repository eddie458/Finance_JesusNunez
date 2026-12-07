USE finance_tracker;

-- A store order or a receipt, and what was in it. A purchase never adds money on its own: the transactions that paid
-- for it already count that money, and migration 008 links them.
CREATE TABLE IF NOT EXISTS purchases (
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

CREATE TABLE IF NOT EXISTS purchase_items (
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
