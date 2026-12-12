<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use Brebo\Office\Project\OfficeNativeProjectAccess;

final class OfficeReportCentralAccess
{
    public function __construct(
        private readonly \PDO $pdo
    ) {}

    public function __invoke(
        string $actor,
        string $permission,
        string $type,
        string $id
    ):bool {
        if ((!in_array($type,['project','building'],true) || ($type==='building' && getenv('OFFICE_TEST_BUILDING_REPORT_APPROVAL_ENABLED')!=='enabled'))
            || !preg_match('/^[1-9][0-9]*$/D',$actor)
            || !preg_match('/^[1-9][0-9]*$/D',$id)) {
            return false;
        }

        $grant=match ($permission) {
            'report.submit'=>'submit',
            'report.review'=>'review',
            'report.issue'=>'issue',
            default=>null
        };

        if ($grant===null) {
            return false;
        }

        if($type==='building'){
            if((string)(int)$actor!==$actor||(string)(int)$id!==$id)return false;
            require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceAccess.php';
            $buildings=new \Brebo\Office\Maintenance\OfficeMaintenanceAccess($this->pdo);
            if($buildings->building((int)$actor,(int)$id,$grant!=='review')===null)return false;
        }else{
            $projects=new OfficeNativeProjectAccess($this->pdo);
            if (!$projects->canRead((int)$actor,(int)$id)) return false;
            if ($grant!=='review' && !$projects->canManage((int)$actor,(int)$id)) return false;
        }

        $query=$this->pdo->prepare(
            "SELECT 1
             FROM office_module_permissions p
             JOIN office_operator_accounts a
               ON a.id=p.operator_id
             WHERE p.operator_id=?
               AND p.module='reports'
               AND p.permission=?
               AND a.active=1
               AND EXISTS (
                   SELECT 1
                   FROM office_module_permissions r
                   WHERE r.operator_id=p.operator_id
                     AND r.module='reports'
                     AND r.permission='read'
               )
             LIMIT 1"
        );

        $query->execute([(int)$actor,$grant]);

        return $query->fetchColumn()!==false;
    }
}
