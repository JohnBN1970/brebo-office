<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcCommercialRepository.php';
foreach(['OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED',
    'OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED','OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=enabled');
$check=static function(bool $truth,string $message):void{
    if(!$truth)throw new RuntimeException('CALC_MARGIN_PANEL: '.$message);
};
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$draft=12;$workbenchUrl='/office-test/calculatie';$csrf=str_repeat('a',64);
$expectedRevision=str_repeat('b',64);$canonicalTotal='1100.00';$actionError='';$conflict='';
$commercial=[
    'method'=>'single_margin','single_margin'=>'20.00',
    'defaults'=>['ak'=>'8.00','risk'=>'3.00','profit'=>'5.00'],
    'adjustment'=>'0.00',
    'recipes'=>['r1'=>[
        'id'=>'r1','name'=>'Kozijnen <script>','recipe_instance_id'=>'r1',
        'direct_cents'=>100000,'ak_cents'=>0,'risk_cents'=>0,'profit_cents'=>0,'margin_cents'=>10000,'sale_cents'=>110000,
        'inherited'=>['ak'=>true,'risk'=>true,'profit'=>true,'margin'=>false],
        'override_percentages'=>['ak'=>null,'risk'=>null,'profit'=>null,'margin'=>'10.00']]],
    'non_recipe_lines'=>[20=>[
        'id'=>'20','name'=>'Losse regel','recipe_instance_id'=>null,
        'direct_cents'=>10000,'ak_cents'=>0,'risk_cents'=>0,'profit_cents'=>0,'margin_cents'=>2000,'sale_cents'=>12000,
        'inherited'=>['ak'=>true,'risk'=>true,'profit'=>true,'margin'=>true],
        'override_percentages'=>['ak'=>null,'risk'=>null,'profit'=>null,'margin'=>null]]],
    'totals'=>['direct_cents'=>110000,'ak_cents'=>0,'risk_cents'=>0,'profit_cents'=>0,
        'margin_cents'=>12000,'sale_cents'=>122000,'commercial_adjustment_cents'=>0]
];
ob_start();require __DIR__.'/../public/office-calc-crm-commercial-panel.php';$html=ob_get_clean();
foreach(['name="method"','value="tail_costs"','value="single_margin"','name="margin"',
    'save_commercial_defaults','save_recipe_overrides','save_line_overrides',
    'calculation_line_id','data-calc-commercial-for="single_margin"',
    'data-calc-commercial-for="tail_costs"','Marge-opslag',
    '1.220,00','Centrale percentages'] as $token) {
    $check(str_contains($html,$token),'Missing selector or per-part setting '.$token);
}
$check(str_contains($html,'Kozijnen &lt;script&gt;')&&!str_contains($html,'Kozijnen <script>'),
    'Part labels must be HTML escaped');
$check(substr_count($html,'name="expected_revision"')===4 && substr_count($html,'name="csrf"')===4,
    'Central, recipe, loose-line and ordered-tail preview forms preserve revision and CSRF');
foreach(['preview_ordered_tail','tail_rows[0][label]','tail_command','+ Staartregel','Bereken proefprijs','De bestaande verkoopprijs verandert niet'] as $token)
    $check(str_contains($html,$token),'Missing ordered tail preview: '.$token);
$orderedTailRows=[['id'=>'s1','type'=>'fixed','label'=>'Proef <script>','amount'=>'25']];
$orderedTailPreview=['direct_cents'=>110000,'sale_cents'=>112500,'rows'=>[
    ['rule'=>['label'=>'Proef <script>'],'basis_cents'=>null,'delta_cents'=>2500,'running_cents'=>112500]]];
$_POST=['action'=>'preview_ordered_tail'];
ob_start();require __DIR__.'/../public/office-calc-crm-commercial-panel.php';$previewHtml=ob_get_clean();
$check(str_contains($previewHtml,'Proef &lt;script&gt;')&&!str_contains($previewHtml,'Proef <script>')
    &&str_contains($previewHtml,'1.125,00')&&str_contains($previewHtml,'niet opgeslagen.')
    &&str_contains($previewHtml,'1.220,00'),'Preview remains escaped, separate and non-binding');
$_POST=[];unset($orderedTailRows,$orderedTailPreview);
putenv('OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED=disabled');
$commercial['method']='tail_costs';
$commercial['recipes']['r1']['inherited']=['ak'=>true,'risk'=>true,'profit'=>true];
$commercial['recipes']['r1']['override_percentages']=['ak'=>null,'risk'=>null,'profit'=>null];
ob_start();require __DIR__.'/../public/office-calc-crm-commercial-panel.php';$old=ob_get_clean();
$check(!str_contains($old,'name="method"')&&!str_contains($old,'save_line_overrides')
    && str_contains($old,'save_recipe_overrides')&&str_contains($old,'wachten op'),
    'Old schema remains compatible and cannot expose unauthorized method or line writes');
echo "CALC_MARGIN_STAART_PANEL_RENDER=PASS\n";
