<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;

require_once __DIR__.'/OfficePersonnelPermissionCatalog.php';
require_once dirname(__DIR__)
    .'/Approval/OfficeTestSiteAdministratorAccess.php';

final class OfficePersonnelPermissionRead
{
    public function __construct(private PDO $db)
    {
    }

    public function read(
        int $personId,
        string $actorId
    ): array {
        if (
            getenv('OFFICE_BASE_PATH') !== '/office-test'
            || $this->db->query('SELECT DATABASE()')->fetchColumn()
                !== 'brebo_office_test'
            || !(new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess(
                $this->db
            ))->isAuthorized($actorId,true)
        ) {
            throw new DomainException('Geen bevoegdheid.');
        }

        $q = $this->db->prepare(
            'SELECT p.module,p.permission
             FROM office_account_personnel_links l
             JOIN office_operator_accounts a
               ON a.id=l.operator_id
             JOIN office_module_permissions p
               ON p.operator_id=a.id
             WHERE l.person_id=?
             ORDER BY p.module,p.permission'
        );

        $q->execute([$personId]);

        $grants = [];

        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grants[$row['module']][$row['permission']] = true;
        }

        $result = [];

        foreach (
            OfficePersonnelPermissionCatalog::modules()
            as $module=>$definition
        ) {
            $permissions = [];

            foreach ($definition['permissions'] as $code=>$label) {
                $permissions[] = [
                    'code'=>$code,
                    'label'=>$label,
                    'granted'=>isset($grants[$module][$code])
                ];
            }

            $result[] = [
                'module'=>$module,
                'label'=>$definition['label'],
                'permissions'=>$permissions
            ];
        }

        return $result;
    }
}
