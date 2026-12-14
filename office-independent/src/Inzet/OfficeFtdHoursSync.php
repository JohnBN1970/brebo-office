<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

use DateTimeImmutable;
use DomainException;

require_once __DIR__.'/OfficeFtdHoursHttpClient.php';
require_once __DIR__.'/OfficeFtdHoursSnapshot.php';

/** Validates and compares complete source snapshots. A caller must persist the
 * accepted raw envelope and watermark atomically in its authorized private store.
 * No update, deletion or booking is carried out here; withdrawals are review cues.
 */
final class OfficeFtdHoursSync
{
    public static function refresh(array $scope,int $year,int $week,array $projects,array $people,
        int $maxAgeSeconds,?string $previousEnvelope=null):array
    {
        $raw=OfficeFtdHoursHttpClient::fetch($year,$week);
        return self::reconcile($raw,$previousEnvelope,$scope,$year,$week,$projects,$people,time(),$maxAgeSeconds);
    }

    private static function key(array $row):string
    {
        return $row['source_id'].':'.$row['source_generation'];
    }

    private static function sameCanonicalIdentity(array $old,array $new):bool
    {
        foreach(['source_id','source_generation','person_id','person_generation','project_id',
            'project_generation','work_date'] as $field) if($old[$field]!==$new[$field])return false;
        return true;
    }

    public static function reconcile(string $currentEnvelope,?string $previousEnvelope,array $scope,int $year,int $week,
        array $projects,array $people,int $now,int $maxAgeSeconds):array
    {
        $current=OfficeFtdHoursSnapshot::inspect($currentEnvelope,$scope,$year,$week,$projects,$people,$now,$maxAgeSeconds);
        if(!$current['fresh']||!$current['mapping_complete'])
            throw new DomainException('FTD-urenbron niet actueel of niet volledig gekoppeld.');
        $previous=$previousEnvelope===null?null:OfficeFtdHoursSnapshot::inspect(
            $previousEnvelope,$scope,$year,$week,$projects,$people,$now,$maxAgeSeconds);
        if($previous!==null) {
            if(!$previous['mapping_complete']||$current['scope_sha256']!==$previous['scope_sha256'])
                throw new DomainException('FTD-bronscope is gewijzigd; afzonderlijke herbeoordeling vereist.');
            $at=new DateTimeImmutable($current['snapshot_started_at']);
            $before=new DateTimeImmutable($previous['snapshot_started_at']);
            if($at<$before||($at==$before&&!hash_equals($previous['snapshot_sha256'],$current['snapshot_sha256'])))
                throw new DomainException('Verouderde of tegenstrijdige FTD-momentopname.');
        }
        $old=[];$oldIds=[];$oldNatural=[];$oldGenerations=[];
        foreach($previous['rows']??[] as $row){
            $old[self::key($row)]=$row;$oldIds[$row['source_id']]=$row;
            $oldGenerations[$row['source_generation']]=$row;
            $oldNatural[self::natural($row)]=$row;
        }
        $added=[];$changed=[];$withdrawn=[];$replacement=[];$unchanged=0;
        foreach($current['rows'] as $row) {
            $key=self::key($row);
            if(isset($oldGenerations[$row['source_generation']])
                &&!self::sameCanonicalIdentity($oldGenerations[$row['source_generation']],$row))
                throw new DomainException('Duurzame FTD-urengeneratie is tegenstrijdig.');
            if(isset($old[$key])) {
                $prior=$old[$key];unset($old[$key]);
                if(!self::sameCanonicalIdentity($prior,$row))
                    throw new DomainException('Duurzame FTD-urenidentiteit is gewijzigd.');
                if(hash_equals($prior['content_sha256'],$row['content_sha256'])){$unchanged++;continue;}
                $changed[]=['before'=>$prior,'after'=>$row,
                    'previously_invoiced'=>$prior['ftd_invoiced'],
                    'requires_review'=>true];
                continue;
            }
            $candidate=$oldIds[$row['source_id']]??$oldNatural[self::natural($row)]??null;
            if($candidate!==null) {
                $replacement[]=['before'=>$candidate,'after'=>$row,'requires_review'=>true];
            } else $added[]=$row;
        }
        foreach($old as $row)$withdrawn[]=['before'=>$row,'requires_review'=>true,
            'previously_invoiced'=>$row['ftd_invoiced']];
        return ['current'=>$current,'raw_envelope'=>$currentEnvelope,'previous_sha256'=>$previous['snapshot_sha256']??null,
            'unchanged'=>$unchanged,'added'=>$added,'changed'=>$changed,'withdrawal_candidates'=>$withdrawn,
            'replacement_candidates'=>$replacement,
            'replay'=>$previous!==null&&hash_equals($previous['snapshot_sha256'],$current['snapshot_sha256']),
            'financial_write_allowed'=>false,'withdrawal_write_allowed'=>false];
    }

    private static function natural(array $row):string
    {
        return $row['person_id'].':'.$row['person_generation'].':'.$row['project_id'].':'.$row['project_generation'].':'.$row['work_date'];
    }
}
