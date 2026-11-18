CREATE TABLE material_cost_lots (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 material_id INT UNSIGNED NOT NULL,
 purchase_id INT UNSIGNED NOT NULL,
 kind ENUM('compra','devolucao') NOT NULL,
 available_quantity BIGINT UNSIGNED NOT NULL,
 unit_cost DECIMAL(12,4) NOT NULL,
 legacy_unknown_quantity BIGINT UNSIGNED NOT NULL DEFAULT 0,
 return_movement_id INT UNSIGNED DEFAULT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 base_purchase_id INT UNSIGNED GENERATED ALWAYS AS (CASE WHEN kind='compra' THEN purchase_id ELSE NULL END) STORED,
 UNIQUE KEY uq_cost_base_purchase(base_purchase_id),
 KEY idx_cost_lots_material(material_id,kind,return_movement_id),
 CONSTRAINT fk_cost_lot_material FOREIGN KEY(material_id) REFERENCES materials(id),
 CONSTRAINT fk_cost_lot_purchase FOREIGN KEY(purchase_id) REFERENCES material_purchases(id) ON DELETE CASCADE,
 CONSTRAINT fk_cost_lot_return FOREIGN KEY(return_movement_id) REFERENCES stock_movements(id),
 CHECK(unit_cost>=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE material_cost_legacy_positions (
 ticket_id INT UNSIGNED NOT NULL,
 material_id INT UNSIGNED NOT NULL,
 original_quantity BIGINT UNSIGNED NOT NULL,
 returned_quantity BIGINT UNSIGNED NOT NULL DEFAULT 0,
 observed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(ticket_id,material_id),
 CONSTRAINT fk_cost_legacy_ticket FOREIGN KEY(ticket_id) REFERENCES tickets(id),
 CONSTRAINT fk_cost_legacy_material FOREIGN KEY(material_id) REFERENCES materials(id),
 CHECK(returned_quantity<=original_quantity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE material_cost_legacy_confirmations (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 ticket_id INT UNSIGNED NOT NULL,
 material_id INT UNSIGNED NOT NULL,
 purchase_id INT UNSIGNED NOT NULL,
 quantity BIGINT UNSIGNED NOT NULL,
 used_quantity BIGINT UNSIGNED NOT NULL DEFAULT 0,
 confirmed_by INT UNSIGNED NOT NULL,
 confirmed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 revoked_at DATETIME DEFAULT NULL,
 revoked_by INT UNSIGNED DEFAULT NULL,
 KEY idx_cost_confirmation_position(ticket_id,material_id),
 CONSTRAINT fk_cost_confirmation_position FOREIGN KEY(ticket_id,material_id) REFERENCES material_cost_legacy_positions(ticket_id,material_id),
 CONSTRAINT fk_cost_confirmation_purchase FOREIGN KEY(purchase_id) REFERENCES material_purchases(id),
 CONSTRAINT fk_cost_confirmation_author FOREIGN KEY(confirmed_by) REFERENCES users(id),
 CONSTRAINT fk_cost_confirmation_revoker FOREIGN KEY(revoked_by) REFERENCES users(id),
 CHECK(quantity>0 AND used_quantity<=quantity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE material_cost_allocations (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 ticket_id INT UNSIGNED NOT NULL,
 material_id INT UNSIGNED NOT NULL,
 movement_id INT UNSIGNED NOT NULL,
 lot_id INT UNSIGNED NOT NULL,
 quantity BIGINT UNSIGNED NOT NULL,
 returned_quantity BIGINT UNSIGNED NOT NULL DEFAULT 0,
 unit_cost DECIMAL(12,4) NOT NULL,
 KEY idx_cost_allocation_position(ticket_id,material_id,id),
 CONSTRAINT fk_cost_allocation_ticket FOREIGN KEY(ticket_id) REFERENCES tickets(id),
 CONSTRAINT fk_cost_allocation_material FOREIGN KEY(material_id) REFERENCES materials(id),
 CONSTRAINT fk_cost_allocation_movement FOREIGN KEY(movement_id) REFERENCES stock_movements(id),
 CONSTRAINT fk_cost_allocation_lot FOREIGN KEY(lot_id) REFERENCES material_cost_lots(id),
 CHECK(quantity>0 AND returned_quantity<=quantity AND unit_cost>=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE material_cost_returns (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 movement_id INT UNSIGNED NOT NULL,
 lot_id INT UNSIGNED NOT NULL,
 allocation_id INT UNSIGNED DEFAULT NULL,
 legacy_confirmation_id INT UNSIGNED DEFAULT NULL,
 quantity BIGINT UNSIGNED NOT NULL,
 CONSTRAINT fk_cost_return_movement FOREIGN KEY(movement_id) REFERENCES stock_movements(id),
 CONSTRAINT fk_cost_return_lot FOREIGN KEY(lot_id) REFERENCES material_cost_lots(id),
 CONSTRAINT fk_cost_return_allocation FOREIGN KEY(allocation_id) REFERENCES material_cost_allocations(id),
 CONSTRAINT fk_cost_return_confirmation FOREIGN KEY(legacy_confirmation_id) REFERENCES material_cost_legacy_confirmations(id),
 CHECK(quantity>0 AND ((allocation_id IS NOT NULL AND legacy_confirmation_id IS NULL) OR (allocation_id IS NULL AND legacy_confirmation_id IS NOT NULL)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
