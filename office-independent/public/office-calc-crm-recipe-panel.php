<?php
declare(strict_types=1);
// Rendered only inside the authenticated workbench. This file is not a route.
if (!isset($repo,$draft,$actor,$rights,$h,$csrf,$expectedRevision,$workbenchUrl)) return;
if (!$repo::recipesAvailable()) {
    echo '<section id="calc-recipes" class="panel"><h2>Receptenbibliotheek</h2><p class="calc-alert" role="status">De calculatiesamenwerking is nog niet vrijgegeven. Standaardrecepten blijven beschikbaar zodra de bestaande calculatierechten en revisiecontrole actief zijn.</p></section>';
    return;
}
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcStandardRecipeCatalog.php';
$standardRecipeTemplates=\Brebo\Office\Calculation\OfficeCalcStandardRecipeCatalog::all();
$recipeText=static fn(mixed $value):string=>is_scalar($value)?(string)$value:'';
$recipeEscape=static fn(mixed $value):string=>$h($recipeText($value));
$recipeBasisLabels=['source'=>'Bouwdeelhoeveelheid','item'=>'Aantal elementen','perimeter_m'=>'Totale omtrek (m)','area_m2'=>'Totale oppervlakte (m²)','line'=>'Benodigde hoeveelheid van andere regel'];
$recipeElements=[];
foreach($buildingElements as $entries)foreach($entries as $entry)$recipeElements[(int)$entry['id']]=$entry;
$requestedRecipe=is_string($_GET['recipe_id']??null)?$_GET['recipe_id']:'';
$recipeEditor=null;$recipeEditingGroup=null;
foreach($recipeGroups as $group)if($group['instance_id']===$requestedRecipe){
    if(isset($group['glass_origin']))break;
    $recipeEditingGroup=$group;$recipeEditor=$group['input'];
    if(is_array($group['template_origin']??null))$recipeEditor['template_code']=$group['template_origin']['code'];
}
$recipeSubmitted=(($_POST['action']??'')==='save_building_recipe'&&($actionError!==''||$conflict!==''))
    ||in_array($_POST['action']??'',['review_recipe_dwellings','review_recipe_geometry'],true);
if($recipeSubmitted)$recipeEditor=$_POST;
$libraryCandidate=null;$libraryError='';$libraryRequested=isset($_GET['library_recipe'])||($recipeSubmitted&&isset($_POST['library_origin']));
if($libraryRequested){
    try{
        require_once dirname(__DIR__).'/src/Calculation/OfficeCalcApprovedRecipeLibrary.php';
        $point=$comparison['from']??[];
        $id=$recipeSubmitted?($_POST['library_origin']['instance_id']??null):($_GET['library_recipe']??null);
        if(!is_string($id))throw new DomainException('Kies een geldig bibliotheekrecept.');
        $libraryCandidate=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::select($point,$id);
        if($recipeSubmitted){
            $origin=$_POST['library_origin'];
            if(!is_array($origin)||($origin['selector']??null)!==$libraryCandidate['reference_selector']
                ||($origin['recipe_hash']??null)!==$libraryCandidate['recipe_snapshot_hash']
                ||($origin['source_hash']??null)!==$libraryCandidate['reference_source_hash'])
                throw new DomainException('De gekozen receptbron kan niet opnieuw worden gecontroleerd.');
        }else{
            if($requestedRecipe!=='new')throw new DomainException('Gebruik een nieuw recept voor overname.');
            $recipeEditor=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::editorInput($libraryCandidate);
        }
    }catch(DomainException $error){$libraryError=$error->getMessage();$recipeEditor=null;$libraryCandidate=null;}
}
$historicalBatch = null;
$historicalProposal = null;
$historicalError = '';
$historicalRequested = isset($_GET['historical_recipe']) || ($recipeSubmitted && isset($_POST['historical_origin']));
try {
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcHistoricalRecipeProposals.php';
    $historicalBatch = \Brebo\Office\Calculation\OfficeCalcHistoricalRecipeProposals::forDraft($actor, $draft, $collaboration ?? null);
    if ($historicalRequested) {
        $id = $recipeSubmitted ? ($_POST['historical_origin']['proposal_id'] ?? null) : ($_GET['historical_recipe'] ?? null);
        $historicalProposal = is_string($id) ? ($historicalBatch['proposals'][$id] ?? null) : null;
        if ($historicalProposal === null || $libraryRequested || (!$recipeSubmitted && $requestedRecipe !== 'new')) {
            throw new DomainException('Historisch receptvoorstel niet beschikbaar voor deze calculatie.');
        }
        if ($recipeSubmitted && (!is_string($_POST['historical_origin']['batch_sha256'] ?? null)
            || !hash_equals($historicalBatch['sha256'], $_POST['historical_origin']['batch_sha256']))) {
            throw new DomainException('De historische receptbron is gewijzigd. Open het voorstel opnieuw.');
        }
        foreach ($recipeGroups as $group) {
            if ($group['instance_id'] === $historicalProposal['instance']) {
                throw new DomainException('Dit voorstel is al verwerkt. Bewerk het bestaande recept.');
            }
        }
        if (!$recipeSubmitted) {
            $historicalName = mb_substr($historicalProposal['name'], 0, 160);
            $recipeEditor = [
                'recipe_instance_id' => $historicalProposal['instance'],
                'recipe_name' => $historicalName,
                'recipe_quantity' => '',
                'lines' => [['key' => 'werk', 'description' => '', 'unit' => '', 'basis' => 'source', 'factor' => '', 'unit_cost' => '']],
            ];
        }
    }
} catch (DomainException $error) {
    $historicalError = $error->getMessage();
    if ($historicalRequested) {
        $recipeEditor = null;
        $historicalProposal = null;
    }
}
$requestedTemplate=is_string($_GET['template_code']??null)?trim($_GET['template_code']):'';
if($requestedRecipe==='new'&&$recipeEditor===null&&!$libraryRequested&&!$historicalRequested&&$requestedTemplate!==''){
    try{$recipeEditor=\Brebo\Office\Calculation\OfficeCalcStandardRecipeCatalog::editorInput($requestedTemplate);}
    catch(DomainException $error){$libraryError=$error->getMessage();}
}
if($requestedRecipe==='new'&&$recipeEditor===null&&!$libraryRequested&&!$historicalRequested&&$requestedTemplate===''&&$recipeElements!==[]){
    // Retain the existing expert path for a manually authored, already-linked recipe.
    $recipeEditor=['recipe_instance_id'=>bin2hex(random_bytes(8)),'recipe_name'=>'','recipe_quantity'=>'','width_m'=>'','height_m'=>'',
        'lines'=>[['key'=>'montage','description'=>'','cost_type'=>'labor','unit'=>'uur','basis'=>'source','factor'=>'','unit_cost'=>'','norm_source'=>'']]];
}
$recipeOpen=true;
$recipeDwellingSourceStates=[];
echo '<details id="calc-recipes" class="calc-section calc-recipe-panel"'.($recipeOpen?' open':'').'><summary>Bouwdeelrecepten · '.count($recipeGroups).'</summary><section class="panel">';
echo '<p>Een standaardrecept is een versiebeheerd calculatiesjabloon met regels, normen en kostencomponenten. Voeg het eerst toe aan deze calculatie; koppel daarna optioneel een gebouw/bouwdeel of voer een hoeveelheid in. Zonder gebouwkoppeling blijft het recept zelfstandig bewerkbaar.</p>';
echo '<p class="calc-context-links"><a href="#calc-standard-recipe-templates">Standaardrecept kiezen</a><a href="/office-test/materialen" target="_blank" rel="noopener">Materialenprijslijst en import</a></p>';
echo '<section id="calc-standard-recipe-templates" class="panel"><h3>Standaardrecepten in CompanyControl</h3><div class="calc-recipe-template-list">';
foreach($standardRecipeTemplates as $template){
    if($template['code']==='glas-vervangen'){
        echo '<article class="calc-recipe-template"><h4>Glas</h4><p>Overnemen uit de bestaande glasmodule.</p><a class="calc-secondary-button" href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;glass_source=1#calc-glass-source">Glasbron openen</a></article>';continue;
    }
    echo '<article class="calc-recipe-template"><h4>'.$recipeEscape($template['name']).'</h4><p class="muted">'.$recipeEscape($template['discipline']).' · per '.$recipeEscape($template['unit']).' · sjabloon v'.(int)$template['version'].'</p><p>'.$recipeEscape($template['description']).'</p><a class="calc-secondary-button" href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;recipe_id=new&amp;template_code='.rawurlencode($template['code']).'#calc-recipes">Aan calculatie toevoegen</a></article>';
}
echo '</div><p class="muted">Dit zijn meegeleverde startsjablonen. Normen zijn voorlopige aannames; materiaal- en arbeidsprijzen staan bewust op € 0,00 totdat een calculator de juiste actuele waarden invult of een goedgekeurde bron selecteert.</p></section>';
if($recipeGroups===[])echo '<p role="status">Nog geen receptinstanties in deze calculatie. Kies hierboven een standaardsjabloon.</p>';
require __DIR__.'/office-calc-approved-recipe-library-panel.php';
if ($historicalBatch !== null) {
    $existingInstances = array_column($recipeGroups, 'instance_id');
    $historicalCount = count($historicalBatch['proposals']);
    echo '<details class="calc-section"'.($historicalRequested ? ' open' : '').'><summary>Historische receptvoorstellen · '.$historicalCount.'</summary>';
    echo '<form method="get" action="'.$recipeEscape($workbenchUrl).'#calc-recipes">'
        .'<input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="recipe_id" value="new">'
        .'<label>Voorstel<select name="historical_recipe" required><option value="">Kies een voorstel</option>';
    foreach ($historicalBatch['proposals'] as $proposal) {
        if (in_array($proposal['instance'], $existingInstances, true)) continue;
        $selected = $proposal['id'] === ($historicalProposal['id'] ?? null) ? ' selected' : '';
        echo '<option value="'.$recipeEscape($proposal['id']).'"'.$selected.'>'
            .$recipeEscape(str_replace('_', ' ', $proposal['discipline']).' · '.$proposal['name'].' · '.$proposal['unit']).'</option>';
    }
    echo '</select></label><button type="submit">Voorstel openen</button></form></details>';
}
if ($historicalError !== '') echo '<p class="calc-alert" role="status">'.$recipeEscape($historicalError).'</p>';
if($libraryError!=='')echo '<p class="calc-alert" role="alert">'.$recipeEscape($libraryError).'</p>';
foreach($recipeGroups as $group){
    echo '<details class="calc-section"><summary>'.$recipeEscape($group['name']).' · '.$recipeEscape($group['quantity']).' '.$recipeEscape($group['source']['unit']??'').' · € '.number_format((float)$group['direct_cost'],2,',','.').'</summary><section class="panel">';
    if((int)$group['source']['id']>0)
        echo '<p class="muted">Gebouwbron · bouwdeel #'.(int)$group['source']['id'].' · bronrevisie '.(int)$group['source']['revision'].' · bronhoeveelheid '.$recipeEscape($group['source_quantity']).' '.$recipeEscape($group['source']['unit']).'.</p>';
    else
        echo '<p class="muted">Standaardrecept · nog niet aan een gebouw gekoppeld · basisparameter '.$recipeEscape($group['source_quantity']).' '.$recipeEscape($group['source']['unit']).'.</p>';
    if(isset($group['glass_origin']))echo '<p class="muted">Bron: glasmodule · technische vrijgave '.$recipeEscape(substr($group['glass_origin']['position']['approval_checksum'],0,12)).' · prijspeildatum '.$recipeEscape($group['glass_origin']['price_date']).'.</p>';
    if(is_array($group['template_origin']??null))echo '<p class="calc-status calc-status-warning">Sjabloon v'.(int)$group['template_origin']['version'].' · voorlopige startnormen · prijzen nog te controleren.</p>';
    if(is_array($group['housing_package_origin']??null)){
        $pack=$group['housing_package_origin'];
        echo '<p class="muted">Woningtypepakket · toepassing '.$recipeEscape($pack['application_id']).' · '.(int)$pack['member_count'].' recepten · bronversie '.$recipeEscape(substr((string)$pack['package_hash'],0,12)).'.</p>';
    }
    if (is_array($group['historical_origin'] ?? null)) {
        echo '<p class="muted">Historisch voorstel '.$recipeEscape($group['historical_origin']['proposal_id']).'</p>';
    }
    if(is_array($group['library_origin']??null)){
        $origin=$group['library_origin'];
        echo '<p class="muted">Herkomst bibliotheek: '.$recipeEscape($origin['selector']).' · recept '.$recipeEscape($origin['instance_id']).' · revisie '.$recipeEscape(substr((string)$origin['recipe_hash'],0,12)).'.</p>';
    }
    $currentElement=$recipeElements[(int)$group['source']['id']]??null;
    if((int)$group['source']['id']>0 && ($currentElement===null || (int)$currentElement['revision']!==(int)$group['source']['revision']))
        echo '<p class="calc-alert" role="status">De gebouwbron is gewijzigd of niet meer gekoppeld. Het opgeslagen recept blijft behouden. Controleer het bouwdeel en herbereken het recept bewust.</p>';
    if($group['quantity_override']!==null)echo '<p class="calc-status calc-status-warning">Hoeveelheid in calculatie: '.$recipeEscape($group['quantity']).'. '.((int)$group['source']['id']>0?'De gebouwbron is behouden.':'Dit is een calculatie-eigen hoeveelheid; er is nog geen gebouwbron gekoppeld.').'</p>';
    if(!empty($group['requires_recalculation']))echo '<p class="calc-alert" role="status">De huidige formule wijkt af van de opgeslagen hoeveelheden. De bedragen hieronder blijven gebaseerd op de opgeslagen regels. Controleer het recept en herbereken bewust.</p>';
    if(is_array($group['dwelling_application']??null)){
        $application=$group['dwelling_application'];$elementId=(int)$group['source']['id'];
        if(isset($db)&&!array_key_exists($elementId,$recipeDwellingSourceStates)){
            try{
                require_once dirname(__DIR__).'/src/Calculation/OfficeCalcDwellingSource.php';
                $recipeDwellingSourceStates[$elementId]=(new \Brebo\Office\Calculation\OfficeCalcDwellingSource($db))->choicesForElement($draft,$actor,$elementId,$rights)['source_hash'];
            }catch(Throwable){$recipeDwellingSourceStates[$elementId]=null;}
        }
        $currentHash=$recipeDwellingSourceStates[$elementId]??null;
        if($currentHash===null)echo '<p class="calc-dwelling-warning calc-alert" role="status">Het actuele woningregister kan niet worden gecontroleerd. De opgeslagen selectie en bedragen blijven behouden.</p>';
        elseif(!hash_equals($application['source_hash'],$currentHash))echo '<p class="calc-dwelling-warning calc-alert" role="status">De woningbron is gewijzigd sinds deze selectie. Bekijk het recept en controleer de actuele bron voordat u opnieuw toepast.</p>';
        echo '<details class="calc-dwelling-panel"><summary>'.count($application['objects']).' concrete woningen · '.$recipeEscape($application['quantity_per_dwelling']).' '.$recipeEscape($group['source']['unit']).' per woning</summary><div class="calc-scroll"><table class="calc-dwelling-table"><thead><tr><th>Woning</th><th>Bouwdelen</th><th>Netto regelafwijkingen</th><th>Toelichting</th></tr></thead><tbody>';
        $applicationLabels=[];foreach($group['lines'] as $line)$applicationLabels[$line['key']]=$line['description'].' ('.$line['unit'].')';
        foreach($application['objects'] as $object){
            $overrides=[];foreach($object['line_quantities'] as $key=>$value)$overrides[]=($applicationLabels[$key]??$key).': '.$value;
            echo '<tr><td>'.$recipeEscape($object['dwelling_code']).'</td><td>'.$recipeEscape($object['quantity']??$application['quantity_per_dwelling']).($object['quantity']===null?' · type':' · afwijking').'</td><td>'.$recipeEscape(implode('; ',$overrides)).'</td><td>'.$recipeEscape($object['reason']).'</td></tr>';
        }
        echo '</tbody></table></div></details>';
    }
    echo '<div class="calc-scroll"><table><thead><tr><th>Werkzaamheid</th><th>Basis × norm</th><th>Benodigd</th><th>Inkoop</th><th>Verpakkingen</th><th>Eenheidsprijs</th><th>Kosten</th><th>Invoer</th></tr></thead><tbody>';
    foreach($group['lines'] as $line){
        echo '<tr><td>'.$recipeEscape($line['description']).(($line['rule_type']??'normal')!=='normal'?'<small class="calc-rule-label">'.$recipeEscape($line['rule_label']??'').'</small>':'').'</td><td>'.$recipeEscape($recipeBasisLabels[$line['basis']]??$line['basis']).' × '.$recipeEscape($line['factor']).'</td><td>'.$recipeEscape($line['required_quantity']??'—').' '.$recipeEscape($line['unit']).'</td><td>'.$recipeEscape($line['purchase_quantity']??'—').' '.$recipeEscape($line['unit']).'</td><td>'.$recipeEscape($line['package_count']??'—').'</td><td>€ '.number_format((float)$line['unit_cost'],4,',','.').'</td><td>€ '.number_format((float)$line['cost_total'],2,',','.').'</td><td>'.($line['manual_quantity']!==null?'Handmatig vastgezet':'Berekend').'</td></tr>';
    }
    echo '</tbody></table></div><p class="calc-recipe-summary"><strong>'.$recipeEscape($group['labor_hours']).' arbeidsuren</strong><strong>Directe kosten € '.number_format((float)$group['direct_cost'],2,',','.').'</strong>'.(isset($group['glass_origin'])?'<a href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;glass_source=1#calc-glass-source">Glasbron en bronrevisie</a>':'<a href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;recipe_id='.rawurlencode($group['instance_id']).'#calc-recipes">Recept bewerken en herberekenen</a>').'</p></section></details>';
}
$templateCode='';$templateInfo=null;
if($recipeEditor!==null){
    $templateCode=is_string($recipeEditor['template_code']??null)?trim($recipeEditor['template_code']):'';
    if($templateCode!==''){
        try{$templateInfo=\Brebo\Office\Calculation\OfficeCalcStandardRecipeCatalog::find($templateCode);}
        catch(DomainException $error){$libraryError=$error->getMessage();echo '<p class="calc-alert" role="alert">'.$recipeEscape($libraryError).'</p>';$recipeEditor=null;}
    }
}
if($recipeEditor!==null){
    if($templateInfo!==null && $libraryCandidate===null)
        $recipeElements=array_filter($recipeElements,static fn(array $entry):bool=>(string)$entry['unit']===$templateInfo['unit']);
    if ($historicalProposal !== null) {
        $recipeElements = array_filter($recipeElements, static fn(array $entry): bool => (string) $entry['unit'] === $historicalProposal['unit']);
        echo '<h3>Historisch voorstel</h3><p>'.$recipeEscape($historicalProposal['name']).' · '.$recipeEscape($historicalProposal['unit']).'</p>';
        echo '<p>Controleer de omschrijving en kies een passend bouwdeel. Vul de gecontroleerde normbron, verbruiksfactor en actuele prijs per receptregel in.</p>';
    }
    if($libraryCandidate!==null){
        $recipeElements=array_filter($recipeElements,static fn(array $entry):bool=>(string)$entry['unit']===$libraryCandidate['source_unit']);
        echo '<h3>Overname uit bibliotheek: '.$recipeEscape($libraryCandidate['name']).'</h3><p>Kies een bouwdeel van het nieuwe project met dezelfde bronmeeteenheid; een woningtype is optioneel. Controleer maatvoering, normen en aantallen. De oude prijzen zijn alleen vergelijkingsinformatie; selecteer nieuwe catalogusprijzen of voer een nieuw tarief in. Bij de eerste overname blijven alle bronregels en prijseenheden behouden.</p>';
        foreach($libraryCandidate['review_notes'] as $note)echo '<p class="muted">'.$recipeEscape($note).'</p>';
        echo '<div class="calc-scroll"><table><thead><tr><th>Bronregel</th><th>Historische prijs / eenheid</th><th>Prijsbron / datum</th></tr></thead><tbody>';
        foreach($libraryCandidate['lines'] as $historicalLine){
            $old=$historicalLine['historical'];
            echo '<tr><td>'.$recipeEscape($historicalLine['description']).'</td><td>€ '.$recipeEscape($old['unit_costs'][$historicalLine['cost_type']]).' / '.$recipeEscape($old['unit']).'</td><td>'.$recipeEscape($old['price_reference']).' '.$recipeEscape($old['price_date']).'</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    if ($historicalProposal !== null && $recipeElements === []) {
        echo '<p class="calc-alert" role="status">Voeg eerst een bouwdeel met de voorgestelde meeteenheid toe aan deze Deal.</p>';
    } elseif($libraryCandidate!==null&&$recipeElements===[]){
        echo '<p class="calc-alert" role="status">Voor overname uit een goedgekeurde projectreferentie moet eerst een passend doelbouwdeel worden gekozen. Een standaardrecept uit het pakket kan wel zonder gebouw worden toegevoegd.</p>';
    }else{
        $selectedElement=(int)($recipeEditor['element_id']??($recipeEditingGroup['source']['id']??($_GET['recipe_element']??0)));
        $libraryElementRequired=$libraryCandidate!==null&&!isset($recipeElements[(int)($recipeEditor['element_id']??0)]);
        $manualBuildingRequired=$templateCode===''&&$recipeEditingGroup===null&&$libraryCandidate===null;
        if($selectedElement>0&&!isset($recipeElements[$selectedElement]))$selectedElement=0;
        if(($libraryElementRequired||$manualBuildingRequired)&&$selectedElement===0&&$recipeElements!==[])$selectedElement=(int)array_key_first($recipeElements);
        $selectedRevision=(int)($recipeEditor['element_revision']??($recipeElements[$selectedElement]['revision']??0));
        $recipeEditingLinked=$recipeEditingGroup!==null&&(int)($recipeEditingGroup['source']['id']??0)>0;
        $elementRequired=$libraryElementRequired||$manualBuildingRequired;
        $recipeDocumentGeometry=null;$recipeDocumentNotice='';
        if($selectedElement>0&&isset($documentTakeoff)&&$documentTakeoff!==null&&!$libraryElementRequired){
            try{
                $recipeDocumentGeometry=$documentTakeoff->reviewedGeometry($actor,$draft,(int)$recipeElements[$selectedElement]['source_building_id'],$selectedElement);
                if($recipeDocumentGeometry!==null){
                    $recipeDocumentNotice='Maatvoering uit een gecontroleerde documentreview'.($recipeDocumentGeometry['source_page']!==null?' · pagina '.(int)$recipeDocumentGeometry['source_page']:'').'.';
                    if(($recipeEditingGroup===null&&!$recipeSubmitted&&$libraryCandidate===null)||($_POST['action']??'')==='review_recipe_geometry'){
                        $dimensions=[];
                        foreach(['width_m','height_m'] as $dimension){
                            $value=(string)($recipeDocumentGeometry[$dimension]??'');
                            if(str_contains($value,'.'))$value=rtrim(rtrim($value,'0'),'.');
                            if($value!==''&&!preg_match('/^[0-9]+(?:\.[0-9]{1,4})?$/D',$value))throw new DomainException('De bronmaat heeft meer dan vier decimalen. Kies en controleer de maatvoering expliciet in dit recept.');
                            $dimensions[$dimension]=$value;
                        }
                        foreach($dimensions as $dimension=>$value)$recipeEditor[$dimension]=$value;
                        $selectedRevision=(int)$recipeElements[$selectedElement]['revision'];
                    }
                }elseif(($_POST['action']??'')==='review_recipe_geometry')$recipeDocumentNotice='Voor dit bouwdeel zijn geen actuele gecontroleerde documentmaten beschikbaar. Controleer de invoer handmatig.';
            }catch(DomainException $error){$recipeDocumentGeometry=null;$recipeDocumentNotice=$error->getMessage();}
            catch(Throwable){$recipeDocumentGeometry=null;$recipeDocumentNotice='De gecontroleerde documentmaten konden niet worden gelezen. Controleer de bron en vul de maatvoering expliciet in.';}
        }
        $recipeDwellingChoices=null;$recipeDwellingError='';$recipeDwellingCanComplete=true;
        if($selectedElement>0&&isset($db)&&!$libraryElementRequired&&(($recipeEditor['dwelling_application']['mode']??'')==='selection'||($_POST['action']??'')==='review_recipe_dwellings')){
            try{
                require_once dirname(__DIR__).'/src/Calculation/OfficeCalcDwellingSource.php';
                $recipeDwellingChoices=(new \Brebo\Office\Calculation\OfficeCalcDwellingSource($db))->choicesForElement($draft,$actor,$selectedElement,$rights);
                if(($_POST['action']??'')==='review_recipe_dwellings')$selectedRevision=(int)$recipeDwellingChoices['element_revision'];
            }catch(DomainException $error){$recipeDwellingError=$error->getMessage();}
            catch(Throwable){$recipeDwellingError='Woningbron is tijdelijk niet beschikbaar. De opgeslagen receptinvoer blijft behouden.';}
        }
        $inputField=static function(string $name,string $label,mixed $value,bool $required=false,string $hint='')use($recipeEscape):string{
            return '<label>'.$recipeEscape($label).'<input name="'.$name.'" value="'.$recipeEscape($value).'" inputmode="decimal" maxlength="20"'.($required?' required':'').' placeholder="'.$recipeEscape($hint).'"></label>';
        };
        $recipeAction=$workbenchUrl;
        if ($historicalProposal !== null) {
            $recipeAction .= '?'.http_build_query(['draft_id' => $draft, 'recipe_id' => 'new', 'historical_recipe' => $historicalProposal['id']]).'#calc-recipes';
        }
        if($libraryCandidate!==null)$recipeAction.='?'.http_build_query(['compare_from'=>$libraryCandidate['reference_selector'],'compare_to'=>'current','recipe_id'=>'new','library_recipe'=>$libraryCandidate['instance_id']],'','&',PHP_QUERY_RFC3986).'#calc-recipes';
        echo '<h3>'.($recipeEditingGroup!==null?'Recept wijzigen':'Nieuw recept').'</h3><form id="calc-recipe-form" method="post" action="'.$recipeEscape($recipeAction).'" data-max-input-vars="'.max(0,(int)ini_get('max_input_vars')).'">';
        if($libraryCandidate!==null){
            foreach(['selector','instance_id','recipe_hash','source_hash'] as $field)
                echo '<input type="hidden" name="library_origin['.$field.']" value="'.$recipeEscape($recipeEditor['library_origin'][$field]??'').'">';
            echo '<label><input type="checkbox" name="library_origin[confirmed]" value="1" required> Ik controleer dit nieuwe bouwdeel, de woningselectie, normen, maatvoering en nieuwe prijzen.</label>';
        }
        if ($historicalProposal !== null) {
            echo '<input type="hidden" name="historical_origin[proposal_id]" value="'.$recipeEscape($historicalProposal['id']).'">'
                .'<input type="hidden" name="historical_origin[batch_sha256]" value="'.$recipeEscape($historicalBatch['sha256']).'">'
                .'<label><input type="checkbox" name="historical_origin[confirmed]" value="1" required> Ik heb de omschrijving, bron, meetbasis, normen en actuele prijzen gecontroleerd.</label>';
        }
        echo '<input type="hidden" name="action" value="save_building_recipe"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'"><input type="hidden" name="recipe_instance_id" value="'.$recipeEscape($recipeEditor['recipe_instance_id']??'').'"><input type="hidden" name="element_revision" value="'.($libraryElementRequired?'':$selectedRevision).'">';
        if($templateCode!=='')echo '<input type="hidden" name="template_code" value="'.$recipeEscape($templateCode).'">';
        $elementDisabled=$recipeEditingLinked||$libraryElementRequired;
        echo '<div class="calc-recipe-fields"><label>Gebouw en bouwdeel'.($elementRequired?'':' (optioneel)').'<select data-recipe-element'.($elementDisabled?' disabled':' name="element_id"'.($elementRequired?' required':'')).'>';
        if(!$elementRequired)echo '<option value="0"'.($selectedElement===0?' selected':'').'>Nog niet gekoppeld · later parametrisch koppelen</option>';
        if($libraryElementRequired)echo '<option value="" selected disabled>Kies het nieuwe bouwdeel</option>';
        foreach($recipeElements as $id=>$entry)echo '<option value="'.$id.'" data-revision="'.(int)$entry['revision'].'" data-quantity="'.$recipeEscape($entry['quantity']).'" data-unit="'.$recipeEscape($entry['unit']).'"'.($id===$selectedElement?' selected':'').'>'.$recipeEscape($entry['source_building_name'].' · '.$entry['element_code'].' · '.$entry['description']).'</option>';
        echo '</select>'.($elementDisabled?'<input type="hidden" name="element_id" value="'.$selectedElement.'">':'').'</label><label>Receptnaam<input name="recipe_name" maxlength="160" value="'.$recipeEscape($recipeEditor['recipe_name']??'').'" required placeholder="Bijvoorbeeld: gevel schilderen, dak isoleren of leiding aanleggen"></label>';
        echo $inputField('recipe_quantity','Hoeveelheid in calculatie',$recipeEditor['recipe_quantity']??'',false,'Leeg: bron volgen; zonder bron 1 eenheid');
        echo $inputField('width_m','Breedte per element (m)',$recipeEditor['width_m']??'');
        echo $inputField('height_m','Hoogte per element (m)',$recipeEditor['height_m']??'');
        $sourceHint=$selectedElement>0
            ? 'Gekoppelde bronhoeveelheid: '.$recipeEscape($recipeElements[$selectedElement]['quantity']).' '.$recipeEscape($recipeElements[$selectedElement]['unit']).'. Leeg laten volgt de bron.'
            : 'Nog geen gebouwbron. Vul desgewenst een hoeveelheid in; later kan een passend bouwdeel worden gekoppeld.';
        echo '</div><p id="calc-recipe-source" class="muted">'.($libraryElementRequired?'Kies eerst het nieuwe bouwdeel.':$sourceHint.' Een ingevuld aantal geldt alleen in deze calculatie.').'</p>';
        if($selectedElement>0&&isset($documentTakeoff)&&$documentTakeoff!==null){
            echo '<div class="calc-form-actions"><button type="submit" name="action" value="review_recipe_geometry" formnovalidate class="calc-secondary-button">Gecontroleerde documentmaten laden</button><span data-recipe-geometry-source role="status">'.$recipeEscape($recipeDocumentNotice).'</span></div>';
        }
        if($selectedElement>0)require __DIR__.'/office-calc-dwelling-panel.php';
        else echo '<p class="muted">Woningselectie wordt beschikbaar zodra dit recept aan een gebouw en bouwdeel is gekoppeld.</p>';
        echo '<p class="muted">Factor is verbruik per meetbasis; bij arbeid is dit uur per meetbasis. Gebruik de bronhoeveelheid voor m, m², m³, kg, stuks, uren en andere eenheden. Een oppervlaktebron mag rechtstreeks als oppervlakte worden gebruikt. Bereken omtrek of oppervlakte uit maten alleen bij een geheel aantal rechthoekige elementen met breedte en hoogte. Laat een handmatige hoeveelheid leeg om de formule te gebruiken.</p>';
        echo '<p class="muted">Goedgekeurde normen: open het <a href="/office-test/beheer/ai-kennis?domain=calculation" target="_blank" rel="noopener">kennismodel</a> in een nieuw tabblad. Kopieer de exacte normreferentie naar Normbron / aanname van de receptregel. Gebruik dezelfde meetbasis, factor en eenheid en selecteer de actuele materiaalprijs of tariefcode. Zonder referentie blijft een norm een handmatige aanname.</p>';
        if($materialSource!==null)echo '<div class="calc-recipe-fields"><label>Zoek een gecontroleerd materiaal<input id="calc-recipe-material-query" type="search" value="'.$recipeEscape($materialQuery).'" maxlength="120" placeholder="Artikelcode, leverancier of omschrijving"></label><div><button type="button" id="calc-recipe-material-search" class="calc-secondary-button">Prijslijst zoeken</button><span id="calc-recipe-material-status" role="status"></span></div></div>';
        $editorLines=is_array($recipeEditor['lines']??null)?array_values($recipeEditor['lines']):[];
        $renderRecipeLine=static function(array $line,string $index)use($recipeEscape,$inputField,$typeLabels,$materialRows,$materialSource,$laborRates,$editorLines,$recipeBasisLabels,$libraryCandidate):void{
            $prefix='lines['.$index.']';
            $options=static function(array $choices,mixed $selected)use($recipeEscape):string{$html='';foreach($choices as $value=>$label)$html.='<option value="'.$recipeEscape($value).'"'.((string)$value===(string)$selected?' selected':'').'>'.$recipeEscape($label).'</option>';return $html;};
            echo '<tr class="calc-recipe-line"><td><input type="hidden" name="'.$prefix.'[key]" value="'.$recipeEscape($line['key']??'').'"><label>Omschrijving<input name="'.$prefix.'[description]" maxlength="500" required value="'.$recipeEscape($line['description']??'').'"></label><details><summary>Bron, verpakking en afwijking</summary><div class="calc-recipe-meta">';
            echo '<label>Normbron / aanname<input name="'.$prefix.'[norm_source]" maxlength="255" value="'.$recipeEscape($line['norm_source']??'').'" placeholder="Bron, revisie of voorlopige aanname"></label>';
            echo $inputField($prefix.'[manual_quantity]','Handmatige hoeveelheid',$line['manual_quantity']??'',false,'Leeg: formule');
            echo $inputField($prefix.'[loss_pct]','Materiaalverlies (%)',$line['loss_pct']??'0');
            echo $inputField($prefix.'[package_size]','Eenheden per verpakking',$line['package_size']??'0');
            echo '<label>Prijs geldt per<select name="'.$prefix.'[price_basis]">'.$options(['consumption_unit'=>'Gebruikseenheid','package'=>'Hele verpakking'],$line['price_basis']??'consumption_unit').'</select></label>';
            echo '<label>Tariefcode<select name="'.$prefix.'[rate_code]"><option value="">Handmatig tarief</option>';
            $selectedRate=(string)($line['rate_code']??'');$hasRate=false;
            foreach($laborRates as $rate){if((int)$rate['active']!==1)continue;$hasRate=$hasRate||$selectedRate===(string)$rate['code'];echo '<option value="'.$recipeEscape($rate['code']).'"'.($selectedRate===(string)$rate['code']?' selected':'').'>'.$recipeEscape($rate['code'].' · '.$rate['description']).'</option>';}
            if($selectedRate!==''&&!$hasRate)echo '<option selected value="'.$recipeEscape($selectedRate).'">'.$recipeEscape($selectedRate).' · opgeslagen tarief</option>';
            echo '</select></label></div>';
            $article=$recipeEscape($line['supplier_article_id']??'');$price=$recipeEscape($line['price_id']??'');
            echo '<input type="hidden" name="'.$prefix.'[supplier_article_id]" value="'.$article.'"><input type="hidden" name="'.$prefix.'[price_id]" value="'.$price.'">';
            if($materialSource!==null){
                echo '<label>Materiaalprijs<select data-recipe-catalog><option value="">Handmatige prijs</option>';
                if($article!==''&&$price!=='')echo '<option selected value="'.$article.':'.$price.'">Opgeslagen materiaalprijs · artikel '.$article.'</option>';
                foreach($materialRows as $item)echo '<option value="'.(int)$item['supplier_article_id'].':'.(int)$item['price_id'].'" data-unit="'.$recipeEscape($item['unit']).'" data-cost="'.$recipeEscape($item['net_price']).'">'.$recipeEscape($item['supplier'].' · '.$item['article_code'].' · '.$item['description'].' (€ '.$item['net_price'].'/'.$item['unit'].')').'</option>';
                echo '</select></label>';
            }
            echo '</details></td><td><label>Kostensoort<select name="'.$prefix.'[cost_type]">'.$options($typeLabels,$line['cost_type']??'material').'</select></label></td><td><label>Meetbasis<select name="'.$prefix.'[basis]">'.$options($recipeBasisLabels,$line['basis']??'source').'</select></label><label data-recipe-parent-label'.(($line['basis']??'')==='line'?'':' hidden').'>Bronregel<select name="'.$prefix.'[parent_line_key]" data-recipe-parent><option value="">Kies bronregel</option>';
            foreach($editorLines as $candidate)if(is_array($candidate)&&($candidate['key']??'')!==($line['key']??''))echo '<option value="'.$recipeEscape($candidate['key']??'').'"'.(($line['parent_line_key']??'')===($candidate['key']??null)?' selected':'').'>'.$recipeEscape($candidate['description']??'').'</option>';
            echo '</select></label></td>';
            echo '<td>'.$inputField($prefix.'[factor]','Factor / norm',$line['factor']??'',true).'</td><td><label>Eenheid<input name="'.$prefix.'[unit]" maxlength="32" required value="'.$recipeEscape($line['unit']??'st').'"></label></td><td>'.$inputField($prefix.'[unit_cost]','Prijs / tarief (€)',$line['unit_cost']??'',$libraryCandidate===null,'Prijs of actuele catalogus/tariefcode').'</td><td><button type="button" draggable="true" class="calc-recipe-drag calc-secondary-button" aria-label="Regel verslepen">Versleep</button><button type="button" class="calc-recipe-up calc-secondary-button" aria-label="Regel omhoog">Omhoog</button><button type="button" class="calc-recipe-down calc-secondary-button" aria-label="Regel omlaag">Omlaag</button><button type="button" class="calc-recipe-remove calc-danger-button">Regel verwijderen</button></td></tr>';
        };
        echo '<div class="calc-scroll"><table><thead><tr><th>Werkzaamheid en bron</th><th>Kosten</th><th>Basis</th><th>Verbruik</th><th>Eenheid</th><th>Prijs</th><th>Actie</th></tr></thead><tbody id="calc-recipe-lines">';
        $editorLines=is_array($recipeEditor['lines']??null)?array_values($recipeEditor['lines']):[];
        foreach(array_slice($editorLines,0,40) as $index=>$line)if(is_array($line))$renderRecipeLine($line,(string)$index);
        echo '</tbody></table></div><template id="calc-recipe-line-template">';
        $renderRecipeLine(['key'=>'__KEY__','cost_type'=>'material','unit'=>'st','factor'=>$historicalProposal===null?'1':'','unit_cost'=>''],'__INDEX__');
        echo '</template><div class="calc-form-actions"><button type="button" id="calc-recipe-add" class="calc-secondary-button">Receptregel toevoegen</button>';
        if($recipeEditingGroup!==null)echo '<label><input type="checkbox" name="refresh_prices" value="1"> Gekozen catalogusprijzen en tariefcodes opnieuw controleren</label>';
        if($selectedElement>0)echo '<input type="hidden" name="dwelling_application[form_complete]" value="'.($recipeDwellingCanComplete?'1':'0').'">';
        echo '<button type="submit">'.($libraryCandidate!==null?'Bibliotheekrecept toepassen en doorrekenen':($selectedElement>0?'Recept opslaan en parametrisch doorrekenen':'Standaardrecept aan calculatie toevoegen')).'</button><a href="'.$workbenchUrl.'?draft_id='.$draft.'#calc-recipes">Sluiten</a></div><p class="muted">De opgeslagen prijzen blijven gelden totdat actualiseren uitdrukkelijk is gekozen. Verpakkingsafronding wordt apart getoond; de inkoopkosten tellen één keer mee.</p></form>';
    }
}
echo '</section></details>';
