<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

require_once __DIR__.'/OnSiteTechnicalDocumentReview.php';

/**
 * Releases references to the authoritative WBS and Office document registry.
 * No general project visibility grants access to employee work packages.
 * The manager ID must come from the verified Office session; the device token
 * must come from the authenticated mobile request, never from an employee ID.
 */
final class OnSiteWorkPackageRepository
{
    private const CATEGORIES = ['drawing','detail','product_sheet','instruction','order_form','safety','quality','other'];
    public function __construct(private readonly PDO $db) {}

    /** @param list<int> $recipients @param array<int,string> $documents */
    public function release(int $operatorId, int $projectId, int $nodeId, int $wbsRevision,
        int $expectedReleaseRevision, string $instructions, array $recipients, array $documents, ?array $technicalReview=null): int
    {
        if (min($operatorId,$projectId,$nodeId,$wbsRevision)<1 || $expectedReleaseRevision<0
            || $expectedReleaseRevision>=2147483647 || count($recipients)>200 || count($documents)>100
            || strlen($instructions)>16000 || preg_match('//u',$instructions)!==1
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$instructions)
            || ($recipients!==[] && trim($instructions)==='')) {
            throw new InvalidArgumentException('invalid_package_release');
        }
        foreach ($recipients as $person) {
            if (!is_int($person) || $person<1) throw new InvalidArgumentException('invalid_recipient');
        }
        if (count(array_unique($recipients))!==count($recipients)) throw new InvalidArgumentException('duplicate_recipient');
        foreach ($documents as $id=>$kind) {
            if (!is_int($id) || $id<1 || !in_array($kind,self::CATEGORIES,true)) throw new InvalidArgumentException('invalid_document');
        }
        $this->db->beginTransaction();
        try {
            // Serialize allocation across WBS nodes within the same project.
            if (!$this->one('SELECT id FROM office_projects WHERE id=?'.$this->lock(),[$projectId])) throw new DomainException('project_not_found');
            // Same lock order for all releases; existing source records stay immutable.
            $node=$this->one('SELECT revision FROM office_project_wbs_nodes WHERE project_id=? AND id=?'.$this->lock(),
                [$projectId,$nodeId]);
            if (!$node || (int)$node['revision']!==$wbsRevision) throw new DomainException('stale_wbs_revision');
            if (!$this->one("SELECT m.operator_id FROM office_project_memberships m
                JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
                WHERE m.project_id=? AND m.operator_id=? AND m.permission='manage'".$this->lock(),[$projectId,$operatorId])) {
                throw new DomainException('package_manage_denied');
            }
            $previous=$this->one('SELECT release_revision FROM office_onsite_package_releases WHERE project_id=? AND wbs_node_id=?
                ORDER BY release_revision DESC LIMIT 1'.$this->lock(),[$projectId,$nodeId]);
            if ((int)($previous['release_revision']??0)!==$expectedReleaseRevision) throw new DomainException('stale_release_revision');
            sort($recipients,SORT_NUMERIC); ksort($documents,SORT_NUMERIC);
            foreach ($recipients as $person) {
                if (!$this->one('SELECT t.person_id FROM office_inzet_project_team t
                    JOIN office_inzet_people p ON p.id=t.person_id AND p.active=1
                    WHERE t.project_id=? AND t.person_id=?'.$this->lock(),[$projectId,$person])) {
                    throw new DomainException('recipient_not_assigned_to_project');
                }
            }
            $originals=[];
            foreach ($documents as $id=>$kind) {
                $document=$this->one('SELECT d.original_id,d.mime_type,o.sha256 FROM office_documents d
                    JOIN office_document_originals o ON o.id=d.original_id
                    WHERE d.id=? AND d.lifecycle_status=? AND o.storage_provider=?
                    AND EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id AND c.context_type=? AND c.context_id=?)
                    AND NOT EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id AND NOT (c.context_type=? AND c.context_id=?))'
                    .$this->lock(),[$id,'active','office_private','project',(string)$projectId,'project',(string)$projectId]);
                if (!$document) throw new DomainException('document_not_releasable');
                $originals[$id]=$document;
            }
            $revision=$expectedReleaseRevision+1;
            (new OnSiteTechnicalDocumentReview($this->db))->record($operatorId,$projectId,$nodeId,$wbsRevision,$revision,$recipients,$documents,$originals,$technicalReview);
            $this->execute('INSERT INTO office_onsite_package_releases
                (project_id,wbs_node_id,release_revision,wbs_revision,instructions,released_by) VALUES (?,?,?,?,?,?)',
                [$projectId,$nodeId,$revision,$wbsRevision,$instructions,$operatorId]);
            foreach ($recipients as $person) $this->execute('INSERT INTO office_onsite_package_recipients
                (project_id,wbs_node_id,release_revision,person_id) VALUES (?,?,?,?)',[$projectId,$nodeId,$revision,$person]);
            foreach ($documents as $id=>$kind) $this->execute('INSERT INTO office_onsite_package_documents
                (project_id,wbs_node_id,release_revision,document_id,original_id,category) VALUES (?,?,?,?,?,?)',
                [$projectId,$nodeId,$revision,$id,(int)$originals[$id]['original_id'],$kind]);
            $this->db->commit();
            return $revision;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Device-bound release list; no financial data or other employee's identity. */
    public function forDevice(string $token): array
    {
        $person=$this->person($token);
        $rows=$this->rows($this->visibleSql().' ORDER BY r.project_id,n.code,r.wbs_node_id LIMIT 201',[$person]);
        if (count($rows)>200) throw new RuntimeException('package_list_limit');
        $technical=new OnSiteTechnicalDocumentReview($this->db);
        $rows=array_values(array_filter($rows,static fn(array $row):bool=>$technical->current((int)$row['project_id'],(int)$row['wbs_node_id'],(int)$row['release_revision'])));
        foreach ($rows as &$row) {
            $row['project_id']=(string)$row['project_id'];
            $row['wbs_node_id']=(string)$row['wbs_node_id'];
            $row['release_revision']=(int)$row['release_revision'];
            $row['documents']=$this->documentRows($person,(int)$row['project_id'],(int)$row['wbs_node_id'],$row['release_revision']);
        }
        unset($row);
        return $rows;
    }

    /** Returns the private storage key only for a currently visible exact release. */
    public function authorizedDocument(string $token,int $project,int $node,int $revision,int $document): array
    {
        $person=$this->person($token);
        $row=$this->one($this->documentSql().' AND d.id=?',[$person,$project,$node,$revision,$document]);
        if (!$row || !(new OnSiteTechnicalDocumentReview($this->db))->current($project,$node,$revision)) throw new DomainException('package_document_not_found');
        return $row;
    }

    /** Acknowledgement is revision-specific and idempotent; not a completion approval. */
    public function acknowledge(string $token,int $project,int $node,int $revision): void
    {
        if (min($project,$node,$revision)<1) throw new InvalidArgumentException('invalid_package');
        $this->db->beginTransaction();
        try {
            // Hold the canonical WBS lock so a concurrent release cannot replace the revision during acknowledgement.
            $this->one('SELECT id FROM office_project_wbs_nodes WHERE project_id=? AND id=?'.$this->lock(),[$project,$node]);
            $person=$this->person($token);
            if (!$this->one($this->visibleSql().' AND r.project_id=? AND r.wbs_node_id=? AND r.release_revision=?'.$this->lock(),
                [$person,$project,$node,$revision]) || !(new OnSiteTechnicalDocumentReview($this->db))->current($project,$node,$revision)) throw new DomainException('package_not_found');
            $this->execute('UPDATE office_onsite_package_recipients SET acknowledged_at=COALESCE(acknowledged_at,CURRENT_TIMESTAMP)
                WHERE project_id=? AND wbs_node_id=? AND release_revision=? AND person_id=?',[$project,$node,$revision,$person]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Manager dashboard: recipients and acknowledgement are never exposed to mobile peers. */
    public function managementView(int $operatorId,int $projectId): array
    {
        if (min($operatorId,$projectId)<1 || !$this->one("SELECT m.operator_id FROM office_project_memberships m
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE m.project_id=? AND m.operator_id=? AND m.permission='manage'",[$projectId,$operatorId])) {
            throw new DomainException('package_manage_denied');
        }
        $nodes=$this->rows('SELECT n.id,n.code,n.title,n.revision,r.release_revision,r.wbs_revision,r.instructions
            FROM office_project_wbs_nodes n LEFT JOIN office_onsite_package_releases r
            ON r.project_id=n.project_id AND r.wbs_node_id=n.id AND NOT EXISTS
                (SELECT 1 FROM office_onsite_package_releases newer WHERE newer.project_id=r.project_id
                AND newer.wbs_node_id=r.wbs_node_id AND newer.release_revision>r.release_revision)
            WHERE n.project_id=? ORDER BY n.code,n.id LIMIT 201',[$projectId]);
        $people=$this->rows('SELECT p.id,p.display_name,t.role_label FROM office_inzet_project_team t
            JOIN office_inzet_people p ON p.id=t.person_id AND p.active=1 WHERE t.project_id=? ORDER BY p.display_name,p.id LIMIT 201',[$projectId]);
        $documents=$this->rows("SELECT d.id,d.title,d.mime_type,o.sha256 FROM office_documents d JOIN office_document_originals o ON o.id=d.original_id
            WHERE d.lifecycle_status='active' AND o.storage_provider='office_private'
            AND EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id AND c.context_type='project' AND c.context_id=?)
            AND NOT EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id AND NOT (c.context_type='project' AND c.context_id=?))
            ORDER BY d.title,d.id LIMIT 201",[(string)$projectId,(string)$projectId]);
        if (max(count($nodes),count($people),count($documents))>200) throw new RuntimeException('package_management_limit');
        foreach ($nodes as &$node) {
            $node['recipients']=[]; $node['documents']=[];
            if ($node['release_revision']!==null) {
                $params=[$projectId,$node['id'],$node['release_revision']];
                $node['recipients']=$this->rows('SELECT a.person_id,p.display_name,a.acknowledged_at
                    FROM office_onsite_package_recipients a JOIN office_inzet_people p ON p.id=a.person_id
                    WHERE a.project_id=? AND a.wbs_node_id=? AND a.release_revision=? ORDER BY p.display_name,p.id',$params);
                $node['documents']=$this->rows('SELECT document_id,category FROM office_onsite_package_documents
                    WHERE project_id=? AND wbs_node_id=? AND release_revision=? ORDER BY document_id',$params);
            }
        }
        unset($node);
        return ['nodes'=>$nodes,'people'=>$people,'documents'=>$documents];
    }

    private function person(string $token): string
    {
        $person=(new OnSiteDeviceTokenRepository($this->db))->resolveEmployee($token);
        if ($person===null || !preg_match('/^[1-9][0-9]{0,18}$/D',$person)) throw new DomainException('device_not_linked');
        return $person;
    }

    private function visibleSql(): string
    {
        return 'SELECT r.project_id,r.wbs_node_id,r.release_revision,n.code,n.title,r.instructions,r.released_at,a.acknowledged_at
            FROM office_onsite_package_recipients a JOIN office_onsite_package_releases r
            ON r.project_id=a.project_id AND r.wbs_node_id=a.wbs_node_id AND r.release_revision=a.release_revision
            JOIN office_project_wbs_nodes n ON n.project_id=r.project_id AND n.id=r.wbs_node_id AND n.revision=r.wbs_revision
            JOIN office_inzet_project_team t ON t.project_id=a.project_id AND t.person_id=a.person_id
            JOIN office_inzet_people p ON p.id=a.person_id AND p.active=1
            WHERE a.person_id=? AND NOT EXISTS (SELECT 1 FROM office_onsite_package_releases newer
            WHERE newer.project_id=r.project_id AND newer.wbs_node_id=r.wbs_node_id AND newer.release_revision>r.release_revision)';
    }

    private function documentSql(): string
    {
        return "SELECT d.id,d.title,d.original_filename,d.mime_type,o.storage_key,link.category
            FROM office_onsite_package_documents link
            JOIN office_documents d ON d.id=link.document_id AND d.original_id=link.original_id AND d.lifecycle_status='active'
            JOIN office_document_originals o ON o.id=d.original_id AND o.storage_provider='office_private'
            WHERE EXISTS (SELECT 1 FROM (".$this->visibleSql().") v
                WHERE v.project_id=link.project_id AND v.wbs_node_id=link.wbs_node_id AND v.release_revision=link.release_revision)
            AND link.project_id=? AND link.wbs_node_id=? AND link.release_revision=?
            AND EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id AND c.context_type='project' AND c.context_id=CAST(link.project_id AS CHAR))
            AND NOT EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id AND NOT (c.context_type='project' AND c.context_id=CAST(link.project_id AS CHAR)))";
    }

    private function documentRows(string $person,int $project,int $node,int $revision): array
    {
        $rows=$this->rows($this->documentSql().' ORDER BY d.id',[$person,$project,$node,$revision]);
        foreach ($rows as &$row) { unset($row['storage_key']); $row['id']=(string)$row['id']; }
        unset($row);
        return $rows;
    }
    private function lock(): string { return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE'; }
    private function execute(string $sql,array $args): \PDOStatement { $q=$this->db->prepare($sql); $q->execute($args); return $q; }
    private function one(string $sql,array $args): array|false { return $this->execute($sql,$args)->fetch(PDO::FETCH_ASSOC); }
    private function rows(string $sql,array $args): array { return $this->execute($sql,$args)->fetchAll(PDO::FETCH_ASSOC); }
}
