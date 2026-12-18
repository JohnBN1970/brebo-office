<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

final class OfficeManualHoursSchema
{
    public static function statements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS office_inzet_manual_hours (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                project_id BIGINT UNSIGNED NOT NULL,
                person_id BIGINT UNSIGNED NOT NULL,
                work_date DATE NOT NULL,
                started_at_utc DATETIME NOT NULL,
                ended_at_utc DATETIME NOT NULL,
                pause_minutes SMALLINT UNSIGNED NOT NULL,
                net_seconds INT UNSIGNED NOT NULL,
                reason VARCHAR(1000) NOT NULL,
                status ENUM('pending','approved','rejected','cancelled')
                    NOT NULL DEFAULT 'pending',
                created_by VARCHAR(128) NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                reviewed_by VARCHAR(128) NULL,
                reviewed_at DATETIME NULL,
                review_reason VARCHAR(1000) NULL,
                revision INT UNSIGNED NOT NULL DEFAULT 1,
                INDEX idx_manual_person_date (person_id,work_date),
                INDEX idx_manual_project_date (project_id,work_date),
                CONSTRAINT fk_manual_hours_person
                    FOREIGN KEY (person_id)
                    REFERENCES office_inzet_people(id),
                CONSTRAINT chk_manual_hours_interval
                    CHECK (ended_at_utc > started_at_utc),
                CONSTRAINT chk_manual_hours_net
                    CHECK (net_seconds > 0 AND net_seconds <= 86400)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS office_inzet_manual_hours_history (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                registration_id BIGINT UNSIGNED NOT NULL,
                registration_revision INT UNSIGNED NOT NULL,
                action ENUM('edit','cancel') NOT NULL,
                operator_id VARCHAR(128) NOT NULL,
                change_reason VARCHAR(1000) NOT NULL,
                previous_state JSON NOT NULL,
                changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_manual_history_revision (registration_id,registration_revision),
                CONSTRAINT fk_manual_history_registration FOREIGN KEY (registration_id)
                    REFERENCES office_inzet_manual_hours(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        ];
    }
}
