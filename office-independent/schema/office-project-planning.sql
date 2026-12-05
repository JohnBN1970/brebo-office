-- PREPARATION ONLY. Review and apply exclusively to an isolated Office-test database.
-- The locked calculation work budget remains immutable; WBS nodes remain canonical.
CREATE TABLE IF NOT EXISTS office_project_plan_activities (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 project_id BIGINT UNSIGNED NOT NULL,
 wbs_node_id BIGINT UNSIGNED NOT NULL,
 code VARCHAR(64) NOT NULL,
 title VARCHAR(255) NOT NULL,
 starts_at DATETIME NULL,
 ends_at DATETIME NULL,
 planned_minutes INT UNSIGNED NOT NULL DEFAULT 0,
 status VARCHAR(24) NOT NULL DEFAULT 'draft',
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 created_by BIGINT UNSIGNED NOT NULL,
 updated_by BIGINT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_project_plan_activity (project_id,code),
 UNIQUE KEY uq_project_plan_activity_identity (project_id,id),
 KEY idx_project_plan_dates (project_id,starts_at,ends_at),
 CONSTRAINT fk_plan_activity_wbs FOREIGN KEY (project_id,wbs_node_id)
   REFERENCES office_project_wbs_nodes(project_id,id),
 CONSTRAINT chk_plan_activity_dates CHECK (starts_at IS NULL OR ends_at IS NULL OR ends_at > starts_at),
 CONSTRAINT chk_plan_activity_status CHECK (status IN ('draft','planned','ready','in_progress','done','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_project_plan_dependencies (
 project_id BIGINT UNSIGNED NOT NULL,
 predecessor_id BIGINT UNSIGNED NOT NULL,
 successor_id BIGINT UNSIGNED NOT NULL,
 dependency_type VARCHAR(8) NOT NULL DEFAULT 'FS',
 lag_minutes INT NOT NULL DEFAULT 0,
 PRIMARY KEY (project_id,predecessor_id,successor_id),
 KEY idx_plan_successor (project_id,successor_id),
 CONSTRAINT fk_plan_predecessor FOREIGN KEY (project_id,predecessor_id)
   REFERENCES office_project_plan_activities(project_id,id),
 CONSTRAINT fk_plan_successor FOREIGN KEY (project_id,successor_id)
   REFERENCES office_project_plan_activities(project_id,id),
 CONSTRAINT chk_plan_not_self CHECK (predecessor_id <> successor_id),
 CONSTRAINT chk_plan_dependency_type CHECK (dependency_type IN ('FS','SS','FF','SF'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- No automatic execution release, shift creation or OnSite posting.
-- Cycle detection and dependency date checks must run in the server-side writer
-- before inserting dependencies or publishing a planning revision.
