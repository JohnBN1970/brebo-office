<?php
declare(strict_types=1);

// Existing authenticated Calc workspace; read-only, no new endpoint.
if(!isset($recipeGroups,$actor,$draft,$workbenchUrl,$h,$method) || !is_array($recipeGroups)
    || $documentTakeoff===null||$materialSource===null||$catalog===null) return;
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcReviewedCuttingPreview.php';
use Brebo\Office\Calculation\OfficeCalcReviewedCuttingPreview as CuttingPreview;
$cutSelection=is_string($_GET['cut_recipe']??null)?$_GET['cut_recipe']:'';
$cutSearch=is_string($_GET['cut_q']??null)?mb_substr(trim($_GET['cut_q']),0,120):'';
$cutOptions=[];
foreach($recipeGroups as $group)foreach($group['lines'] as $line){
    $key=$group['instance_id'].':'.$line['key'];
    try{CuttingPreview::select($recipeGroups,$key);$cutOptions[$key]=$group['name'].' · '.$line['description'];}
    catch(DomainException){}
}
echo '<details class="calc-section" id="calc-cutting"'.($cutSelection!==''?' open':'').'><summary>Zaagvoorstel uit gecontroleerde maatvoering</summary><section class="panel">';
echo '<p>Vergelijk de voorbereide materiaalbehoefte met de bestaande begroting. Alleen een recht, volledig rechthoekig profiel met exacte zaagmaten gelijk aan de gecontroleerde breedte en hoogte wordt ondersteund. Hoeken, aansluitdetails, aangepaste maten en plaatmateriaal vragen een afzonderlijke beoordeelde stuklijst. Niets wordt opgeslagen of besteld.</p>';
if($cutOptions===[]){echo '<p class="muted">Nog geen passende materiaalregel: maak een gekoppeld recept op een beoordeeld bouwdeel met omtrek als meetbasis, factor 1 en een beoordeeld catalogusartikel.</p></section></details>';return;}
$cutUrl=$workbenchUrl.'#calc-cutting';
echo '<form method="get" action="'.$h($cutUrl).'" class="calc-recipe-fields"><input type="hidden" name="draft_id" value="'.$draft.'"><label>Materiaalregel<select name="cut_recipe" required><option value="">Kies een receptregel</option>';
foreach($cutOptions as $id=>$label)echo '<option value="'.$h($id).'"'.($id===$cutSelection?' selected':'').'>'.$h($label).'</option>';
echo '</select></label><label>Alternatieve artikelen zoeken<input name="cut_q" maxlength="120" value="'.$h($cutSearch).'" placeholder="Artikelcode, profiel of leverancier"></label><div><button type="submit">Bronnen laden</button></div></form>';
if($cutSelection!==''){
    try{
        $date=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
        $resolved=CuttingPreview::resolve($documentTakeoff,$materialSource,$actor,$draft,$recipeGroups,$cutSelection,$date);
        $anchor=$resolved['anchor'];$geometry=$resolved['geometry'];
        echo '<p><strong>'.$h($resolved['group']['name']).' · '.$h($resolved['line']['description']).'</strong> · '.$h($geometry['quantity']).' elementen, breedte '.$h($geometry['width_m']).' m, hoogte '.$h($geometry['height_m']).' m. Bouwdeelrevisie '.$h($geometry['element_revision']).'.</p>';
        echo '<p>Bron: <a href="'.$h($workbenchUrl.'?'.http_build_query(['draft_id'=>$draft,'takeoff_building_id'=>$resolved['source']['building_id'],'document_preview_id'=>$geometry['document_id']])).'" target="_blank" rel="noopener">Gecontroleerd document</a>'.($geometry['source_page']!==null?' · pagina '.(int)$geometry['source_page']:'').'.</p>';
        echo '<p>Vast referentieartikel: '.$h($anchor['supplier'].' · '.$anchor['article_code']).' · '.$h($anchor['profile_key']).' · '.$h($anchor['stock_length_mm']).' mm. Begrote materiaalprijs blijft ongewijzigd.</p>';
        $variants=[];
        if($cutSearch!=='')foreach(array_slice($catalog->search($cutSearch,null,$date,reviewedOnly:true),0,50) as $candidate){
            if((int)$candidate['supplier_article_id']===$anchor['supplier_article_id'])continue;
            try{
                $variant=$materialSource->chooseLinearStock((string)$actor,(int)$candidate['supplier_article_id'],(int)$candidate['price_id'],$date);
                if($variant['profile_key']===$anchor['profile_key'])$variants[$variant['supplier_article_id'].':'.$variant['price_id']]=$variant;
            }catch(DomainException){}
            if(count($variants)>=19)break;
        }
        $selected=$_GET['cut_variants']??[];
        $parameters=[];$names=['kerf_mm'=>'Zaagsnede (mm)','end_trim_mm'=>'Eindtrim per zijde (mm, inclusief zaagsnede)','min_reusable_mm'=>'Minimale bruikbare restlengte (mm)','max_handling_mm'=>'Maximale handelslengte voor verwerking (mm)'];
        $submitted=isset($_GET['cut_run']);
        $result=null;$cutError='';
        if($submitted){
            try{
                if(!is_array($selected)||!array_is_list($selected)||count($selected)>19)
                    throw new DomainException('Ongeldige materiaalkeuze.');
                foreach($selected as $id)if(!is_string($id)||!isset($variants[$id]))throw new DomainException('De gekozen materiaalvariant is niet meer beschikbaar. Laad de actuele bronnen opnieuw.');
                foreach($names as $key=>$label){
                    $value=$_GET[$key]??null;
                    if(!is_string($value)||preg_match('/^[0-9]{1,6}$/D',$value)!==1)throw new DomainException('Vul alle technische waarden in hele millimeters in.');
                    $parameters[$key]=(int)$value;
                }
                $result=CuttingPreview::propose($materialSource,$actor,$resolved,$selected,$parameters,$date,
                    is_string($_GET['cut_token']??null)?$_GET['cut_token']:'',($_GET['cut_confirm']??null)==='1');
            }catch(DomainException $error){$cutError=$error->getMessage();}
        }
        if($cutError!=='')echo '<p class="calc-alert" role="alert">'.$h($cutError).'</p>';
        echo '<form method="get" action="'.$h($cutUrl).'"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="cut_recipe" value="'.$h($cutSelection).'"><input type="hidden" name="cut_q" value="'.$h($cutSearch).'"><input type="hidden" name="cut_token" value="'.$h($resolved['token']).'"><input type="hidden" name="cut_run" value="1">';
        echo '<fieldset><legend>Technisch gelijkwaardige catalogusvarianten</legend><p class="muted">Het referentieartikel wordt altijd doorgerekend. Kies alleen daadwerkelijk uitwisselbare varianten.</p>';
        foreach($variants as $id=>$variant)echo '<label><input type="checkbox" name="cut_variants[]" value="'.$h($id).'"'.(is_array($selected)&&in_array($id,$selected,true)?' checked':'').'> '.$h($variant['supplier'].' · '.$variant['article_code'].' · '.$variant['stock_length_mm'].' mm · '.$variant['pack_size'].' per verpakking').'</label>';
        if($variants===[])echo '<p>Geen aanvullende passende varianten uit de zoekselectie.</p>';
        echo '</fieldset><div class="calc-recipe-fields">';
        foreach($names as $key=>$label)echo '<label>'.$h($label).'<input type="number" step="1" min="'.($key==='end_trim_mm'?0:1).'" max="'.($key==='kerf_mm'?100:($key==='end_trim_mm'?1000:100000)).'" name="'.$key.'" value="'.$h(is_string($_GET[$key]??null)?$_GET[$key]:'').'" required></label>';
        echo '</div><label><input type="checkbox" name="cut_confirm" value="1" required> Gecontroleerd: de rechte netto zaagmaten zijn exact de weergegeven breedte en hoogte (twee stukken van elke maat per element), zonder verstek, aanvullende bewerking of maatcorrectie. Gekozen profielen zijn technisch uitwisselbaar.</label><button type="submit">Zaagvoorstel berekenen</button></form>';
        if($result!==null){
            $plan=$result['cutting_plan'];$chosen=$plan['chosen'];$euro=static fn(string $cents):string=>bcdiv($cents,'100',2);
            echo '<h3>Voorbereid materiaalvoorstel · niet vrijgegeven</h3><p>Goedkoopste van de doorgerekende uniforme handelslengtepatronen; geen bewezen globaal optimum.</p>';
            echo '<p>Begroot materiaal: € '.$h($euro($result['budgeted_material_cents'])).' · voorbereide inkoop: € '.$h($euro($chosen['cost_cents'])).' · verschil: € '.$h($euro($result['prepared_difference_cents'])).'.</p>';
            echo '<div class="calc-scroll"><table><thead><tr><th>Artikel / prijsrevisie</th><th>Handelslengte</th><th>Te bestellen</th><th>Netto m</th><th>Bruto m</th><th>Afval m</th><th>Bruikbare rest m</th><th>Ongebruikte volle lengtes m</th><th>Inkoop excl. btw</th></tr></thead><tbody>';
            $byArticle=array_column($result['article_sources'],null,'supplier_article_id');
            foreach(array_merge([$chosen],$plan['alternatives']) as $index=>$candidate){
                $variant=$candidate['variant'];$source=$byArticle[$variant['supplier_article_id']];
                echo '<tr><td>'.($index===0?'<strong>Voorstel: </strong>':'').$h($source['supplier'].' · '.$source['article_code'].' · '.$variant['source_reference']).'</td><td>'.$h($variant['stock_length_mm']).' mm</td><td>'.$h($candidate['purchased_stock_count']).' st / '.$h($candidate['package_count']).' pakken</td>';
                foreach(['net_mm','gross_purchase_mm','waste_mm','reusable_rest_mm','unused_stock_mm'] as $field)echo '<td class="numeric">'.$h(bcdiv((string)$candidate[$field],'1000',3)).'</td>';
                echo '<td class="numeric">€ '.$h($euro($candidate['cost_cents'])).'</td></tr>';
            }
            echo '</tbody></table></div><p>Afval gekozen variant: zaagsneden '.$h($chosen['kerf_mm']).' mm, eindtrim '.$h($chosen['end_trim_mm']).' mm, onbruikbare rest '.$h($chosen['unusable_rest_mm']).' mm.</p>';
            foreach($plan['excluded'] as $entry)echo '<p class="muted">Niet passend: '.$h($byArticle[$entry['variant']['supplier_article_id']]['article_code']).' · '.($entry['reason']==='handling_limit'?'verwerkingslengte overschreden':'zaagstuk past niet').'.</p>';
            echo '<div class="calc-scroll"><table><thead><tr><th>Handelslengte nr.</th><th>Zaagvolgorde (netto mm)</th><th>Bruikbare rest mm</th><th>Onbruikbare rest mm</th></tr></thead><tbody>';
            foreach($chosen['sticks'] as $stick){
                $sequence=array_map(static fn(array $cut):string=>$cut['piece_id'].' '.$cut['number'].': '.$cut['length_mm'],$stick['cuts']);
                echo '<tr><td>'.$h($stick['number']).'</td><td>'.$h(implode(' · ',$sequence)).'</td><td>'.$h($stick['reusable_rest_mm']).'</td><td>'.$h($stick['unusable_rest_mm']).'</td></tr>';
            }
            echo '</tbody></table></div><p>De oorspronkelijke calculatie, normen, prijzen en werkbegroting zijn niet gewijzigd.</p>';
        }
    }catch(DomainException $error){echo '<p role="alert" class="calc-alert">'.$h($error->getMessage()).'</p>';}
    catch(Throwable){echo '<p role="alert" class="calc-alert">Zaagvoorstel niet beschikbaar. Controleer de huidige bron, catalogus en rechten.</p>';}
}
echo '</section></details>';
