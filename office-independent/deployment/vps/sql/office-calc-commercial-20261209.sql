-- Registered additive Office-test migration; execute only via the central installer.
-- Canonical version owns defaults and calculated sale price. No copied cost rows,
-- no changes to accepted budgets, no production defaults and no runtime activation.
ALTER TABLE calculation_versions
  ADD COLUMN IF NOT EXISTS general_cost_pct DECIMAL(10,4) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS risk_pct DECIMAL(10,4) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS profit_pct DECIMAL(10,4) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS commercial_adjustment DECIMAL(18,4) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS sales_price DECIMAL(22,8) NULL;

CREATE TABLE IF NOT EXISTS office_calc_recipe_commercial_overrides (
  version_id BIGINT UNSIGNED NOT NULL,
  recipe_instance_id VARCHAR(32) NOT NULL,
  ak_pct DECIMAL(5,2) NULL,
  risk_pct DECIMAL(5,2) NULL,
  profit_pct DECIMAL(5,2) NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (version_id,recipe_instance_id),
  CONSTRAINT fk_office_calc_commercial_override_version
    FOREIGN KEY (version_id) REFERENCES calculation_versions(id)
    ON DELETE CASCADE,
  CONSTRAINT fk_office_calc_commercial_override_actor
    FOREIGN KEY (updated_by) REFERENCES office_operator_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
