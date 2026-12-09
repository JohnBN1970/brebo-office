-- Preparation-only migration: planning change history.
-- Apply only after review to the isolated chainrun database.
CREATE TABLE IF NOT EXISTS office_project_plan_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  project_id BIGINT UNSIGNED NOT NULL,
  activity_id BIGINT UNSIGNED NOT NULL,
  revision_before INT UNSIGNED NOT NULL,
  revision_after INT UNSIGNED NOT NULL,
  actor_user_id BIGINT UNSIGNED NOT NULL,
  event_type VARCHAR(40) NOT NULL,
  before_json JSON NOT NULL,
  after_json JSON NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_plan_event_revision (project_id,activity_id,revision_after),
  KEY idx_plan_event_history (project_id,activity_id,id),
  CONSTRAINT fk_plan_event_activity
    FOREIGN KEY (project_id,activity_id)
    REFERENCES office_project_plan_activities(project_id,id),
  CONSTRAINT chk_plan_event_revision
    CHECK (revision_after = revision_before + 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
