CREATE TABLE billing_cycle_tickets (
 ticket_id INT UNSIGNED NOT NULL PRIMARY KEY,
 client_id INT UNSIGNED NOT NULL,
 competence CHAR(7) NOT NULL,
 status_event_id INT UNSIGNED NULL,
 source ENUM('legado','evento','remanejamento') NOT NULL,
 recorded_at_utc DATETIME NOT NULL,
 KEY idx_billing_cycle_members(client_id,competence,ticket_id),
 CONSTRAINT fk_cycle_ticket FOREIGN KEY(ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
 CONSTRAINT fk_cycle_client FOREIGN KEY(client_id) REFERENCES clients(id),
 CONSTRAINT fk_cycle_event FOREIGN KEY(ticket_id,status_event_id) REFERENCES ticket_status_events(ticket_id,id),
 CONSTRAINT ck_cycle_competence CHECK(competence REGEXP '^[1-9][0-9]{3}-(0[1-9]|1[0-2])$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE billing_cycle_ticket_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 ticket_id INT UNSIGNED NOT NULL,
 previous_client_id INT UNSIGNED NULL,
 previous_competence CHAR(7) NULL,
 client_id INT UNSIGNED NOT NULL,
 competence CHAR(7) NOT NULL,
 status_event_id INT UNSIGNED NULL,
 reason ENUM('evento','remanejamento') NOT NULL,
 recorded_by INT UNSIGNED NULL,
 recorded_by_name VARCHAR(190) NOT NULL,
 recorded_at_utc DATETIME NOT NULL,
 KEY idx_cycle_ticket_history(ticket_id,id),
 CONSTRAINT fk_cycle_history_ticket FOREIGN KEY(ticket_id) REFERENCES tickets(id),
 CONSTRAINT fk_cycle_history_old_client FOREIGN KEY(previous_client_id) REFERENCES clients(id),
 CONSTRAINT fk_cycle_history_client FOREIGN KEY(client_id) REFERENCES clients(id),
 CONSTRAINT fk_cycle_history_event FOREIGN KEY(ticket_id,status_event_id) REFERENCES ticket_status_events(ticket_id,id),
 CONSTRAINT fk_cycle_history_actor FOREIGN KEY(recorded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE billing_cycle_accounts (
 receivable_id INT UNSIGNED NOT NULL PRIMARY KEY,
 initial_cycle_start DATE NOT NULL,
 initial_cycle_end DATE NOT NULL,
 initial_due_date DATE NOT NULL,
 due_origin ENUM('legado','padrao','manual','contrato') NOT NULL,
 recorded_at_utc DATETIME NOT NULL,
 CONSTRAINT fk_cycle_account FOREIGN KEY(receivable_id) REFERENCES receivables(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE billing_cycle_due_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 receivable_id INT UNSIGNED NOT NULL,
 previous_due_date DATE NOT NULL,
 new_due_date DATE NOT NULL,
 change_type ENUM('manual','padrao','contrato') NOT NULL,
 recorded_by INT UNSIGNED NULL,
 recorded_by_name VARCHAR(190) NOT NULL,
 recorded_at_utc DATETIME NOT NULL,
 KEY idx_cycle_due_history(receivable_id,id),
 CONSTRAINT fk_cycle_due_account FOREIGN KEY(receivable_id) REFERENCES receivables(id),
 CONSTRAINT fk_cycle_due_actor FOREIGN KEY(recorded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
