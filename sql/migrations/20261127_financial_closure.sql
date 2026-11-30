CREATE TABLE financial_closure_state (
 id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
 active TINYINT UNSIGNED NOT NULL DEFAULT 0,
 activation_competence VARCHAR(7) NOT NULL,
 last_closed_competence VARCHAR(7) NOT NULL,
 recorded_at_utc DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE financial_carry_bases (
 receivable_id INT UNSIGNED NOT NULL PRIMARY KEY,
 previous_amount DECIMAL(12,2) NOT NULL,
 recorded_at_utc DATETIME NOT NULL,
 CONSTRAINT fk_closure_base_account FOREIGN KEY(receivable_id) REFERENCES receivables(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE financial_closures (
 receivable_id INT UNSIGNED NOT NULL PRIMARY KEY,
 effective_on DATE NOT NULL,
 recorded_at_utc DATETIME NOT NULL,
 source ENUM('baseline','automatico') NOT NULL,
 snapshot_json LONGTEXT NOT NULL,
 snapshot_sha256 CHAR(64) NOT NULL,
 carried_amount DECIMAL(12,2) NOT NULL,
 destination_id INT UNSIGNED NULL,
 CONSTRAINT fk_closure_source_account FOREIGN KEY(receivable_id) REFERENCES receivables(id),
 CONSTRAINT fk_closure_destination_account FOREIGN KEY(destination_id) REFERENCES receivables(id),
 INDEX idx_closure_destination(destination_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE financial_carry_origins (
 receivable_id INT UNSIGNED NOT NULL,
 origin_competence VARCHAR(7) NOT NULL,
 recorded_at_utc DATETIME NOT NULL,
 PRIMARY KEY(receivable_id,origin_competence),
 CONSTRAINT fk_carry_origin_account FOREIGN KEY(receivable_id) REFERENCES receivables(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
