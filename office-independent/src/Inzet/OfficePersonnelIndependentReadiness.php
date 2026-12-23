<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;

final class OfficePersonnelIndependentReadiness
{
    public static function verify(PDO $db): array
    {
        $required = [
            'office_personnel_number_sequence' => [
                'sequence_key','last_number','updated_at'
            ],
            'office_inzet_people' => [
                'id','display_name','personnel_number','active'
            ],
            'office_inzet_personnel_details' => [
                'person_id','first_name','last_name','email',
                'phone_country','phone_e164','street',
                'house_number','postal_code','city','country',
                'job_title','department','employment_type',
                'employment_start','weekly_hours'
            ],
            'office_operator_accounts' => [
                'id','display_name','username','active',
                'password_hash','can_edit_crm'
            ],
            'office_account_personnel_links' => [
                'operator_id','person_id','linked_by_operator_id'
            ],
            'office_personnel_account_invitations' => [
                'id','person_id','operator_id','email',
                'token_hash','status','created_by_operator_id',
                'created_at','expires_at','sent_at','accepted_at'
            ]
        ];

        $missing = [];

        $query = $db->prepare(
            'SELECT COLUMN_NAME
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?'
        );

        foreach ($required as $table => $columns) {
            $query->execute([$table]);
            $available = $query->fetchAll(PDO::FETCH_COLUMN);

            foreach ($columns as $column) {
                if (!in_array($column, $available, true)) {
                    $missing[] = $table.'.'.$column;
                }
            }
        }

        return [
            'ready' => $missing === [],
            'missing' => $missing
        ];
    }
}
