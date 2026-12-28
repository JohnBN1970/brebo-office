<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

use PDO;
use RuntimeException;

require_once __DIR__.'/OfficeCl204KozijnMeasureContract.php';
require_once __DIR__.'/OfficeCl204BuildingDraftService.php';
require_once __DIR__.'/OfficeProcessFormRepository.php';

final class OfficeCl204KozijnMeasureService
{
    public function __construct(
        private readonly PDO $db
    ) {}

    private function requireAccess(
        int $operatorId,
        int $buildingId,
        bool $manage
    ): void {
        if ($operatorId<1 || $buildingId<1) {
            throw new \InvalidArgumentException(
                'Ongeldige opnamecontext'
            );
        }

        $permission=$manage
            ? "m.permission='manage'"
            : "m.permission IN ('read','manage')";

        $stmt=$this->db->prepare(
            "SELECT 1
               FROM office_project_buildings pb
               JOIN office_project_memberships m
                 ON m.project_id=pb.project_id
               JOIN office_operator_accounts a
                 ON a.id=m.operator_id
                AND a.active=1
               JOIN office_buildings b
                 ON b.id=pb.building_id
                AND b.active=1
              WHERE pb.building_id=?
                AND m.operator_id=?
                AND ".$permission."
              LIMIT 1"
        );

        $stmt->execute([
            $buildingId,$operatorId
        ]);

        if ($stmt->fetchColumn()===false) {
            throw new RuntimeException(
                'Geen toegang tot gebouwopname'
            );
        }
    }

    public function load(
        int $operatorId,
        int $buildingId,
        int $opnameId
    ): array {
        $this->requireAccess(
            $operatorId,$buildingId,false
        );

        $repo=new OfficeProcessFormRepository(
            $this->db
        );

        $stored=$repo->loadBuildingOpname(
            $buildingId,$opnameId
        );

        if ($stored===null) {
            throw new RuntimeException(
                'Opname niet gevonden'
            );
        }

        $data=$stored['data'];

        // Do not expose document IDs or signature
        // evidence through this initial mobile contract.
        return [
            'operator_id'=>$operatorId,
            'contract_version'=>
                OfficeCl204KozijnMeasureContract::VERSION,
            'building_id'=>$buildingId,
            'opname_id'=>$opnameId,
            'revision'=>(int)$stored['revision'],
            'status'=>$stored['status'],
            'kozijnopname'=>
                OfficeCl204KozijnMeasureContract::editable(
                    $data
                )
        ];
    }

    public function save(
        int $operatorId,
        int $buildingId,
        int $opnameId,
        array $payload
    ): array {
        // The host must authenticate the operator
        // and authorize the request before invocation.

        $this->requireAccess(
            $operatorId,$buildingId,true
        );

        $input=
            OfficeCl204KozijnMeasureContract::validate(
                $payload
            );

        $repo=new OfficeProcessFormRepository(
            $this->db
        );

        $stored=$repo->loadBuildingOpname(
            $buildingId,$opnameId
        );

        if ($stored===null
            || $stored['status']!=='concept') {
            throw new RuntimeException(
                'Conceptopname niet beschikbaar'
            );
        }

        if ((int)$stored['revision']
            !==$input['revision']) {
            throw new RuntimeException(
                'Revisieconflict: opnieuw synchroniseren'
            );
        }

        $existing=$stored['data'];

        // Preserve the existing CL-204 controls.
        // Measure edits only the window survey section.

        $controls=[];

        foreach (
            $existing['controls'] ?? [] as $key=>$item
        ) {
            $controls[$key]=[
                'status'=>$item['status']
            ];
        }

        $post=[
            'cl204'=>[
                'controls'=>$controls
            ],
            'cl204_disciplines'=>implode(
                "\n",
                $existing['disciplines'] ?? []
            ),
            'kozijnopname_json'=>json_encode(
                $input['form'],
                JSON_THROW_ON_ERROR
            ),
            'kozijnopname_complete'=>'1',
            'kozijnopname_position_count'=>
                (string)count(
                    $input['form']['kozijnen']
                )
        ];

        $service=new OfficeCl204BuildingDraftService(
            $this->db
        );

        $saved=$service->save(
            $buildingId,
            $operatorId,
            $post,
            'Kozijnopname bijgewerkt via Measure',
            $opnameId,
            $input['revision']
        );

        return [
            'ok'=>true,
            'building_id'=>$buildingId,
            'opname_id'=>(int)$saved['id'],
            'revision'=>(int)$saved['revision']
        ];
    }
}
