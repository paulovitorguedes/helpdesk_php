CREATE TABLE ticket_financial_locks (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT UNSIGNED NOT NULL,
    receivable_id INT UNSIGNED NOT NULL,
    observed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    total_at_lock DECIMAL(12,2) NOT NULL,
    paid_at_lock DECIMAL(12,2) NOT NULL,
    discount_at_lock DECIMAL(12,2) NOT NULL,
    released_at DATETIME DEFAULT NULL,
    release_reason VARCHAR(40) DEFAULT NULL,
    released_by INT UNSIGNED DEFAULT NULL,
    active_receivable_id INT UNSIGNED GENERATED ALWAYS AS (CASE WHEN released_at IS NULL THEN receivable_id ELSE NULL END) STORED,
    UNIQUE KEY uq_active_ticket_account (ticket_id, active_receivable_id),
    KEY idx_lock_account (receivable_id, released_at),
    CONSTRAINT fk_ticket_lock FOREIGN KEY (ticket_id) REFERENCES tickets(id),
    CONSTRAINT fk_ticket_lock_account FOREIGN KEY (receivable_id) REFERENCES receivables(id),
    CONSTRAINT fk_ticket_lock_release_author FOREIGN KEY (released_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
