<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use InvalidArgumentException;

final class OfficePersonnelRoles
{
    public function __construct(private PDO $db)
    {
    }

    public function available(): array
    {
        return $this->db->query(
            'SELECT id,code,label
             FROM office_personnel_roles
             WHERE active=1
             ORDER BY sort_order,label'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function assigned(int $personId): array
    {
        if ($personId < 1) {
            throw new InvalidArgumentException('Invalid person');
        }

        $q = $this->db->prepare(
            'SELECT r.id,r.code,r.label,r.active
             FROM office_personnel_role_links l
             JOIN office_personnel_roles r ON r.id=l.role_id
             WHERE l.person_id=?
             ORDER BY r.sort_order,r.label'
        );

        $q->execute([$personId]);

        return $q->fetchAll(PDO::FETCH_ASSOC);
    }


    public function catalog(): array
    {
        return $this->db->query(
            'SELECT id,code,label,sort_order,active
             FROM office_personnel_roles
             ORDER BY sort_order,label'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function validateDefinition(
        string $code,
        string $label,
        int $sortOrder
    ): array {
        $code = strtolower(trim($code));
        $label = trim($label);

        if (!preg_match('/^[a-z][a-z0-9_]{1,39}$/D', $code)) {
            throw new InvalidArgumentException('Invalid role code');
        }

        if ($label === '' || mb_strlen($label) > 100) {
            throw new InvalidArgumentException('Invalid role label');
        }

        if ($sortOrder < 0 || $sortOrder > 9999) {
            throw new InvalidArgumentException('Invalid role order');
        }

        return [
            'code'=>$code,
            'label'=>$label,
            'sort_order'=>$sortOrder
        ];
    }

    public static function normalize(array $values): array
    {
        if (count($values) > 50) {
            throw new InvalidArgumentException('Too many roles');
        }

        $result = [];

        foreach ($values as $value) {
            $id = filter_var(
                $value,
                FILTER_VALIDATE_INT,
                ['options'=>['min_range'=>1]]
            );

            if ($id === false) {
                throw new InvalidArgumentException('Invalid role');
            }

            $result[$id] = $id;
        }

        return array_values($result);
    }
}
