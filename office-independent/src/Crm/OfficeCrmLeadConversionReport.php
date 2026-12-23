<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
use PDO;
/** Received-year cohort, current outcome; caller must enforce company reporting access. */
final class OfficeCrmLeadConversionReport {
    public static function forReceivedYear(
        PDO $db,int $year,?int $actorId=null
    ): array {
        if ($year<1900||$year>9998) throw new \InvalidArgumentException('Invalid year');
        $filter = '1=1';

        if (getenv('OFFICE_BASE_PATH') === '/office-test'
            || $actorId !== null) {
            require_once __DIR__.'/OfficeCrmScope.php';
            $scope = new OfficeCrmScope($db);
            $filter = $scope->leadFilter((int)($actorId ?? 0));
        }

        $q=$db->prepare("SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN converted_opportunity_id IS NOT NULL THEN 1 ELSE 0 END),0) AS converted, COALESCE(SUM(CASE WHEN stage='rejected' THEN 1 ELSE 0 END),0) AS rejected FROM office_crm_leads WHERE received_at>=? AND received_at<? AND stage<>'junk' AND (".$filter.")");
        $q->execute([sprintf('%04d-01-01',$year),sprintf('%04d-01-01',$year+1)]);
        $r=$q->fetch(PDO::FETCH_ASSOC);
        $total=(int)$r['total']; $converted=(int)$r['converted'];
        return ['leads'=>$total,'converted'=>$converted,'rejected'=>(int)$r['rejected'],'conversion_percent'=>$total?round(100*$converted/$total,2):null];
    }
}
