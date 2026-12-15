-- Apply to Office-test only after database review; no automatic production migration.
CREATE TABLE IF NOT EXISTS office_inzet_overtime_grants (
 project_id BIGINT UNSIGNED NOT NULL,
 work_date DATE NOT NULL,
 person_id BIGINT UNSIGNED NOT NULL,
 end_time TIME NOT NULL,
 scope VARCHAR(16) NOT NULL,
 reason VARCHAR(500) NOT NULL,
 actor VARCHAR(200) NOT NULL,
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 revoked_at DATETIME NULL,
 PRIMARY KEY(project_id,work_date,person_id,scope),
 INDEX idx_overtime_day(work_date,project_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_inzet_overtime_audit (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 project_id BIGINT UNSIGNED NOT NULL,
 work_date DATE NOT NULL,
 person_id BIGINT UNSIGNED NOT NULL,
 action VARCHAR(16) NOT NULL,
 end_time TIME NOT NULL,
 scope VARCHAR(16) NOT NULL,
 actor VARCHAR(200) NOT NULL,
 reason VARCHAR(500) NOT NULL,
 revision INT UNSIGNED NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_overtime_audit_revision(project_id,work_date,person_id,scope,revision),
 INDEX idx_overtime_audit(project_id,work_date,person_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
