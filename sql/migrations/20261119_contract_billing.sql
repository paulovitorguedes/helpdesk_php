CREATE TABLE contract_billing_states (
 client_id INT UNSIGNED NOT NULL PRIMARY KEY,
 first_competence CHAR(7) NULL,
 last_competence CHAR(7) NULL,
 last_monthly_fee DECIMAL(12,2) NOT NULL DEFAULT 0,
 observed_month CHAR(7) NOT NULL,
 observed_at_utc DATETIME NOT NULL,
 CONSTRAINT fk_contract_state_client FOREIGN KEY(client_id) REFERENCES clients(id),
 CONSTRAINT ck_contract_last_fee CHECK(last_monthly_fee>=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE contract_billing_accounts (
 receivable_id INT UNSIGNED NOT NULL PRIMARY KEY,
 has_contract TINYINT(1) NOT NULL,
 monthly_fee DECIMAL(12,2) NOT NULL,
 monthly_locked TINYINT(1) NOT NULL DEFAULT 0,
 extra_visit_fee DECIMAL(12,2) NOT NULL,
 observed_at_utc DATETIME NOT NULL,
 CONSTRAINT fk_contract_account FOREIGN KEY(receivable_id) REFERENCES receivables(id),
 CONSTRAINT ck_contract_account_fees CHECK(monthly_fee>=0 AND extra_visit_fee>=0),
 CONSTRAINT ck_contract_account_flags CHECK(has_contract IN(0,1) AND monthly_locked IN(0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE contract_billing_visit_prices (
 receivable_id INT UNSIGNED NOT NULL,
 ticket_id INT UNSIGNED NOT NULL,
 amount DECIMAL(12,2) NOT NULL,
 observed_at_utc DATETIME NOT NULL,
 PRIMARY KEY(receivable_id,ticket_id),
 CONSTRAINT fk_contract_visit_account FOREIGN KEY(receivable_id) REFERENCES receivables(id),
 CONSTRAINT fk_contract_visit_ticket FOREIGN KEY(ticket_id) REFERENCES tickets(id),
 CONSTRAINT ck_contract_visit_amount CHECK(amount>=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE contract_billing_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 client_id INT UNSIGNED NOT NULL,
 before_values LONGTEXT NOT NULL,
 after_values LONGTEXT NOT NULL,
 first_competence CHAR(7) NULL,
 last_competence CHAR(7) NULL,
 recorded_by INT UNSIGNED NULL,
 recorded_by_name VARCHAR(190) NOT NULL,
 recorded_at_utc DATETIME NOT NULL,
 KEY idx_contract_event_client(client_id,id),
 CONSTRAINT fk_contract_event_client FOREIGN KEY(client_id) REFERENCES clients(id),
 CONSTRAINT fk_contract_event_actor FOREIGN KEY(recorded_by) REFERENCES users(id) ON DELETE SET NULL,
 CONSTRAINT ck_contract_before CHECK(JSON_VALID(before_values)),
 CONSTRAINT ck_contract_after CHECK(JSON_VALID(after_values))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
