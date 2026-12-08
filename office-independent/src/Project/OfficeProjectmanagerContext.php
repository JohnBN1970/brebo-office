<?php

declare(strict_types=1);

namespace Brebo\Office\Project;

use PDO;
use Throwable;

require_once __DIR__.'/OfficeProjectPlanReader.php';

final class OfficeProjectmanagerContext
{
    public function __construct(private readonly PDO $db) {}

    /** Use only after the native project access check. */
    public function read(int $projectId, string $actor, bool $canReadCrm): array
    {
        require_once dirname(__DIR__).'/Buildings/OfficeBuildingRepository.php';
        require_once dirname(__DIR__).'/Buildings/OfficeBuildingZoneRepository.php';
        require_once __DIR__.'/OfficeBuildingElementRepository.php';
        $buildings = $this->optional('buildings', fn() =>
            (new \Brebo\Office\Buildings\OfficeBuildingRepository($this->db))->forProject((string)$projectId)
        );
        $zones = $this->optional('zones', fn() =>
            (new \Brebo\Office\Buildings\OfficeBuildingZoneRepository($this->db))->forProject(
                (string)$projectId,
                fn(string $id): bool => (new OfficeNativeProjectAccess($this->db))->canRead((int)$actor, (int)$id)
            )
        );
        $elements = [];
        foreach ($buildings ?? [] as $building) {
            $entries = $this->optional('building elements', fn() =>
                (new OfficeBuildingElementRepository($this->db))->forBuilding((int)$building['id'])
            );
            foreach ($entries ?? [] as $element) {
                $elements[] = ['id'=>$element['id'], 'building'=>$building['building_name'],
                    'code'=>$element['element_code'], 'title'=>$element['description']];
            }
        }
        $team = $this->optional('team', fn() => $this->rows(
            'SELECT p.display_name, t.role_label
               FROM office_inzet_project_team t JOIN office_inzet_people p ON p.id = t.person_id
              WHERE t.project_id = ? AND p.active = 1 ORDER BY p.display_name, p.id', [$projectId]
        ));
        $plan = $this->optional('planning', fn() =>
            OfficeProjectPlanReader::enrich($this->db, [['id' => $projectId]])[0]['plan_items'] ?? []
        );
        $documents = $this->optional('documents', fn() => $this->rows(
            "SELECT d.id,d.title FROM office_documents d
             WHERE d.lifecycle_status='active'
             AND EXISTS (SELECT 1 FROM office_document_contexts c
                 WHERE c.document_id=d.id AND c.context_type='project' AND c.context_id=?)
             AND NOT EXISTS (SELECT 1 FROM office_document_contexts c
                 WHERE c.document_id=d.id AND NOT (c.context_type='project' AND c.context_id=?))
             ORDER BY d.title,d.id", [(string)$projectId, (string)$projectId]
        ));
        $client = $canReadCrm ? $this->optional('relation', fn() => $this->client($projectId)) : null;
        return ['buildings' => $buildings, 'team' => $team, 'plan' => $plan,
            'client' => $client['name'] ?? null, 'contacts'=>$client['contacts'] ?? [], 'documents' => $documents,
            'zones'=>$zones, 'elements'=>$elements, 'serviceFinance' => $this->finance($projectId, $actor)];
    }

    private function client(int $projectId): ?array
    {
        require_once dirname(__DIR__).'/Crm/OfficeCrmProjectHandoff.php';
        $links = $this->rows(
            'SELECT opportunity_id AS deal_id, relation_id FROM office_crm_direct_project_transfers WHERE project_id=?
             UNION ALL SELECT crm_opportunity_id AS deal_id, NULL FROM office_calc_crm_acceptance_transfers WHERE office_project_id=?',
            [$projectId, $projectId]
        );
        if (count($links) !== 1) return null;
        $dealId = (int)$links[0]['deal_id'];
        if ($dealId < 1 || (new \Brebo\Office\Crm\OfficeCrmProjectHandoff($this->db))->projectId($dealId) !== $projectId) {
            return null;
        }
        $deals = $this->rows(
            'SELECT o.relation_id, r.display_name FROM office_crm_opportunities o JOIN office_crm_relations r ON r.id=o.relation_id WHERE o.id=?',
            [$dealId]
        );
        $deal = $deals[0] ?? null;
        if ($deal === null || ($links[0]['relation_id'] !== null && (int)$links[0]['relation_id'] !== (int)$deal['relation_id'])) {
            return null;
        }
        $contacts = $this->rows(
            "SELECT p.id,p.given_name,p.family_name,p.email FROM office_crm_contact_people p
             JOIN office_crm_relation_contacts c ON c.contact_id=p.id
             WHERE c.relation_id=? AND p.status='active' ORDER BY c.is_primary DESC,p.family_name,p.given_name,p.id",
            [(int)$deal['relation_id']]
        );
        return ['name'=>$deal['display_name'], 'contacts'=>$contacts];
    }

    private function finance(int $projectId, string $actor): ?array
    {
        return $this->optional('finance', function () use ($projectId, $actor): array {
            foreach (['OfficeProjectContractRepository.php', 'OfficeProjectChangeOrderRepository.php', 'OfficeProjectTermRepository.php',
                'OfficeProjectContractValue.php', 'OfficeProjectFinanceOverview.php'] as $file) {
                require_once __DIR__.'/'.$file;
            }
            require_once dirname(__DIR__).'/Finance/OfficeFinanceAccess.php';
            return (new OfficeProjectFinanceOverview($this->db))->forProject($actor, $projectId);
        });
    }

    private function rows(string $sql, array $parameters): array
    {
        $query = $this->db->prepare($sql);
        $query->execute($parameters);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function optional(string $source, callable $read): mixed
    {
        try {
            return $read();
        } catch (\DomainException) {
            return null;
        } catch (Throwable $error) {
            error_log('Projectmanager context '.$source.': '.get_class($error));
            return null;
        }
    }
}
