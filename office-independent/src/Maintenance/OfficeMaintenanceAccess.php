<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use DomainException;
use PDO;

/** Maintenance belongs to the existing building; project membership is an access path. */
final class OfficeMaintenanceAccess
{
    public function __construct(private readonly PDO $db) {}

    private function permission(bool $write): string
    {
        $membership = $write ? "m.permission='manage'" : "m.permission IN ('read','manage')";
        $permission = "EXISTS (SELECT 1 FROM office_project_buildings pb
            JOIN office_projects p ON p.id=pb.project_id
            JOIN office_project_memberships m ON m.project_id=pb.project_id
            WHERE pb.building_id=b.id AND m.operator_id=a.id AND $membership)";
        if (getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED') === 'enabled') {
            // A register grant alone does not grant write rights to a read-only operator.
            $permission .= " OR (" . ($write ? 'a.can_edit_crm=1 AND ' : '')
                . "EXISTS (SELECT 1 FROM office_building_register_grants g
                    WHERE g.building_id=b.id AND g.operator_id=a.id))";
        }
        return '(' . $permission . ')';
    }

    public function buildings(int $actor): array
    {
        if ($actor < 1) return [];
        $q = $this->db->prepare('SELECT b.id,b.building_name,b.street_address,b.postal_code,b.city
            FROM office_buildings b JOIN office_operator_accounts a ON a.id=? AND a.active=1
            WHERE b.active=1 AND ' . $this->permission(false) . ' ORDER BY b.building_name,b.id');
        $q->execute([$actor]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function building(int $actor, int $buildingId, bool $write = false): ?array
    {
        if ($actor < 1 || $buildingId < 1) return null;
        $q = $this->db->prepare('SELECT b.id,b.building_name,b.street_address,b.postal_code,b.city
            FROM office_buildings b JOIN office_operator_accounts a ON a.id=? AND a.active=1
            WHERE b.id=? AND b.active=1 AND ' . $this->permission($write));
        $q->execute([$actor, $buildingId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function require(int $actor, int $buildingId, bool $write = false): array
    {
        return $this->building($actor, $buildingId, $write)
            ?? throw new DomainException('Gebouw niet gevonden of niet toegankelijk.');
    }

    /** Referenced identities are checked inside the same building on every write. */
    public function validateReferences(int $buildingId, array $dossier): void
    {
        foreach ($dossier['elements'] as $element) {
            foreach (['source_element_id' => 'office_building_elements', 'zone_id' => 'office_building_zones'] as $field => $table) {
                if (($element[$field] ?? null) === null) continue;
                $q = $this->db->prepare('SELECT 1 FROM ' . $table . ' WHERE id=? AND building_id=?');
                $q->execute([$element[$field], $buildingId]);
                if ($q->fetchColumn() === false) throw new DomainException('Bouwdeel of zone hoort niet bij dit gebouw.');
            }
        }
        foreach ($dossier['defects'] as $defect) {
            if (($defect['photo_document_id'] ?? null) === null) continue;
            $q = $this->db->prepare("SELECT 1 FROM office_documents d
                JOIN office_document_contexts c ON c.document_id=d.id
                WHERE d.id=? AND d.lifecycle_status='active' AND d.mime_type IN ('image/jpeg','image/png')
                AND c.context_type='building' AND c.context_id=?
                AND NOT EXISTS (SELECT 1 FROM office_document_contexts other WHERE other.document_id=d.id
                    AND NOT (other.context_type='building' AND other.context_id=?))");
            $q->execute([$defect['photo_document_id'], (string)$buildingId, (string)$buildingId]);
            if ($q->fetchColumn() === false) throw new DomainException('Foto is niet uitsluitend aan dit gebouw gekoppeld.');
        }
    }
}
