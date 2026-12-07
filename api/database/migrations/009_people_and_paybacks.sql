USE finance_tracker;

-- The people you buy things for. A share is one person's part of one purchase item: share_cents is what they owe for it
-- (0 for a gift), and paid_cents of that has come back to you, from paid_by_id (null when no one was named). When the
-- payback came into one of your accounts, payback_transaction_id is the income that brought it; otherwise it was paid in
-- cash or before your statements. A payback lowers what the charge for its item cost, the way a refund does, and the part
-- of an income that brought paybacks never counts as income.
CREATE TABLE IF NOT EXISTS people (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(60) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_people_user FOREIGN KEY (user_id) REFERENCES users(id),
  UNIQUE KEY uq_people_user_name (user_id, name)
) ENGINE=InnoDB;

-- Deleting the purchase removes its shares. Deleting the income that brought a payback keeps the payback, as one paid
-- outside your accounts.
CREATE TABLE IF NOT EXISTS item_shares (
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
