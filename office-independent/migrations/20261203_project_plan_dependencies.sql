-- Additive planning extension; activation requires schema review.
CREATE TABLE IF NOT EXISTS office_project_plan_schedule_inputs (
  plan_item_id BIGINT UNSIGNED NOT NULL,
  duration_workdays INT UNSIGNED NOT NULL,
  PRIMARY KEY (plan_item_id),
  CONSTRAINT fk_plan_schedule_item FOREIGN KEY (plan_item_id) REFERENCES office_project_plan_items(id) ON DELETE CASCADE,
  CONSTRAINT chk_plan_schedule_duration CHECK (duration_workdays BETWEEN 1 AND 3650)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS office_project_plan_dependencies (
  plan_item_id BIGINT UNSIGNED NOT NULL,
  predecessor_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (plan_item_id, predecessor_id),
  CONSTRAINT fk_plan_dep_item FOREIGN KEY (plan_item_id) REFERENCES office_project_plan_items(id) ON DELETE CASCADE,
  CONSTRAINT fk_plan_dep_pred FOREIGN KEY (predecessor_id) REFERENCES office_project_plan_items(id) ON DELETE CASCADE,
  CONSTRAINT chk_plan_dep_self CHECK (plan_item_id <> predecessor_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
