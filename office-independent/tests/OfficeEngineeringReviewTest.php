<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringReview.php';
use Brebo\Office\Engineering\OfficeEngineeringReview;

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$memo = OfficeEngineeringReview::draft(['deal_id'=>42,'building_id'=>8], [
 ['discipline'=>'glas','question'=>'Welke brandklasse?','source_ref'=>'drawing:K14'],
 ['discipline'=>'constructie','question'=>'Welke bevestiging?','source_ref'=>'drawing:C02'],
]);
check(count($memo['questions'])===2,'disciplines');
check($memo['technical_approval']===false,'no technical approval');
$memo = OfficeEngineeringReview::submitForReview($memo);
$hash = hash('sha256','immutable memo');
try {
 OfficeEngineeringReview::authorizeSending($memo, 7, 'engineer@example.test', $hash, '7');
 throw new RuntimeException('self authorization accepted');
} catch (RuntimeException $e) {
 check($e->getMessage()==='Vierogencontrole: opsteller mag eigen memo niet autoriseren','self authorization blocked');
}
$memo = OfficeEngineeringReview::authorizeSending($memo, 7, 'engineer@example.test', $hash, 'operator-8');
try {
 OfficeEngineeringReview::recordDelivery($memo, hash('sha256','other'), 'mail:1');
 throw new RuntimeException('wrong hash accepted');
} catch (RuntimeException $e) {
 check($e->getMessage()==='Verzending vereist exact geautoriseerd document en verzendbewijs','wrong hash blocked');
}
$memo = OfficeEngineeringReview::recordDelivery($memo,$hash,'mail:1');
$memo = OfficeEngineeringReview::recordAnswer($memo,0,'EI30 volgens detail','reply:1');
check($memo['questions'][0]['status']==='answered_pending_review','answer review');
check($memo['technical_approval']===false,'no automatic technical approval');
echo "Engineering memo contract PASS\n";
