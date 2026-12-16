<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

final class OfficeManualHoursDecisionSchema
{
    public static function statements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS office_inzet_manual_hours_decisions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                registration_id BIGINT UNSIGNED NOT NULL,
                registration_revision INT UNSIGNED NOT NULL,
                decision ENUM('approved','rejected') NOT NULL,
                reviewer_id VARCHAR(128) NOT NULL,
                decision_reason VARCHAR(1000) NOT NULL,
                regular_seconds INT UNSIGNED NOT NULL DEFAULT 0,
                overtime_seconds INT UNSIGNED NOT NULL DEFAULT 0,
                evidence_json JSON NOT NULL,
                evidence_sha256 CHAR(64) NOT NULL,
                decided_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_manual_hours_decision (
                    registration_id,
                    registration_revision
                ),
                CONSTRAINT fk_manual_hours_decision_registration
                    FOREIGN KEY (registration_id)
                    REFERENCES office_inzet_manual_hours(id),
                CHECK (
                    regular_seconds + overtime_seconds <= 86400
                ),
                CHECK (
                    decision = 'approved'
                    OR (
                        regular_seconds = 0
                        AND overtime_seconds = 0
                    )
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        ];
    }
}
