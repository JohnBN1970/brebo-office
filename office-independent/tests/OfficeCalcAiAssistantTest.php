<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcCrmDraftAccess.php';
require_once __DIR__.'/../src/Calculation/OfficeCalcAiAssistant.php';
use Brebo\Office\Calculation\OfficeCalcCrmDraftAccess;
use Brebo\Office\Calculation\OfficeCalcAiAssistant;
putenv('OFFICE_BASE_PATH=/office-test');
putenv('OFFICE_TEST_AI_PROPOSALS_ENABLED=enabled');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_calc_crm_drafts(id INTEGER,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER);
CREATE TABLE office_crm_opportunities(id INTEGER,revision INTEGER,stage TEXT,status TEXT);
CREATE TABLE office_operator_accounts(id INTEGER,active INTEGER);
INSERT INTO office_calc_crm_drafts VALUES(1,2,1,NULL);
INSERT INTO office_crm_opportunities VALUES(2,1,'proposal','open');
INSERT INTO office_operator_accounts VALUES(7,1),(8,1)");
$revision=1;
$calls=0;
$change=false;
$invalid=false;
$assistant=new OfficeCalcAiAssistant(new OfficeCalcCrmDraftAccess($db),
    static fn($db,$actor,$deal)=>$actor===7 && $deal===2,
    static function() use (&$revision){return ['revision'=>$revision,'lines'=>[['quantity'=>5]]];},
    static function() use (&$calls,&$revision,&$change,&$invalid){
        ++$calls;
        if($change) ++$revision;
        return ['text'=>'Concept','humanReviewRequired'=>!$invalid,'suggestedTools'=>[]];
    });
function check(bool $ok):void {if(!$ok) throw new RuntimeException('Assertion failed');}
function denied(callable $fn):void {try{$fn();}catch(DomainException $e){return;}throw new RuntimeException('Expected denial');}
foreach(['recipe','quantity','labor_norm','review'] as $mode){
    $r=$assistant->suggest(7,1,$mode,'Controleer');
    check($r['revision']===1 && $r['humanReviewRequired']===true && $r['mode']===$mode);
}
denied(fn()=>$assistant->suggest(8,1,'review','Controleer'));
denied(fn()=>$assistant->suggest(7,99,'review','Controleer'));
denied(fn()=>$assistant->suggest(7,1,'unknown','Controleer'));
check($calls===4);
$invalid=true;
denied(fn()=>$assistant->suggest(7,1,'review','Controleer'));
$invalid=false;$change=true;
denied(fn()=>$assistant->suggest(7,1,'review','Controleer'));
$change=false;
$db->exec("UPDATE office_crm_opportunities SET status='closed'");
denied(fn()=>$assistant->suggest(7,1,'review','Controleer'));
check($calls===6);
echo "Calculation AI assistant regression passed\n";
