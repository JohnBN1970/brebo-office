<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

use PDO;
use PDOException;

/**
 * Read-only measurement of explicitly assigned canonical intake campaign IDs.
 * Dates use the same stored-date convention as the existing intake cohort.
 * No inferred name matches, no writes, and no fabricated cost or revenue.
 */
final class OfficeMarketingAnnualPlanResults
{
    public function __construct(private readonly PDO $db) {}

    /** Caller authorizes the exact approved plan and supplies schema readiness. */
    public function measure(array $plan,bool $ready,bool $dealsReady): array
    {
        require_once __DIR__.'/OfficeMarketingAnnualPlan.php';
        $campaigns=OfficeMarketingAnnualPlan::summary(OfficeMarketingAnnualPlan::normalize($plan))['campaigns'];
        $results=[]; $clauses=[]; $params=[];
        foreach($campaigns as $row) {
            $id=$row['campaign_id'];
            if($id===null) continue;
            $results[$id]=['available'=>false,'requests'=>null,'leads'=>null,'deals'=>null,'won'=>null];
            $end=(new \DateTimeImmutable($row['end'],new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
            $clauses[]='(a.campaign_id=? AND r.received_at>=? AND r.received_at<?)';
            array_push($params,$id,$row['start'],$end);
        }
        if(!$ready || $clauses===[]) return $results;
        if($dealsReady) {
            try { $this->db->query('SELECT id,stage,status FROM office_crm_opportunities WHERE 1=0'); }
            catch(PDOException) { $dealsReady=false; }
        }
        $eligible="l.id IS NOT NULL AND COALESCE(l.stage,'') <> 'junk'";
        $sql='SELECT a.campaign_id,COUNT(DISTINCT r.id) AS requests,'
            .'COUNT(DISTINCT CASE WHEN '.$eligible.' THEN l.id END) AS leads,'
            .($dealsReady
                ? 'COUNT(DISTINCT CASE WHEN '.$eligible.' THEN o.id END) AS deals,'
                    ."COUNT(DISTINCT CASE WHEN ".$eligible." AND o.stage='won' AND o.status IN ('closed','won') THEN o.id END) AS won"
                : 'NULL AS deals,NULL AS won')
            .' FROM office_intake_attribution a JOIN office_intake_requests r ON r.id=a.request_id'
            .' LEFT JOIN office_intake_lead_links k ON k.intake_id=r.id AND k.lead_id>0'
            ." AND TRIM(k.verified_by)<>'' AND k.verified_at IS NOT NULL"
            .' LEFT JOIN office_crm_leads l ON l.id=k.lead_id AND l.id>0'
            .($dealsReady?' LEFT JOIN office_crm_opportunities o ON o.id=l.converted_opportunity_id AND o.id>0':'')
            .' WHERE '.implode(' OR ',$clauses).' GROUP BY a.campaign_id';
        try {
            $q=$this->db->prepare($sql);
            $q->execute($params);
            $known=$q->fetchAll(PDO::FETCH_ASSOC);
        } catch(PDOException) { return $results; }
        foreach($results as $id=>$_) $results[$id]=['available'=>true,'requests'=>0,'leads'=>0,'deals'=>$dealsReady?0:null,'won'=>$dealsReady?0:null];
        foreach($known as $row) {
            $id=(int)$row['campaign_id'];
            if(!isset($results[$id])) continue;
            $results[$id]=['available'=>true,'requests'=>(int)$row['requests'],'leads'=>(int)$row['leads'],
                'deals'=>$row['deals']===null?null:(int)$row['deals'],'won'=>$row['won']===null?null:(int)$row['won']];
        }
        return $results;
    }
}
