<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Project\OfficeFtdProjectTransfer;
use Brebo\Office\Project\OfficeNativeProjectAccess;
use DateTimeImmutable;
use DomainException;
use PDO;

require_once dirname(__DIR__).'/Intake/OfficeMount.php';
require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';
require_once dirname(__DIR__).'/Project/OfficeFtdProjectTransfer.php';
require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';
require_once __DIR__.'/OfficeFtdPersonLinkStore.php';
require_once __DIR__.'/OfficeFtdHoursSnapshotStore.php';
require_once __DIR__.'/OfficeFtdWeekComparison.php';

/** Read-side composition for the existing week snapshot. No HTTP feed refresh,
 * writes, new identities, grants, or raw source data returned to the view.
 */
final class OfficeFtdWeekSource
{
    private static function need(bool $ok):void
    {
        if(!$ok)throw new DomainException('FTD-weekbron of bevoegde scope niet volledig geverifieerd.');
    }

    private static function setting(string $name,int $min,int $max,bool $optional=false):?int
    {
        $raw=getenv($name);
        if($optional&&($raw===false||$raw===''))return null;
        self::need(is_string($raw)&&preg_match('/^(0|[1-9][0-9]{0,8})$/D',$raw)===1);
        $value=(int)$raw;self::need($value>=$min&&$value<=$max);return $value;
    }

    private static function outside(string $root,string $other):bool
    {
        return $root!==$other&&!str_starts_with($root,$other.DIRECTORY_SEPARATOR);
    }

    private static function privateRoot():string
    {
        $configured=getenv('OFFICE_TEST_FTD_IMPORT_ROOT');
        $root=is_string($configured)?realpath($configured):false;
        $web=realpath((string)($_SERVER['DOCUMENT_ROOT']??''));
        $release=realpath(dirname(__DIR__,3));
        self::need(is_string($root)&&is_dir($root)&&is_string($web)&&is_string($release)
            &&self::outside($root,$web)&&self::outside($root,$release)&&((int)fileperms($root)&0027)===0);
        return $root;
    }

    private static function privateJson(string $root,string $name,int $max):string
    {
        $path=$root.'/'.$name;
        clearstatcache(true,$path);$before=lstat($path);
        self::need(is_array($before)&&($before['mode']&0170000)===0100000
            &&($before['mode']&0027)===0&&$before['size']<=$max);
        $handle=fopen($path,'rb');self::need(is_resource($handle));
        try{
            $actual=fstat($handle);
            self::need(is_array($actual)&&($actual['mode']&0170000)===0100000
                &&($actual['mode']&0027)===0&&$actual['dev']===$before['dev']
                &&$actual['ino']===$before['ino']&&$actual['size']<=$max);
            $json=stream_get_contents($handle,$max+1);
            $after=fstat($handle);
            self::need(is_string($json)&&strlen($json)<=$max&&is_array($after)
                &&$after['size']===$actual['size']&&$after['mtime']===$actual['mtime']
                &&strlen($json)===$actual['size']);
            return $json;
        }finally{fclose($handle);}
    }

    public static function inventoryFresh(string $stamp,int $now,int $maxAge):bool
    {
        if($now<=0||$maxAge<=0||!preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.(\d{1,6}))?\+00:00$/D',$stamp,$m))return false;
        $normal=$m[1].'.'.str_pad($m[2]??'',6,'0').'+00:00';
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP',$normal);
        return $parsed!==false&&$parsed->format('Y-m-d\TH:i:s.uP')===$normal
            &&$parsed->getTimestamp()<=$now&&$now-$parsed->getTimestamp()<=$maxAge;
    }

    /** All source scope must be managed and visible to the authenticated actor.
     * Partial permissions never yield a partial "green" comparison.
     * $nativeEvidence comes from the existing authorized week snapshot, not HTTP input.
     */
    public static function read(PDO $db,string $actor,array $visibleProjectIds,int $year,int $week,
        array $nativeEvidence,int $now):?array
    {
        if(!OfficeMount::isTest()||getenv('OFFICE_TEST_FTD_WEEK_READ_ENABLED')!=='enabled')return null;
        if(!(new OfficeTestSiteAdministratorAccess($db))->isAuthorized($actor,true))return null;
        self::need(preg_match('/^[1-9][0-9]*$/D',$actor)===1&&(string)(int)$actor===$actor
            &&$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            &&$db->getAttribute(PDO::ATTR_ERRMODE)===PDO::ERRMODE_EXCEPTION&&!$db->inTransaction()
            &&OfficeFtdProjectTransfer::allowsRuntimeDatabase($db->query('SELECT DATABASE()')->fetchColumn())
            &&getenv('OFFICE_TEST_FTD_PROJECT_MAPPING_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_TEST_FTD_PERSON_LINK_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_TEST_FTD_SNAPSHOT_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')==='enabled');
        $operator=(int)$actor;
        $maxAge=self::setting('OFFICE_TEST_FTD_WEEK_MAX_AGE_SECONDS',1,604800);
        $tolerance=self::setting('OFFICE_TEST_FTD_WEEK_TOLERANCE_SECONDS',0,86400,true);
        $instance=getenv('OFFICE_TEST_FTD_SOURCE_INSTANCE');
        self::need(is_string($instance)&&preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D',$instance)===1);
        $root=self::privateRoot();
        $raw=json_decode(self::privateJson($root,'ftd-hours-scope.json',262144),true,32,JSON_THROW_ON_ERROR);
        self::need(is_array($raw));
        $scope=OfficeFtdHoursSnapshot::validatedScope($raw);
        self::need($scope['source_instance']===$instance&&[$year,$week]>=$scope['first_week']&&[$year,$week]<=$scope['last_week']);
        $projectJson=self::privateJson($root,'ftd-projects.json',8388608);
        $personJson=self::privateJson($root,'ftd-people.json',8388608);

        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute(['ftd-project-links-20261212-v1']);$registered=$q->fetchColumn();
        $checksum=hash_file('sha256',dirname(__DIR__,2).'/schema/office-ftd-project-links.sql');
        self::need(is_string($registered)&&is_string($checksum)&&hash_equals($registered,$checksum));
        $preview=(new OfficeFtdProjectTransfer($db))->preview($operator,$projectJson,$instance);
        self::need(self::inventoryFresh($preview['exported_at'],$now,$maxAge));
        $projects=[];$pairs=[];$bySource=[];
        foreach($preview['projects'] as $row)$bySource[$row['source_id'].':'.$row['source_generation']]=$row;
        $access=new OfficeNativeProjectAccess($db);
        foreach($scope['works'] as [$id,$generation]){
            $row=$bySource[$id.':'.$generation]??null;
            self::need(is_array($row)&&$row['state']==='linked'&&$row['archived']===false);
            $p=$row['office_project']['id']??null;
            self::need(is_int($p)&&$p>0&&in_array($p,$visibleProjectIds,true)&&!isset($pairs[$p])&&$access->canManage($operator,$p));
            $projects[]=['source_instance'=>$instance,'id'=>$id,'generation'=>$generation,'office_project_id'=>$p];
            $pairs[$p]=[];
        }

        $wanted=[];
        foreach($scope['people'] as [$id,$generation])$wanted[$id.':'.$generation]=true;
        $mapped=[];$targets=[];$personStore=new OfficeFtdPersonLinkStore($db);
        foreach(array_keys($pairs) as $p){
            foreach($personStore->activeMappingsForProject($operator,$p,$instance) as $link){
                $key=$link['id'].':'.$link['generation'];
                if(!isset($wanted[$key]))continue;
                self::need(!isset($mapped[$key])||$mapped[$key]===$link);
                $u=$link['office_person_id'];
                $mapped[$key]=$link;$targets[$u]=true;$pairs[$p][]=$u;
            }
        }
        self::need(count($mapped)===count($wanted)&&count($targets)===count($wanted));
        $ids=array_keys($targets);
        $q=$db->prepare('SELECT id,display_name,active FROM office_inzet_people WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
        $q->execute($ids);$people=$q->fetchAll(PDO::FETCH_ASSOC);
        self::need(count($people)===count($ids));
        foreach($people as &$person){
            self::need((string)$person['active']==='1');$person['id']=(int)$person['id'];$person['active']=true;
        }
        unset($person);
        $personPreview=OfficeFtdPersonImportPreview::inspect($personJson,$instance,$people,array_values($mapped),$now,$maxAge);
        self::need($personPreview['fresh']);
        $eligible=[];
        foreach($personPreview['people'] as $row){
            $key=$row['source_id'].':'.$row['source_generation'];
            if(isset($wanted[$key])&&$row['eligible_for_active_scope']===true
                &&($row['office_person']['id']??null)===$mapped[$key]['office_person_id'])$eligible[$key]=true;
        }
        self::need(count($eligible)===count($wanted));
        $snapshot=(new OfficeFtdHoursSnapshotStore($db))->current($scope,$year,$week,$projects,array_values($mapped),$now,$maxAge);

        // Recheck the authorized active mapping projection immediately before return.
        foreach($pairs as $p=>$expected){
            $current=[];
            foreach($personStore->activeMappingsForProject($operator,$p,$instance) as $link){
                $key=$link['id'].':'.$link['generation'];
                if(isset($wanted[$key])){
                    self::need($mapped[$key]===$link);$current[]=$link['office_person_id'];
                }
            }
            sort($expected,SORT_NUMERIC);sort($current,SORT_NUMERIC);self::need($current===$expected);
        }
        $scopedEvidence=array_intersect_key($nativeEvidence,$pairs);
        return OfficeFtdWeekComparison::project($snapshot,$scopedEvidence,$pairs,$year,$week,$now,$tolerance);
    }
}
