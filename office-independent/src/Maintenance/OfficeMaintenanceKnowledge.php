<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use Brebo\Office\Documents\OfficeAiKnowledgeAccess;
use Brebo\Office\Documents\OfficeAiKnowledgeContext;
use Brebo\Office\Documents\OfficeAiKnowledgeStore;
use DomainException;
use PDO;

require_once __DIR__.'/OfficeMaintenanceAccess.php';
require_once dirname(__DIR__). '/Project/OfficeNativeProjectAccess.php';
require_once dirname(__DIR__). '/Documents/OfficeAiKnowledgeAccess.php';
require_once dirname(__DIR__). '/Documents/OfficeAiKnowledgeStore.php';
require_once dirname(__DIR__). '/Documents/OfficeAiKnowledgeView.php';
require_once dirname(__DIR__). '/Documents/OfficeAiKnowledgeContext.php';

/** Read-only MJOP source adapter. No separate catalogue, normative scores or automatic mutations. */
final class OfficeMaintenanceKnowledge
{
    private const DOMAINS = ['inspection','construction'];
    private readonly OfficeAiKnowledgeStore $store;

    public function __construct(private readonly PDO $db)
    {
        $access = new OfficeAiKnowledgeAccess($db);
        $this->store = new OfficeAiKnowledgeStore($db, \Closure::fromCallable($access));
    }

    private function authorize(int $actor, int $building, int $project, string $domain): void
    {
        if (!in_array($domain,self::DOMAINS,true) || $project < 1) throw new DomainException('Ongeldige onderhoudskenniscontext.');
        (new OfficeMaintenanceAccess($this->db))->require($actor,$building);
        $q=$this->db->prepare('SELECT 1 FROM office_project_buildings WHERE building_id=? AND project_id=?');
        $q->execute([$building,$project]);
        if ($q->fetchColumn()===false) throw new DomainException('Project hoort niet bij dit gebouw.');
        // Building access never implies access to another project's knowledge.
        if (!(new OfficeAiKnowledgeAccess($this->db))((string)$actor,'project',(string)$project,'read')) {
            throw new DomainException('Onderhoudskennis niet toegankelijk of niet geactiveerd.');
        }
    }

    /** At most 100 current approved sources, as in the existing knowledge store. */
    public function catalogue(int $actor,int $building,int $project,string $domain): array
    {
        $this->authorize($actor,$building,$project,$domain);
        $rows=$this->store->approved((string)$actor,'project',(string)$project,$domain);
        return array_map(static fn(array $row):array=>[
            'id'=>$row['knowledge_id'],'revision'=>(int)$row['revision'],
            'title'=>$row['title'],'source'=>$row['source_reference'],
            'domain'=>$row['domain_code'],'sha256'=>$row['content_sha256'],
        ],$rows);
    }

    /** Exact selected current revisions; stale, withdrawn or cross-project knowledge fails closed. */
    public function select(int $actor,int $building,int $project,string $domain,array $expected): array
    {
        $this->authorize($actor,$building,$project,$domain);
        if (!array_is_list($expected) || count($expected)>20) throw new DomainException('Kies maximaal twintig kennisbronnen.');
        $ids=[];$revisions=[];
        foreach ($expected as $source) {
            if (!is_array($source) || !is_string($id=$source['id']??null) ||
                !preg_match('/^[a-f0-9]{32}$/D',$id) || !is_int($rev=$source['revision']??null) || $rev<1 ||
                !is_string($hash=$source['sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$hash) ||
                isset($revisions[$id])) throw new DomainException('Ongeldige of dubbele kennisbron.');
            $ids[]=$id;$revisions[$id]=[$rev,$hash];
        }
        $rows=(new OfficeAiKnowledgeContext($this->store))->select((string)$actor,(string)$project,$domain,$ids);
        foreach ($rows as &$row) {
            $hash=hash('sha256',$row['content']);
            if ($row['revision']!==$revisions[$row['id']][0] || !hash_equals($revisions[$row['id']][1],$hash)) {
                throw new DomainException('Kennisbron gewijzigd; kies de actuele goedgekeurde revisie.');
            }
            $row['sha256']=$hash;$row['domain']=$domain;$row['project_id']=$project;
        }
        unset($row);
        $this->authorize($actor,$building,$project,$domain);
        return $rows;
    }
}
