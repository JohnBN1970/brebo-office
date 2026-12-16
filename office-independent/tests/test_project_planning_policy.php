<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanningPolicy.php';
use Brebo\Office\Project\OfficeProjectPlanningPolicy as P;
$reject = static function(callable $fn): void {
    try { $fn(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Invalid planning accepted');
};
$activity = ['project_id'=>4,'wbs_node_id'=>1,'code'=>'MONTAGE','title'=>'Montage kozijnen',
    'starts_at'=>'2027-01-04 08:00:00','ends_at'=>'2027-01-05 16:00:00','planned_minutes'=>960];
P::assertActivity($activity);
$reject(static fn()=>P::assertActivity(array_merge($activity,['ends_at'=>'2027-01-03 16:00:00'])));
$reject(static fn()=>P::assertActivity(array_merge($activity,['wbs_node_id'=>0])));
$reject(static fn()=>P::assertActivity(array_merge($activity,['starts_at'=>null])));
P::assertAcyclic([[1,2],[2,3]]);
$reject(static fn()=>P::assertAcyclic([[1,2],[2,3],[3,1]]));
$reject(static fn()=>P::assertAcyclic([[1,1]]));
$reject(static fn()=>P::assertCanPublish(true,false,true,true));
$reject(static fn()=>P::assertCanPublish(false,true,true,true));
P::assertCanPublish(true,true,true,true);
echo "PROJECT_PLANNING_POLICY_OK\n";
