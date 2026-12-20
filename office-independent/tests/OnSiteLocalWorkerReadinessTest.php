<?php
declare(strict_types=1);

use Brebo\Office\Inzet\OnSiteAutomaticLanguage;
require_once __DIR__.'/../src/Inzet/OnSiteAutomaticLanguage.php';
function requireCondition(bool $condition,string $message): void {
    if(!$condition)throw new RuntimeException($message);
}
foreach([false,true] as $automatic){
    foreach([false,true] as $translation){
        foreach(['disabled','transport_not_configured','socket_unavailable','configured'] as $speech){
            $ready=OnSiteAutomaticLanguage::localWorkerCanClaim($automatic,$translation,$speech);
            requireCondition($ready===($automatic&&$translation&&$speech==='configured'),'combined readiness mismatch');
        }
    }
}
$worker=file_get_contents(__DIR__.'/../bin/office-onsite-language-worker.php');
$beforeDb=strpos($worker,'||!$localReady()');
$db=strpos($worker,'$db=new PDO');
$beforeClaim=strpos($worker,'if(!$localReady())throw');
$claim=strpos($worker,'->work(null,$provider');
requireCondition($beforeDb!==false&&$db!==false&&$beforeDb<$db,'readiness must precede DB access');
requireCondition($beforeClaim!==false&&$claim!==false&&$beforeClaim<$claim,'readiness must precede queue claim');
requireCondition(!str_contains($worker,"'review_reasons'=>['local_translation_not_ready']"),'disabled translation must not finalize a pending job');
requireCondition(!str_contains($worker,"'review_reasons'=>['local_speech_not_ready']"),'disabled speech must not finalize a pending job');
echo "ONSITE_LOCAL_WORKER_READINESS=PASS\n";
