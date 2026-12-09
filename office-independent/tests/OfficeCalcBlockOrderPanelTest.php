<?php
declare(strict_types=1);
$calcBlockOrder = ['can_move'=>true,'token'=>str_repeat('a',64),'version_id'=>1,
    'headings'=>[['id'=>2,'heading_code'=>'A','title'=>'Kozijnen','depth'=>1],['id'=>3,'heading_code'=>'B','title'=>'Glas','depth'=>1]],
    'blocks'=>[
        ['key'=>'recipe:frames','type'=>'recipe','label'=>'<script>bad()</script>','heading_id'=>2,'heading_ids'=>[2],'heading_conflict'=>false,'line_ids'=>['a','b'],'row_count'=>2],
        ['key'=>'line:normal','type'=>'line','label'=>'Losse regel','heading_id'=>2,'heading_ids'=>[2],'heading_conflict'=>false,'line_ids'=>['normal'],'row_count'=>1],
        ['key'=>'recipe:mixed','type'=>'recipe','label'=>'Verspreid recept','heading_id'=>null,'heading_ids'=>[2,3],'heading_conflict'=>true,'line_ids'=>['c','d'],'row_count'=>2],
    ]];
$workbenchUrl='/office-test/calculatie';$draft=1;$csrf='fixture';
ob_start(); require __DIR__.'/../public/office-calc-block-order-panel.php'; $html=ob_get_clean();
foreach (['id="calc-block-order"','data-block-key="recipe:frames"','data-block-list data-heading-id="3"','data-block-end data-heading-id="3"',
    'data-block-move-form','name="action" value="move_calc_block"','name="before_block_key"','name="expected_revision"','Recept · 2 subregels','Dit recept is over meerdere paragrafen verdeeld'] as $text)
    if (!str_contains($html,$text)) throw new RuntimeException('Block UI missing '.$text);
if (str_contains($html,'<script>') || !str_contains($html,'&lt;script&gt;bad()&lt;/script&gt;')) throw new RuntimeException('Block labels must be escaped');
if (substr_count($html,'data-block-move-form') !== 3 || str_contains($html,'data-block-key="line:a"')) throw new RuntimeException('One control per whole block, never a recipe subrow');
$calcBlockOrder['can_move']=false;
ob_start(); require __DIR__.'/../public/office-calc-block-order-panel.php'; $readonly=ob_get_clean();
if (str_contains($readonly,'data-block-move-form') || str_contains($readonly,'draggable="true"')) throw new RuntimeException('Locked version exposed movement controls');
echo "OFFICE_CALC_BLOCK_ORDER_PANEL_PASS\n";
