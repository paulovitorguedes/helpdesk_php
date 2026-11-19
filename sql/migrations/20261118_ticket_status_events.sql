CREATE TABLE ticket_status_events (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 ticket_id INT UNSIGNED NOT NULL,
 status ENUM('aberto','pendente','solucionado','fechado','cancelado') NOT NULL,
 effective_date DATE NOT NULL,
 base_competence CHAR(7) NOT NULL,
 first_billable_event_id INT UNSIGNED DEFAULT NULL,
 recorded_at_utc DATETIME NOT NULL,
 recorded_by INT UNSIGNED DEFAULT NULL,
 recorded_by_name VARCHAR(190) NOT NULL,
 event_type ENUM('criacao','alteracao_status','correcao_data','confirmacao_legada') NOT NULL,
 UNIQUE KEY uq_status_event_ticket(ticket_id,id),
 CONSTRAINT fk_status_event_ticket FOREIGN KEY(ticket_id) REFERENCES tickets(id),
 CONSTRAINT fk_status_event_actor FOREIGN KEY(recorded_by) REFERENCES users(id) ON DELETE SET NULL,
 CONSTRAINT fk_status_first_billable FOREIGN KEY(ticket_id,first_billable_event_id) REFERENCES ticket_status_events(ticket_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE ticket_status_current (
 ticket_id INT UNSIGNED PRIMARY KEY,
 event_id INT UNSIGNED NOT NULL,
 CONSTRAINT fk_status_current_event FOREIGN KEY(ticket_id,event_id) REFERENCES ticket_status_events(ticket_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE ticket_status_legacy_reference (
 ticket_id INT UNSIGNED PRIMARY KEY,
 financial_reference_date DATE NOT NULL,
 legacy_order_at DATETIME NOT NULL,
 captured_at_utc DATETIME NOT NULL,
 CONSTRAINT fk_status_legacy_reference_ticket FOREIGN KEY(ticket_id) REFERENCES tickets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- This is the pre-migration financial reference, NOT a claimed status/closing date.
INSERT INTO ticket_status_legacy_reference(ticket_id,financial_reference_date,legacy_order_at,captured_at_utc)
SELECT id,DATE(occurred_at),occurred_at,UTC_TIMESTAMP() FROM tickets;
