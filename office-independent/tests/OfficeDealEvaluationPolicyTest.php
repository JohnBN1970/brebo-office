<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Crm/OfficeDealEvaluationPolicy.php';
use Brebo\Office\Crm\OfficeDealEvaluationPolicy as Policy;
function check(bool $ok): void { if (!$ok) throw new RuntimeException('Evaluation assertion failed'); }
Policy::validateLoss('price',['price'],'');
Policy::validateLoss('price',['price','competition'],'');
foreach ([['',['price']],['unknown',['unknown','price']],['price',['competition']]] as [$primary,$reasons]) {
    $rejected=false;
    try { Policy::validateLoss($primary,$reasons,''); } catch (DomainException $e) { $rejected=true; }
    check($rejected);
}
check(Policy::awardReasons([],true,true)===['direct_award']);
check(Policy::awardReasons([],false,true)===['unknown']);
check(Policy::awardReasons([],true,false)===['unknown']);
check(Policy::awardReasons(['scope','commercial','scope'],true,true)===['scope','commercial']);
check(Policy::adjustedPrice(100000,'percentage',-500)===95000);
check(Policy::adjustedPrice(100000,'amount',-5000)===95000);
check(Policy::adjustedPrice(100000,'target',95000)===95000);
echo "DEAL_EVALUATION_POLICY=PASS\n";
