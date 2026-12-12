-- Office-test additive receipt disposition register. No financial or stock postings.
CREATE TABLE IF NOT EXISTS office_work_budget_material_movements (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 receipt_id BIGINT UNSIGNED NOT NULL,
 request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 kind ENUM('consume','return','reverse') NOT NULL,
 quantity_milli BIGINT UNSIGNED NOT NULL,
 reverses_id BIGINT UNSIGNED NULL,
 note VARCHAR(500) NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_wb_movement_request (request_key),
 UNIQUE KEY uq_wb_movement_reverse (reverses_id),
 KEY ix_wb_movement_receipt (receipt_id,id),
 CONSTRAINT fk_wb_movement_receipt FOREIGN KEY (receipt_id) REFERENCES office_work_budget_receipts(id),
 CONSTRAINT fk_wb_movement_reverse FOREIGN KEY (reverses_id) REFERENCES office_work_budget_material_movements(id),
 CONSTRAINT ck_wb_movement_quantity CHECK (quantity_milli > 0),
 CONSTRAINT ck_wb_movement_kind CHECK ((kind='reverse' AND reverses_id IS NOT NULL) OR (kind IN ('consume','return') AND reverses_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
