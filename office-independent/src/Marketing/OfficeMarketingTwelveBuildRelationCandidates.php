<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

use PDO;
use PDOException;

/** An exact KvK match is a review suggestion, not a verified identity or new relation. */
final class OfficeMarketingTwelveBuildRelationCandidates
{
    private const MAX_VALUES = 300;
    public function __construct(private readonly PDO $db) {}

    /** Caller owns active CRM-reader and explicit Marketing-reader/schema checks. */
    public function forGroups(array $groups, bool $ready = false): array
    {
        $values=[];
        foreach (['recent','archive','history'] as $group) {
            foreach (array_slice($groups[$group] ?? [],0,100) as $row) {
                if (!is_array($row) || !is_string($row['external_id'] ?? null)) continue;
                $id='12build:'.$row['external_id'];
                $coc=$row['contractor_coc'] ?? null;
                $values[$id]=is_string($coc)&&preg_match('/^[0-9]{8}$/D',$coc)===1 ? $coc : null;
            }
        }
        $out=[];
        foreach ($values as $id=>$coc) $out[$id]=['state'=>$ready ? ($coc===null ? 'invalid_or_missing' : 'unavailable') : 'unavailable'];
        if (!$ready || count($values)>self::MAX_VALUES) return $out;
        $kvks=array_values(array_unique(array_filter($values,static fn($v)=>$v!==null),SORT_STRING));
        if ($kvks===[]) return $out;
        try {
            // Exact string comparison preserves leading zeros and excludes whitespace
            // aliases (including MySQL PAD SPACE). Group all statuses/kinds so a
            // duplicate or archived record cannot silently become a unique match.
            $driver=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if(!in_array($driver,['mysql','sqlite'],true)) return $out;
            $cast=$driver==='mysql'?'BINARY':'BLOB';
            $marks=implode(',',array_fill(0,count($kvks),'?'));
            $exact=implode(',',array_fill(0,count($kvks),'CAST(? AS '.$cast.')'));
            $statement=$this->db->prepare('SELECT chamber_of_commerce, COUNT(*) AS matches,
                MAX(id) AS relation_id, MAX(display_name) AS display_name, MAX(status) AS status,
                MAX(relation_kind) AS relation_kind FROM office_crm_relations
                WHERE chamber_of_commerce IN ('.$marks.') AND CAST(chamber_of_commerce AS '.$cast.') IN ('.$exact.')
                GROUP BY chamber_of_commerce');
            $statement->execute([...$kvks,...$kvks]);
            $matches=[];
            foreach($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $coc=(string)$row['chamber_of_commerce'];
                if(!in_array($coc,$kvks,true)) continue;
                if((int)$row['matches']!==1) {
                    $matches['kvk:'.$coc]=['state'=>'ambiguous'];
                    continue;
                }
                $id=filter_var($row['relation_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if($id===false || $row['status']!=='active' || !in_array($row['relation_kind'],['company','organization'],true)) {
                    $matches['kvk:'.$coc]=['state'=>'inactive_or_noncompany'];
                    continue;
                }
                $matches['kvk:'.$coc]=['state'=>'candidate','relation_id'=>$id,'display_name'=>(string)$row['display_name']];
            }
            foreach($values as $id=>$coc) if($coc!==null) $out[$id]=$matches['kvk:'.$coc]??['state'=>'not_found'];
        } catch(PDOException) {
            // Never substitute "no relation" when the schema/query is unavailable.
        }
        return $out;
    }
}
