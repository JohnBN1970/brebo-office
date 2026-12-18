<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/**
 * Read-only chronology for sources ALREADY confirmed to belong to one
 * canonical calculation. Dates order revisions; they never establish identity.
 * No storage, revision numbering, acceptance or active-version mutation.
 */
final class OfficeCalcExternalRevisionPlan
{
    private const LIMIT = 10000;
    private const ORIGINS = ['embedded_modified', 'provider_modified', 'filesystem_modified'];

    /** WpCalc v29 stores an unzoned wall-clock timestamp. The Dutch Office-test
     * pilot explicitly uses Europe/Amsterdam, never the server timezone.
     * Missing values permit the separately confirmed filesystem fallback;
     * invalid or ambiguous values do not. */
    public static function embeddedDutchModified(?string $modified, ?string $created=null): ?array
    {
        $missing=static fn(?string $v):bool=>in_array($v,[null,'','__OFFICE_NULL_REVIEW__'],true);
        if($missing($modified)) return null;
        $utc=new DateTimeZone('UTC');$zone=new DateTimeZone('Europe/Amsterdam');
        $convert=static function(string $value)use($utc,$zone):string {
            $naive=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s',$value,$utc);
            if(!$naive||$naive->format('Y-m-d\TH:i:s')!==$value||(int)$naive->format('Y')<1900)
                throw new DomainException('Ongeldige interne WpCalc-wijzigingsdatum.');
            $epoch=$naive->getTimestamp();$candidates=[];
            foreach($zone->getTransitions($epoch-172800,$epoch+172800) as $transition){
                $candidate=(new DateTimeImmutable('@'.($epoch-$transition['offset'])))->setTimezone($zone);
                if($candidate->format('Y-m-d\TH:i:s')===$value)$candidates[$candidate->getTimestamp()]=$candidate;
            }
            if(count($candidates)!==1)throw new DomainException('Interne WpCalc-tijd is dubbelzinnig of bestaat niet.');
            return reset($candidates)->setTimezone($utc)->format('Y-m-d\TH:i:s\Z');
        };
        $normalized=$convert($modified);
        if(!$missing($created)&&strlen($created)===19&&$convert($created)>$normalized)
            throw new DomainException('WpCalc-wijziging ligt vóór aanmaak.');
        return ['modified_at_utc'=>$normalized,'modified_origin'=>'embedded_modified'];
    }

    private static function read(array $record, int $calculationId, bool $persisted): array
    {
        $sha=$record['source_sha256']??null;
        $date=$record['modified_at_utc']??null;
        $origin=$record['modified_origin']??null;
        if (($record['calculation_id']??null)!==$calculationId
            || !is_string($sha) || !preg_match('/^[a-f0-9]{64}$/D',$sha)
            || !is_string($date) || !is_string($origin) || !in_array($origin,self::ORIGINS,true)
            || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?Z$/D',$date)) {
            throw new DomainException('Externe revisie-identiteit of wijzigingsdatum ongeldig.');
        }
        // Normalize only explicitly UTC evidence, not naive Access dates.
        $normalized=substr($date,0,19).'.'.str_pad(strlen($date)>20?substr($date,20,-1):'',6,'0').'Z';
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z',$normalized,new DateTimeZone('UTC'));
        if (!$parsed || $parsed->format('Y-m-d\TH:i:s.u\Z')!==$normalized || substr($normalized,0,4)==='0000') {
            throw new DomainException('Externe wijzigingsdatum niet geldig.');
        }
        $version=$record['version_id']??null;
        if ($persisted ? (!is_int($version)||$version<1) : array_key_exists('version_id',$record)) {
            throw new DomainException('Canonieke versie-identiteit ongeldig.');
        }
        return ['source_sha256'=>$sha,'modified_at_utc'=>$normalized,'modified_origin'=>$origin,'version_id'=>$version];
    }

    /**
     * $persisted: immutable source bindings of existing native versions.
     * $incoming: candidates with a verified series assignment and explicitly
     * resolved timestamp (including any fallback approval) supplied upstream.
     * A provider copy with the same bytes is not a new revision. A different
     * hash at the same time is ambiguous, not a basis for invented ordering.
     * The storage layer must recheck the complete history under its transaction.
     */
    public static function plan(int $calculationId,array $persisted,array $incoming): array
    {
        if ($calculationId<1 || !array_is_list($persisted) || !array_is_list($incoming)
            || count($persisted)+count($incoming)>self::LIMIT) {
            throw new DomainException('Externe revisiegrondslag ongeldig.');
        }
        $existing=[];$versionIds=[];$new=[];$issues=[];$duplicates=0;
        foreach ($persisted as $raw) {
            if (!is_array($raw)) throw new DomainException('Revisiegrondslag ongeldig.');
            $row=self::read($raw,$calculationId,true);
            $sha=$row['source_sha256'];$version=$row['version_id'];
            if (isset($existing[$sha])||isset($versionIds[$version])) {
                throw new DomainException('Dubbele bestaande revisiebinding.');
            }
            $existing[$sha]=$row;$versionIds[$version]=true;
        }
        foreach ($incoming as $raw) {
            if (!is_array($raw)) throw new DomainException('Revisiegrondslag ongeldig.');
            $row=self::read($raw,$calculationId,false);$sha=$row['source_sha256'];
            if (isset($existing[$sha])) {
                ++$duplicates;
                // Keep a stored timestamp immutable. Stronger conflicting
                // evidence requires review, not a silent historical rewrite.
                if ($row['modified_origin']==='embedded_modified' &&
                    $row['modified_at_utc']!==$existing[$sha]['modified_at_utc']) {
                    $issues['stored_date_conflict:'.$sha]=true;
                }
                continue;
            }
            $new[$sha][]=$row;
        }
        $candidate=[];
        foreach ($new as $sha=>$rows) {
            $duplicates+=count($rows)-1;
            $embedded=array_values(array_filter($rows,static fn($r)=>$r['modified_origin']==='embedded_modified'));
            $evidence=$embedded?:$rows;
            if (count(array_unique(array_column($evidence,'modified_at_utc')))!==1) {
                $issues['duplicate_date_conflict:'.$sha]=true;
                continue;
            }
            // Choose the strongest provenance among equivalent dates.
            usort($evidence,static fn($a,$b)=>array_search($a['modified_origin'],self::ORIGINS,true)<=>array_search($b['modified_origin'],self::ORIGINS,true));
            $candidate[$sha]=$evidence[0];
        }
        $all=array_merge($existing,$candidate);
        $dates=[];
        foreach ($all as $sha=>$row) {
            $date=$row['modified_at_utc'];
            if (isset($dates[$date])) $issues['same_time_different_source:'.$date]=true;
            $dates[$date]=$sha;
        }
        usort($all,static fn($a,$b)=>strcmp($a['modified_at_utc'],$b['modified_at_utc']));
        $latestExisting=null;
        foreach ($existing as $row) {
            if ($latestExisting===null||strcmp($row['modified_at_utc'],$latestExisting)>0) $latestExisting=$row['modified_at_utc'];
        }
        $chronology=[];$proposals=[];
        if (!$issues) {
            foreach ($all as $row) {
                $isNew=$row['version_id']===null;
                $row['action']=$isNew
                    ? ($latestExisting!==null&&strcmp($row['modified_at_utc'],$latestExisting)<0?'propose_historical_revision':'propose_new_revision')
                    : 'keep_existing_revision';
                $chronology[]=$row;
                if ($isNew) $proposals[]=$row;
            }
        }
        $issueKeys=array_keys($issues);sort($issueKeys,SORT_STRING);
        return ['status'=>$issues?'manual_review_required':'chronology_proposed',
            'calculation_id'=>$calculationId,'duplicate_source_count'=>$duplicates,
            'issues'=>$issueKeys,'chronology'=>$chronology,'proposals'=>$proposals,
            'latest_source_sha256'=>$chronology?$chronology[count($chronology)-1]['source_sha256']:null,
            'canonical_import_performed'=>false,'active_version_changed'=>false,'import_approved'=>false];
    }
}
