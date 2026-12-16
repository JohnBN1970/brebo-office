<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringReview.php';
require_once __DIR__.'/../src/Engineering/OfficeEngineeringMemoRenderer.php';
require_once __DIR__.'/../src/Engineering/OfficeEngineeringMemoMail.php';
use Brebo\Office\Engineering\OfficeEngineeringReview;
use Brebo\Office\Engineering\OfficeEngineeringMemoRenderer;
use Brebo\Office\Engineering\OfficeEngineeringMemoMail;

$memo=OfficeEngineeringReview::draft(['deal_id'=>10,'building_id'=>8],[
 ['discipline'=>'glas','question'=>'Is de scheiding EI30?','source_ref'=>'plan:A-02','building_part_id'=>'K-4'],
 ['discipline'=>'installaties','question'=>'Welke toevoercapaciteit?','source_ref'=>'ventilation:V2'],
]);
$text=OfficeEngineeringMemoRenderer::render($memo);
if (!str_contains($text,'EI30') || !str_contains($text,'ventilation:V2') || !str_contains($text,'geen technische vrijgave')) {
 throw new RuntimeException('Memo rendering lost evidence');
}
$memo=OfficeEngineeringReview::submitForReview($memo);
$memo=OfficeEngineeringReview::authorizeSending($memo,17,'review@example.test',hash('sha256',$text));
$dispatch=OfficeEngineeringMemoMail::prepare($memo,$text,'Engineeringvragen');
if ($dispatch['body']!==$text) throw new RuntimeException('Memo body changed');
echo "Engineering memo renderer and dispatch contracts PASS\n";
