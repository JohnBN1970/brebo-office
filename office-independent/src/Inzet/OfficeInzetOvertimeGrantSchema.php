<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

/** Proposed migration; never executed during a read. Team authorizations
 * are expanded into individual grants when approved, not at clock time. */
final class OfficeInzetOvertimeGrantSchema
{
    /** @return list<string> */
    public static function statements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS office_inzet_overtime_grants (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                project_id BIGINT UNSIGNED NOT NULL,
                person_id BIGINT UNSIGNED NOT NULL,
                work_date DATE NOT NULL,
                allowed_until DATETIME NOT NULL,
                timezone VARCHAR(64) NOT NULL DEFAULT 'Europe/Brussels',
                source_kind VARCHAR(16) NOT NULL,
                batch_key CHAR(36) NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'active',
                granted_by VARCHAR(128) NOT NULL,
                granted_at DATETIME NOT NULL,
                revoked_by VARCHAR(128) NULL,
                revoked_at DATETIME NULL,
                reason VARCHAR(500) NOT NULL,
                revision INT UNSIGNED NOT NULL DEFAULT 1,
                INDEX idx_overtime_lookup (project_id, person_id, work_date, status),
                INDEX idx_overtime_batch (batch_key),
                CONSTRAINT fk_overtime_person FOREIGN KEY (person_id) REFERENCES office_inzet_people(id),
                CONSTRAINT chk_overtime_source CHECK (source_kind IN ('individual','team')),
                CONSTRAINT chk_overtime_status CHECK (status IN ('active','revoked'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS office_inzet_overtime_grant_audit (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                grant_id BIGINT UNSIGNED NOT NULL,
                revision INT UNSIGNED NOT NULL,
                action VARCHAR(16) NOT NULL,
                actor VARCHAR(128) NOT NULL,
                recorded_at DATETIME NOT NULL,
                snapshot_json JSON NOT NULL,
                INDEX idx_overtime_audit (grant_id, revision),
                CONSTRAINT fk_overtime_audit_grant FOREIGN KEY (grant_id) REFERENCES office_inzet_overtime_grants(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        ];
    }
}
