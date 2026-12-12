<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Intake\OfficeMount;
use PDO;

require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';
require_once dirname(__DIR__).'/Intake/OfficeMount.php';
require_once __DIR__.'/OfficeFtdProjectImportPreview.php';
require_once __DIR__.'/OfficeNativeProjectWriter.php';

/** Explicit one-time FTD project transfer. Existing native projects remain the authority. */
final class OfficeFtdProjectTransfer
{
    public function __construct(private readonly PDO $db) {}

    public static function allowsRuntimeDatabase(mixed $database): bool
    {
        return OfficeMount::isTest() && in_array($database,
            ['brebo_office_test','u213420663_office_test'],true);
    }

    private function lock(): string
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    }

    private function authorize(int $actor,bool $lock=false): void
    {
        if($actor<1 || !OfficeMount::isTest() ||
            !(new OfficeTestSiteAdministratorAccess($this->db))->isAuthorized((string)$actor,true))
            throw new \DomainException('Alleen bevoegde Office-test-sitebeheerder.');
        if($lock) {
            $q=$this->db->prepare('SELECT a.id FROM office_operator_accounts a
                JOIN office_test_site_administrators s ON s.operator_id=a.id WHERE a.id=? AND a.active=1'.$this->lock());
            $q->execute([$actor]);
            if((int)$q->fetchColumn()!==$actor) throw new \DomainException('Bevoegdheid gewijzigd.');
        }
    }

    public function projects(int $actor,bool $manageOnly=false): array
    {
        $this->authorize($actor);
        $permission=$manageOnly?"='manage'":" IN ('read','manage')";
        $code=OfficeNativeProjectWriter::hasCodeColumn($this->db)?"NULLIF(TRIM(p.code),'')":"NULL";
        $q=$this->db->prepare("SELECT DISTINCT p.id,".$code." AS code,p.title,p.status FROM office_projects p
            JOIN office_project_memberships m ON m.project_id=p.id
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE m.operator_id=? AND m.permission".$permission." ORDER BY p.id LIMIT 10001");
        $q->execute([$actor]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>10000) throw new \RuntimeException('Projectscope te groot voor volledige controle.');
        foreach($rows as &$row) $row['id']=(int)$row['id'];
        unset($row);
        return $rows;
    }

    private function mappings(string $instance): array
    {
        $q=$this->db->prepare('SELECT source_instance,source_id AS id,source_generation AS generation,
            office_project_id FROM office_ftd_project_links WHERE source_instance=? ORDER BY source_id,source_generation LIMIT 10001');
        $q->execute([$instance]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>10000) throw new \RuntimeException('FTD-koppelregister te groot.');
        foreach($rows as &$row) foreach(['id','generation','office_project_id'] as $key) $row[$key]=(int)$row[$key];
        unset($row);
        return $rows;
    }

    public function preview(int $actor,string $json,string $instance): array
    {
        $this->authorize($actor);
        return OfficeFtdProjectImportPreview::inspect($json,$instance,$this->projects($actor),$this->mappings($instance));
    }

    public function canCreate(int $actor): bool
    {
        $this->authorize($actor);
        $q=$this->db->prepare("SELECT 1 FROM office_module_permissions g
            JOIN office_operator_accounts a ON a.id=g.operator_id AND a.active=1
            WHERE g.operator_id=? AND g.module='projects' AND g.permission='create' LIMIT 1");
        $q->execute([$actor]);
        return $q->fetchColumn()!==false;
    }

    private function manageable(int $actor,int $project): bool
    {
        $q=$this->db->prepare("SELECT p.id FROM office_projects p
            JOIN office_project_memberships m ON m.project_id=p.id AND m.permission='manage'
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE p.id=? AND m.operator_id=?".$this->lock());
        $q->execute([$project,$actor]);
        return (int)$q->fetchColumn()===$project;
    }

    /** Source JSON is freshly read by the trusted caller, not supplied by the browser. */
    public function transfer(int $actor,string $json,string $instance,string $expectedSha,int $sourceId,
        int $generation,string $action,?int $target,string $reason): int
    {
        $sha=hash('sha256',$json);$reason=trim($reason);
        if(!hash_equals($sha,$expectedSha)||$sourceId<1||$generation<1
            ||!in_array($action,['link','create'],true)
            ||($action==='link'&&($target===null||$target<1))
            ||($action==='create'&&$target!==null)||$reason===''||mb_strlen($reason)>500
            ||str_contains($reason,"\0")||$this->db->inTransaction())
            throw new \DomainException('Ongeldige of gewijzigde overdracht.');
        $this->authorize($actor);
        $this->db->beginTransaction();
        try {
            $this->authorize($actor,true);
            $preview=$this->preview($actor,$json,$instance);$row=null;
            foreach($preview['projects'] as $candidate) {
                if($candidate['source_id']===$sourceId&&$candidate['source_generation']===$generation) {$row=$candidate;break;}
            }
            if($row===null) throw new \DomainException('FTD-project ontbreekt in de actuele export.');
            $existing=$this->db->prepare('SELECT office_project_id,link_kind FROM office_ftd_project_links
                WHERE source_instance=? AND source_id=? AND source_generation=?'.$this->lock());
            $existing->execute([$instance,$sourceId,$generation]);
            if($saved=$existing->fetch(PDO::FETCH_ASSOC)) {
                $project=(int)$saved['office_project_id'];
                if(!$this->manageable($actor,$project)||$saved['link_kind']!==$action
                    ||($action==='link'&&$target!==$project))
                    throw new \DomainException('Projectkoppeling bestaat al of is niet toegankelijk.');
                $this->db->commit();return $project;
            }
            if($action==='link') {
                if(!$this->manageable($actor,(int)$target)) throw new \DomainException('Beheerrecht op doelproject vereist.');
                $project=(int)$target;
            } else {
                if($row['state']!=='new_project_review'||$row['archived']||!$this->canCreate($actor))
                    throw new \DomainException('Nieuwe projectaanmaak vereist een actief, nieuw bronproject en aanmaakrecht.');
                $code='FTD-'.substr(hash('sha256',$row['source_project_key']),0,24);
                // Do not disclose hidden project identities; prevent duplicate creation.
                $hasCode=OfficeNativeProjectWriter::hasCodeColumn($this->db);
                $duplicate=$this->db->prepare('SELECT id FROM office_projects
                    WHERE (LOWER(TRIM(title))=LOWER(TRIM(?))'.($hasCode?' OR code=?':'').') LIMIT 1'.$this->lock());
                $duplicate->execute($hasCode?[$row['name'],$code]:[$row['name']]);
                if($duplicate->fetchColumn()!==false)
                    throw new \DomainException('Mogelijk bestaand project: controleer de projectidentiteit.');
                $project=OfficeNativeProjectWriter::create($this->db,$actor,$row['name'],$code,
                    'Bestaand FTD-werk; import gecontroleerd. Projectvoorbereiding en vierogen-vrijgave vereist.');
            }
            $taken=$this->db->prepare('SELECT 1 FROM office_ftd_project_links WHERE office_project_id=?'.$this->lock());
            $taken->execute([$project]);
            if($taken->fetchColumn()!==false) throw new \DomainException('Doelproject heeft al een FTD-koppeling.');
            $insert=$this->db->prepare('INSERT INTO office_ftd_project_links
                (source_instance,source_id,source_generation,office_project_id,source_sha256,linked_by_operator_id,link_kind,reason)
                VALUES (?,?,?,?,?,?,?,?)');
            $insert->execute([$instance,$sourceId,$generation,$project,$sha,$actor,$action,$reason]);
            $this->db->commit();return $project;
        } catch(\Throwable $e) {
            if($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
