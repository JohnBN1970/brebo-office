<?php
declare(strict_types=1);
$assert=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$render=static function(array $editor,?array $choices,int $element=19,array $post=[]):array{
    $recipeEditor=$editor;$recipeDwellingChoices=$choices;$selectedElement=$element;$recipeDwellingError='';
    $recipeEscape=static fn(mixed $value):string=>htmlspecialchars(is_scalar($value)?(string)$value:'',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $_POST=$post;ob_start();require __DIR__.'/../public/office-calc-dwelling-panel.php';$html=ob_get_clean();
    return [$html,$recipeDwellingCanComplete];
};
$editor=['recipe_name'=>'Behoud mijn invoer','lines'=>[['key'=>'labor','description'=>'Montage','unit'=>'uur']]];
[$html]=$render($editor,null);
$assert(str_contains($html,'review_recipe_dwellings')&&str_contains($html,'data-dwelling-mode')&&!str_contains($html,'Geen passende woningen'),'Missing source must offer explicit load, not invent zero homes');
$choices=['source_hash'=>str_repeat('b',64),'dwellings'=>[['id'=>7001,'code'=>'A <1>','revision'=>str_repeat('c',64)],['id'=>7002,'code'=>'A02','revision'=>str_repeat('d',64)]]];
$editor['dwelling_application']=['mode'=>'selection','element_id'=>19,'source_hash'=>str_repeat('a',64),'quantity_per_dwelling'=>'2','objects'=>[
    7001=>['selected'=>'1','quantity'=>'0','line_quantities'=>['labor'=>'0'],'reason'=>'<script>geen script</script>'],
    7003=>['selected'=>'1','quantity'=>'','dwelling_code'=>'Oude woning','reason'=>'Behouden'],
]];
[$html,$complete]=$render($editor,$choices);
$assert($complete&&str_contains($html,'review_current_source')&&str_contains($html,'review_source_hash'),'Changed source must require explicit review');
$assert(str_contains($html,'A &lt;1&gt;')&&!str_contains($html,'<script>'),'Native codes and exceptions must be escaped');
$assert(str_contains($html,'[7001][quantity]" value="0"')&&str_contains($html,'[7001][line_quantities][labor]" value="0"'),'Zero inputs must survive failed submission');
$assert(str_contains($html,'Niet meer actief in dit woningtype')&&str_contains($html,'[7003][selected]" value="1" checked'),'Unavailable selected dwelling must remain visible for explicit removal');
$assert(!str_contains($html,'onclick=')&&!str_contains($html,'<script'),'Partial must obey existing external-script policy');
[$loaded]=$render($editor,$choices,19,['action'=>'review_recipe_dwellings']);
$assert(!str_contains($loaded,'name="dwelling_application[review_current_source]"')&&str_contains($loaded,'[source_hash]" value="'.str_repeat('b',64).'"'),'Explicit load must bind the current fingerprint');
[$changed]=$render($editor,$choices,20,['action'=>'review_recipe_dwellings']);
$assert(str_contains($changed,'Nieuw bouwdeel geladen')&&!str_contains($changed,'[7001][quantity]" value="0"')&&!str_contains($changed,'[7003][selected]'),'Changing source must clear prior source selections after explicit reload');
$many=$choices;$many['dwellings']=[];for($i=1;$i<=200;$i++)$many['dwellings'][]=['id'=>$i,'code'=>'A'.str_pad((string)$i,3,'0',STR_PAD_LEFT),'revision'=>str_repeat('c',64)];
$wide=$editor;$wide['lines']=[];for($i=1;$i<=40;$i++)$wide['lines'][]=['key'=>'line'.$i,'description'=>'Regel '.$i,'unit'=>'st'];
$wide['dwelling_application']['objects']=[];$wide['dwelling_application']['source_hash']=$many['source_hash'];
[$limited]=$render($wide,$many);
$assert(substr_count($limited,'data-dwelling-row')<=100&&str_contains($limited,'Niet alle beschikbare codes'),'Large type/recipe combinations must not render a 40-by-all-homes input matrix');
$wide['dwelling_application']['objects']=[];for($i=1;$i<=150;$i++)$wide['dwelling_application']['objects'][$i]=['selected'=>'1'];
[$blocked,$complete]=$render($wide,$many);
$assert(!$complete&&str_contains($blocked,'geen gedeeltelijke selectie opgeslagen'),'Too many selected inputs must fail closed instead of silently truncating');
echo "OFFICE_CALC_DWELLING_PANEL_PASS\n";
