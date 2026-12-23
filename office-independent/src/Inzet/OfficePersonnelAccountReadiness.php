<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;

final class OfficePersonnelAccountReadiness
{
    public static function verify(PDO $db): bool
    {
        if (
            getenv('OFFICE_BASE_PATH') !== '/office-test'
            || $db->query('SELECT DATABASE()')->fetchColumn()
                !== 'brebo_office_test'
        ) {
            return false;
        }

        $required = [
            'office_personnel_account_audit' => [
                'person_id',
                'operator_id',
                'actor_operator_id',
                'event_type',
                'created_at'
            ],
            'office_personnel_account_invitations' => [
                'person_id',
                'operator_id',
                'email',
                'token_hash',
                'status',
                'expires_at',
                'sent_at',
                'accepted_at'
            ],
            'office_operator_accounts' => [
                'id',
                'username',
                'active',
                'password_hash',
                'can_edit_crm'
            ],
            'office_account_personnel_links' => [
                'operator_id',
                'person_id',
                'linked_by_operator_id'
            ],
            'office_inzet_personnel_details' => [
                'person_id',
                'email'
            ]
        ];

        $q = $db->prepare(
            'SELECT COLUMN_NAME
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE()
             AND TABLE_NAME=?'
        );

        foreach ($required as $table => $columns) {
            $q->execute([$table]);
            $actual = $q->fetchAll(PDO::FETCH_COLUMN);
            $q->closeCursor();

            if (array_diff($columns, $actual) !== []) {
                return false;
            }
        }

        return true;
    }

    public static function mailEnabled(PDO $db): bool
    {
        return self::verify($db)
            && getenv(
                'OFFICE_TEST_PERSONNEL_INVITATION_MAIL_ENABLED'
            ) === 'enabled';
    }
}
