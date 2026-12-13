<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Intake\OfficeMount;
use DomainException;
use PDO;

require_once dirname(__DIR__).'/Intake/OfficeMount.php';
require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';
require_once __DIR__.'/OfficeFtdPersonImportPreview.php';

/** Test-only explicit mapping, never a new personnel record, team membership or access grant.
 * Caller must provide a private, independently trusted source export, not browser JSON.
 */
final class OfficeFtdPersonLinkStore
{
    private const MIGRATION='ftd-person-links-20261212-v1';
    public function __construct(private readonly PDO $db) {}

    private function configured():void
    {
        if(!OfficeMount::isTest()||getenv('OFFICE_TEST_FTD_PERSON_LINK_SCHEMA_VERIFIED')!=='enabled'
            ||$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||$this->db->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION||$this->db->inTransaction())
            throw new DomainException('FTD-medewerkerskoppeling niet vrijgegeven.');
        $database=$this->db->query('SELECT DATABASE()')->fetchColumn();
        if(!in_array($database,['brebo_office_test','u213420663_office_test'],true)
            &&!($database==='office_ftd_person_ci'&&PHP_SAPI==='cli'&&getenv('OFFICE_FTD_PERSON_CI')==='enabled'))
            throw new DomainException('Onjuiste FTD-testdatabase.');
        $q=$this->db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute([self::MIGRATION]);$registered=$q->fetchColumn();
        $checksum=hash_file('sha256',dirname(__DIR__,2).'/schema/office-ftd-person-links.sql');
        if(!is_string($registered)||!is_string($checksum)||!hash_equals($registered,$checksum))
            throw new DomainException('FTD-medewerkerskoppelschema niet geverifieerd.');
    }

    private function authorize(int $actor,int $project,bool $lock=false):void
    {
        if($actor<1||$project<1||!(new OfficeTestSiteAdministratorAccess($this->db))->isAuthorized((string)$actor,true))
            throw new DomainException('Bevoegde Office-test-sitebeheerder vereist.');
        // Lock the canonical administrator and project-manage evidence for a write.
        $q=$this->db->prepare("SELECT a.id FROM office_operator_accounts a
            JOIN office_test_site_administrators s ON s.operator_id=a.id
            JOIN office_project_memberships m ON m.operator_id=a.id
            JOIN office_projects p ON p.id=m.project_id
            WHERE a.id=? AND a.active=1 AND m.project_id=? AND m.permission='manage'".($lock?' FOR UPDATE':''));
        $q->execute([$actor,$project]);
        if((int)$q->fetchColumn()!==$actor)throw new DomainException('Beheerrecht op beoordelingsproject vereist.');
    }

    private function targets(int $actor,int $project,bool $lock=false):array
    {
        $q=$this->db->prepare("SELECT p.id,p.display_name,p.active FROM office_inzet_people p
            JOIN office_inzet_project_team t ON t.person_id=p.id
            JOIN office_project_memberships m ON m.project_id=t.project_id
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE t.project_id=? AND m.operator_id=? AND m.permission='manage'
            ORDER BY p.id LIMIT 10001".($lock?' FOR UPDATE':''));
        $q->execute([$project,$actor]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>10000)throw new DomainException('Medewerkersscope te groot.');
        foreach($rows as &$row){
            if(!in_array((string)$row['active'],['0','1'],true))throw new DomainException('Medewerkerstatus niet verifieerbaar.');
            $row['id']=(int)$row['id'];$row['active']=(int)$row['active']===1;
        }
        unset($row);return $rows;
    }

    private function mappings(string $instance,bool $lock=false):array
    {
        $q=$this->db->prepare('SELECT source_instance,source_id AS id,source_generation AS generation,office_person_id
            FROM office_ftd_person_links WHERE source_instance=? ORDER BY source_id,source_generation LIMIT 10001'.($lock?' FOR UPDATE':''));
        $q->execute([$instance]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>10000)throw new DomainException('FTD-medewerkerskoppelregister te groot.');
        foreach($rows as &$row)foreach(['id','generation','office_person_id'] as $field)$row[$field]=(int)$row[$field];
        unset($row);return $rows;
    }

    public function preview(int $actor,int $project,string $json,string $instance,int $now,int $maxAgeSeconds):array
    {
        $this->configured();$this->authorize($actor,$project);
        return OfficeFtdPersonImportPreview::inspect($json,$instance,$this->targets($actor,$project),$this->mappings($instance),$now,$maxAgeSeconds);
    }

    /** Existing active team members only; used by the authorized confirmation form. */
    public function reviewTargets(int $actor,int $project):array
    {
        $this->configured();$this->authorize($actor,$project);
        return array_values(array_filter($this->targets($actor,$project),static fn(array $p):bool=>$p['active']));
    }

    /** Separate purpose from project transfer and source refresh; bind exact source identity. */
    public static function linkToken(string $secret,string $session,int $project,string $sha,int $sourceId,int $generation):string
    {
        if(strlen($secret)<32||$session===''||$project<1||$sourceId<1||$generation<1
            ||preg_match('/^[a-f0-9]{64}$/D',$sha)!==1)
            throw new DomainException('Ongeldig medewerkerskoppelformulier.');
        return hash_hmac('sha256',json_encode(['ftd-person-link-v1',$session,$project,$sha,$sourceId,$generation],JSON_THROW_ON_ERROR),$secret);
    }

    /** Explicit active person link. A reused/archived source needs a separate historical review path. */
    public function link(int $actor,int $project,string $json,string $instance,string $expectedSha,int $sourceId,
        int $generation,int $target,string $reason,int $now,int $maxAgeSeconds):int
    {
        $this->configured();$reason=trim($reason);
        $sha=hash('sha256',$json);
        if(!hash_equals($sha,$expectedSha)||$sourceId<1||$generation<1||$target<1||$reason===''||mb_strlen($reason)>500
            ||str_contains($reason,"\0"))throw new DomainException('Ongeldige of gewijzigde medewerkerskoppeling.');
        $this->authorize($actor,$project);
        $this->db->beginTransaction();
        try{
            $this->authorize($actor,$project,true);
            $targets=$this->targets($actor,$project,true);$allowed=false;
            foreach($targets as $person)if($person['id']===$target&&$person['active']){$allowed=true;break;}
            if(!$allowed)throw new DomainException('Actieve bestaande medewerker in beheerd project vereist.');
            $maps=$this->mappings($instance,true);
            $preview=OfficeFtdPersonImportPreview::inspect($json,$instance,$targets,$maps,$now,$maxAgeSeconds);
            if(!$preview['fresh'])throw new DomainException('FTD-medewerkersinventaris is verlopen.');
            $row=null;
            foreach($preview['people'] as $candidate)
                if($candidate['source_id']===$sourceId&&$candidate['source_generation']===$generation){$row=$candidate;break;}
            if($row===null||$row['archived'])throw new DomainException('Actieve actuele FTD-identiteit vereist.');
            if($row['state']==='linked'&&$row['office_person']['id']===$target){
                $this->db->commit();return $target;
            }
            if(!in_array($row['state'],['candidate_review','missing_mapping_review'],true))
                throw new DomainException('Bestaande of hergebruikte FTD-identiteit vereist afzonderlijke beoordeling.');
            $taken=$this->db->prepare('SELECT 1 FROM office_ftd_person_links WHERE office_person_id=? FOR UPDATE');
            $taken->execute([$target]);
            if($taken->fetchColumn()!==false)throw new DomainException('Doelmedewerker heeft al een FTD-koppeling.');
            $q=$this->db->prepare('INSERT INTO office_ftd_person_links
                (source_instance,source_id,source_generation,office_person_id,review_project_id,source_sha256,linked_by_operator_id,reason)
                VALUES(?,?,?,?,?,?,?,?)');
            $q->execute([$instance,$sourceId,$generation,$target,$project,$sha,$actor,$reason]);
            $this->db->commit();return $target;
        }catch(\Throwable $e){
            if($this->db->inTransaction())$this->db->rollBack();throw $e;
        }
    }

    /** Recheck only existing authorized project/team and active identities before a feed scope is built.
     * The caller still has to verify source inventory freshness and source archive status.
     */
    public function activeMappingsForProject(int $actor,int $project,string $instance):array
    {
        $this->configured();$this->authorize($actor,$project);
        $q=$this->db->prepare("SELECT l.source_instance,l.source_id AS id,l.source_generation AS generation,l.office_person_id
            FROM office_ftd_person_links l JOIN office_inzet_people p ON p.id=l.office_person_id AND p.active=1
            JOIN office_inzet_project_team t ON t.person_id=p.id
            JOIN office_project_memberships m ON m.project_id=t.project_id
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            JOIN office_test_site_administrators s ON s.operator_id=a.id
            WHERE l.source_instance=? AND t.project_id=? AND m.operator_id=? AND m.permission='manage'
            ORDER BY l.source_id,l.source_generation LIMIT 10001");
        $q->execute([$instance,$project,$actor]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>10000)throw new DomainException('FTD-medewerkersscope te groot.');
        foreach($rows as &$row)foreach(['id','generation','office_person_id'] as $field)$row[$field]=(int)$row[$field];
        unset($row);return $rows;
    }
}
