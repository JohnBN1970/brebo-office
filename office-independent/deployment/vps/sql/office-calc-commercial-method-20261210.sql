-- Reviewed additive Office-test migration for exclusive margin or tail-cost mode.
-- Legacy versions remain tail_costs; no recalculation/price mutation or feature enable.
ALTER TABLE calculation_versions
  ADD COLUMN IF NOT EXISTS commercial_method ENUM('tail_costs','single_margin') NOT NULL DEFAULT 'tail_costs',
  ADD COLUMN IF NOT EXISTS single_margin_pct DECIMAL(10,4) NOT NULL DEFAULT 0;

ALTER TABLE office_calc_recipe_commercial_overrides
  ADD COLUMN IF NOT EXISTS margin_pct DECIMAL(5,2) NULL;

CREATE TABLE IF NOT EXISTS office_calc_line_commercial_overrides (
  version_id BIGINT UNSIGNED NOT NULL,
  calculation_line_id BIGINT UNSIGNED NOT NULL,
  ak_pct DECIMAL(5,2) NULL,
  risk_pct DECIMAL(5,2) NULL,
  profit_pct DECIMAL(5,2) NULL,
  margin_pct DECIMAL(5,2) NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY(version_id, calculation_line_id),
  CONSTRAINT fk_calc_line_commercial_version
    FOREIGN KEY(version_id) REFERENCES calculation_versions(id) ON DELETE CASCADE,
  CONSTRAINT fk_calc_line_commercial_line
    FOREIGN KEY(calculation_line_id) REFERENCES calculation_lines(id) ON DELETE CASCADE,
  CONSTRAINT fk_calc_line_commercial_actor
    FOREIGN KEY(updated_by) REFERENCES office_operator_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
