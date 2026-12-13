<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

use Brebo\Office\Project\OfficeFtdProjectImportPreview;
use DateTimeImmutable;
use DomainException;

require_once __DIR__.'/OfficeInzetIdentityMappingGuard.php';
require_once dirname(__DIR__).'/Project/OfficeFtdProjectImportPreview.php';

/** Read-only personnel reconciliation, never creates a person or grants access.
 * The caller supplies only Office people authorized for this review.
 */
final class OfficeFtdPersonImportPreview
{
    private static function need(bool $ok): void
    {
        if (!$ok) throw new DomainException('Ongeldige of onvolledige FTD-medewerkersinventaris.');
    }
    private static function positive(mixed $v): bool { return is_int($v)&&$v>0; }
    private static function name(mixed $v): bool
    {
        return is_string($v)&&trim($v)!==''&&strlen($v)<=500&&!str_contains($v,"\0");
    }
    private static function fold(string $v): string
    {
        return function_exists('mb_strtolower')?mb_strtolower(trim($v),'UTF-8'):strtolower(trim($v));
    }
    private static function keys(array $v,array $keys): bool
    {
        $actual=array_keys($v);sort($actual);sort($keys);return $actual===$keys;
    }
    /**
     * @param list<array{id:int,display_name:string,active:bool}> $authorizedPeople
     * @param list<array{source_instance:string,id:int,generation:int,office_person_id:int}> $verifiedMappings
     */
    public static function inspect(string $json,string $expectedInstance,array $authorizedPeople,array $verifiedMappings,
        int $now,int $maxAgeSeconds): array
    {
        self::need(strlen($json)<=8*1024*1024&&is_string($expectedInstance)
            &&preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D',$expectedInstance)===1
            &&$now>0&&$maxAgeSeconds>0&&count($authorizedPeople)<=10000&&count($verifiedMappings)<=10000);
        $export=json_decode($json,true,32,JSON_THROW_ON_ERROR);
        self::need(is_array($export)&&self::keys($export,['schema','source_instance','exported_at','person_count','people'])
            &&$export['schema']==='ftd-person-export/v1'&&$export['source_instance']===$expectedInstance
            &&is_array($export['people'])&&array_is_list($export['people'])&&count($export['people'])<=10000
            &&$export['person_count']===count($export['people']));
        $stamp=$export['exported_at'];
        self::need(is_string($stamp)&&preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.(\d{1,6}))?\+00:00$/D',$stamp,$sm)===1);
        $normal=$sm[1].'.'.str_pad($sm[2]??'',6,'0').'+00:00';
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP',$normal);
        self::need($parsed!==false&&$parsed->format('Y-m-d\TH:i:s.uP')===$normal&&$parsed->getTimestamp()<=$now);
        $fresh=$now-$parsed->getTimestamp()<=$maxAgeSeconds;
        $targets=[];$labels=[];
        foreach($authorizedPeople as $target) {
            self::need(is_array($target)&&self::positive($target['id']??null)&&!isset($targets[$target['id']])
                &&self::name($target['display_name']??null)&&is_bool($target['active']??null));
            $id=$target['id'];
            $targets[$id]=['id'=>$id,'display_name'=>$target['display_name'],'active'=>$target['active']];
            $labels[self::fold($target['display_name'])][]=$id;
        }
        $mapRows=[];$prior=[];$taken=[];
        foreach($verifiedMappings as $mapping) {
            self::need(is_array($mapping)&&($mapping['source_instance']??null)===$expectedInstance
                &&self::positive($mapping['id']??null)&&self::positive($mapping['generation']??null)
                &&self::positive($mapping['office_person_id']??null));
            $key=OfficeFtdProjectImportPreview::sourceKey($expectedInstance,$mapping['id'],$mapping['generation']);
            $mapRows[]=['source_system'=>'ftd','source_person_id'=>$key,'office_person_id'=>$mapping['office_person_id']];
            $prior[$mapping['id']][$mapping['generation']]=true;
            $taken[$mapping['office_person_id']]=true;
        }
        $verified=OfficeInzetIdentityMappingGuard::validate($mapRows);
        $seen=[];$generations=[];$rows=[];$counts=[];
        foreach($export['people'] as $row) {
            self::need(is_array($row)&&self::keys($row,['id','generation','name','archived'])
                &&self::positive($row['id'])&&self::positive($row['generation'])
                &&!isset($seen[$row['id']])&&!isset($generations[$row['generation']])
                &&self::name($row['name'])&&is_bool($row['archived']));
            $id=$row['id'];$gen=$row['generation'];
            $seen[$id]=$generations[$gen]=true;
            $key=OfficeFtdProjectImportPreview::sourceKey($expectedInstance,$id,$gen);
            $verifiedId=$verified["ftd\0".$key]??null;
            $target=null;$candidates=[];
            if($verifiedId!==null) {
                $target=$targets[$verifiedId]??null;
                $state=$target===null?'mapping_target_unavailable':
                    ($row['archived']||!$target['active']?'linked_historical':'linked');
            } else {
                foreach($labels[self::fold($row['name'])]??[] as $candidate) {
                    if(!isset($taken[$candidate])) $candidates[]=$targets[$candidate];
                }
                $state=isset($prior[$id])?'identity_reused_review':
                    ($row['archived']?'historical_review':($candidates!==[]?'candidate_review':'missing_mapping_review'));
            }
            $counts[$state]=($counts[$state]??0)+1;
            $rows[]=['source_instance'=>$expectedInstance,'source_id'=>$id,'source_generation'=>$gen,
                'source_person_key'=>$key,'name'=>$row['name'],'archived'=>$row['archived'],
                'office_person'=>$target,'state'=>$state,'candidates'=>$candidates,
                'eligible_for_active_scope'=>$fresh&&$state==='linked'];
        }
        return ['schema'=>$export['schema'],'source_instance'=>$expectedInstance,'exported_at'=>$stamp,
            'source_sha256'=>hash('sha256',$json),'fresh'=>$fresh,'person_count'=>count($rows),
            'counts'=>$counts,'people'=>$rows,'write_allowed'=>false];
    }
}
