<?php
declare(strict_types=1);

namespace Brebo\Office\Intake;

/**
 * Additive schema proposal for a separately registered/test-gated migration.
 * Not included in the existing generic installer; never run DDL from HTTP.
 */
final class OfficeKozijnKlaarIntakeSchema
{
    public static function statements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS office_intake_kozijnklaar_details (
                request_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                payload_json MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                captured_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_intake_kozijnklaar_request FOREIGN KEY (request_id)
                    REFERENCES office_intake_requests(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        ];
    }
}
