<?php
declare(strict_types=1);
// Independent CRM-first Calc workbench. Office-test only, not Drupal.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
$deny=static function(int $status,string $reason='UNKNOWN'): never {
    if (!preg_match('/^[A-Z][A-Z0-9_]{1,30}$/D',$reason)) $reason='UNKNOWN';
    header('X-Brebo-Calc-Diagnostic: '.$reason);
    http_response_code($status);
    exit('Calculatie niet beschikbaar (code '.$reason.').');
};
$collaborationEnabled=getenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED')==='enabled'&&getenv('OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED')==='enabled';
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcComponentAdjustments.php';
$componentEditorEnabled=$collaborationEnabled&&\Brebo\Office\Calculation\OfficeCalcComponentAdjustments::enabled();
$workbenchUrl=$collaborationEnabled?'/office-test/calculatie/samenwerken':'/office-test/calculatie';
if (getenv('OFFICE_BASE_PATH')!=='/office-test'
    || getenv('OFFICE_TEST_CRM_ENABLED')!=='enabled'
    || getenv('OFFICE_CRM_AUTH_MODE')!=='session_only'
    || (!$collaborationEnabled&&(getenv('OFFICE_CALC_CRM_DRAFT_LAUNCH_ENABLED')!=='enabled'||getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')!=='enabled'))) $deny(404);
$sheetCuttingSubmission=null;$profileCuttingSubmission=null;
$orderedTailRows=[];$orderedTailPreview=null;$orderedTailError='';$orderedTailSaved=false;
$conflict='';$actionError='';$writeAuthorized=false;$recipeGroups=[];$commercial=null;$materialSource=null;$catalog=null;$materialRows=[];$materialQuery='';$materialWarning='';
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) $deny(405);
$host=$_SERVER['HTTP_HOST']??'';
$allowed=getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowed)||$allowed===''||!is_string($host)
    ||!hash_equals($allowed,$host)||empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off') $deny(403);
if ($method==='POST') {
    $expectedOrigin='https://'.$host;
    $origin=$_SERVER['HTTP_ORIGIN']??null;
    $referer=$_SERVER['HTTP_REFERER']??null;
    $fetchSite=$_SERVER['HTTP_SEC_FETCH_SITE']??null;
    if (is_string($origin) && $origin!=='' && $origin!=='null') {
        if (!hash_equals($expectedOrigin,$origin)) $deny(403,'ORIGIN_MISMATCH');
    } elseif (is_string($fetchSite) && in_array($fetchSite,['cross-site','same-site'],true)) {
        $deny(403,'ORIGIN_CROSS_SITE');
    } elseif ($fetchSite==='same-origin'
        || (is_string($referer) && str_starts_with($referer,$expectedOrigin.'/'))) {
        // An explicit same-origin browser signal.
    } elseif (!is_string($_POST['csrf']??null)) {
        // Privacy browsers can omit all origin signals; CSRF still verified below.
        $deny(403,'ORIGIN_NO_CSRF');
    }
    $worksheetPost=$collaborationEnabled && ($_GET['bouwcalc']??null)==='save' && ($_POST['action']??null)==='save_bouwcalc';
    if ((int)($_SERVER['CONTENT_LENGTH']??0)>($worksheetPost?1500000:65536)) $deny(413,'BODY_SIZE');
}
$draft=filter_var(($method==='POST'?($_POST['draft_id']??null):($_GET['draft_id']??null)),FILTER_VALIDATE_INT);
$showList=$collaborationEnabled&&$method==='GET'&&!array_key_exists('draft_id',$_GET);
if (!$showList&&(!is_int($draft)||$draft<1)) $deny(400);
try {
    require_once dirname(__DIR__).'/src/Intake/OfficeMount.php';
    require_once dirname(__DIR__).'/src/Intake/WebsiteCrmOperatorContext.php';
    require_once dirname(__DIR__).'/src/Intake/WebsiteOfficeCrmSessionRepository.php';
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcCrmDraftLineRepository.php';
    $session=$_COOKIE[\Brebo\Office\Intake\OfficeMount::cookieName('session')]??null;
    if (!is_string($session)){
        if($collaborationEnabled&&$method==='GET'){header('X-Brebo-Calc-Diagnostic: SESSION_COOKIE');header('Location: '.\Brebo\Office\Intake\OfficeMount::route('inloggen'),true,302);exit;}
        $deny(403,'SESSION_COOKIE');
    }
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $operator=(new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db))->findActive($session,time());
    if($operator===null&&$collaborationEnabled&&$method==='GET'){header('Location: '.\Brebo\Office\Intake\OfficeMount::route('inloggen'),true,302);exit;}
    if ($operator===null||!$operator->canEditCrm||!ctype_digit($operator->operatorId)) $deny(403,'SESSION_RIGHTS');
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmScope.php';
    $crmScope = new \Brebo\Office\Crm\OfficeCrmScope($db);

    if (!$crmScope->hasCrmRead((int)$operator->operatorId)
        || !$crmScope->allows((int)$operator->operatorId,'edit')) {
        $deny(403,'CRM_SCOPE');
    }

    $crmDealFilter = $crmScope->dealFilter(
        (int)$operator->operatorId
    );

    $actor=(int)$operator->operatorId;
    if($showList){
        $q=$db->prepare("SELECT d.id,d.opportunity_id,d.created_at,a.username FROM office_calc_crm_drafts d JOIN office_crm_opportunities o ON o.id=d.opportunity_id JOIN office_operator_accounts a ON a.id=d.created_by WHERE d.project_id IS NULL AND o.status='open' AND o.stage IN ('prospect','opportunity','proposal','negotiation') AND (".$crmDealFilter.") AND (d.created_by=? OR EXISTS(SELECT 1 FROM office_calc_crm_draft_collaborators c WHERE c.draft_id=d.id AND c.operator_id=?)) ORDER BY d.id DESC LIMIT 200");$q->execute([$actor,$actor]);$drafts=$q->fetchAll(PDO::FETCH_ASSOC);
        $escape=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        header('Content-Type: text/html; charset=utf-8');header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Gezamenlijke calculaties · BREBO Office</title><link rel="stylesheet" href="/office-test/assets/office-calculation.css"></head><body class="calc-list-view"><main><h1>Gezamenlijke calculaties</h1><p>Je eigen concepten en calculaties waarvoor je expliciet bewerkrecht hebt gekregen.</p><p><a href="/office-test/crm/verkoopkansen">Deals</a> · <a href="/office-test/materialen">Materialenprijslijst</a></p><table><thead><tr><th>Calculatie</th><th>Deal</th><th>Maker</th></tr></thead><tbody>';
        foreach($drafts as$item)echo '<tr><td><a href="'.$workbenchUrl.'?draft_id='.(int)$item['id'].'">Calculatie #'.(int)$item['id'].'</a> · <a href="'.$workbenchUrl.'?draft_id='.(int)$item['id'].'&amp;bouwcalc=1">BouwCalc</a></td><td>#'.(int)$item['opportunity_id'].'</td><td>'.$escape($item['username']).'</td></tr>';
        if($drafts===[])echo '<tr><td colspan="3">Geen toegankelijke conceptcalculaties. Een calculatie start vanuit de deal in CRM.</td></tr>';
        echo '</tbody></table></main></body></html>';exit;
    }
    // Temporary least-privilege policy: only the draft creator may edit.
    $rights=static function(PDO $db,int $actor,int $opportunity):bool {
        $q=$db->prepare('SELECT 1 FROM office_calc_crm_drafts WHERE opportunity_id=? AND created_by=?');
        $q->execute([$opportunity,$actor]);
        return $q->fetchColumn()!==false;
    };
    $collaboration=null;
    if($collaborationEnabled){
        require_once dirname(__DIR__).'/src/Calculation/OfficeCalcDraftCollaboration.php';
        $collaboration=new \Brebo\Office\Calculation\OfficeCalcDraftCollaboration($db);
        $rights=static function(PDO $connection,int $user,int $opportunity)use($draft,$collaboration):bool{
            $q=$connection->prepare('SELECT 1 FROM office_calc_crm_drafts WHERE id=? AND opportunity_id=?');$q->execute([$draft,$opportunity]);
            return $q->fetchColumn()!==false&&$collaboration->canEdit($user,$draft);
        };
    }
    // Preserve existing draft rights and enforce CRM dossier scope.
    $existingRights = $rights;

    $rights = static function(
        PDO $connection,int $user,int $opportunity
    ) use ($existingRights):bool {
        $scope = new \Brebo\Office\Crm\OfficeCrmScope($connection);

        return $scope->canEditDeal($user,$opportunity)
            && $existingRights($connection,$user,$opportunity);
    };

    $draftScopeQuery = $db->prepare(
        'SELECT opportunity_id FROM office_calc_crm_drafts WHERE id=?'
    );
    $draftScopeQuery->execute([$draft]);
    $draftOpportunity = $draftScopeQuery->fetchColumn();

    if (!$draftOpportunity
        || !$rights($db,$actor,(int)$draftOpportunity)) {
        $deny(403,'DRAFT_SCOPE');
    }

    $worksheetMode=$collaborationEnabled&&is_string($_GET['bouwcalc']??null)?$_GET['bouwcalc']:'';
if($method==='GET'&&in_array($worksheetMode,['app','reader'],true)){
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcWorksheetHttp.php';
    \Brebo\Office\Calculation\OfficeCalcWorksheetHttp::asset($worksheetMode);
}
if($collaborationEnabled&&getenv('OFFICE_CALC_DRAFT_MATERIALS_ENABLED')==='enabled'){
        foreach(['MaterialCatalogConnection','MaterialCatalogReadModel','OfficeMaterialAccess']as$class)require_once dirname(__DIR__).'/src/Materials/'.$class.'.php';
        require_once dirname(__DIR__).'/src/Calculation/OfficeCalcDraftMaterialSource.php';
        $materialAccess=new \Brebo\Office\Materials\OfficeMaterialAccess($db);
        if($materialAccess->allows($operator->operatorId,'read')){
            try{
                $catalog=new \Brebo\Office\Materials\MaterialCatalogReadModel(\Brebo\Office\Materials\MaterialCatalogConnection::fromEnvironment(),getenv('OFFICE_MATERIALS_CANONICAL_TABLE_PREFIX')?:'');
                $materialSource=new \Brebo\Office\Calculation\OfficeCalcDraftMaterialSource($catalog,$materialAccess);
            }catch(Throwable){$materialWarning='De prijslijst is tijdelijk niet beschikbaar. Probeer de materiaalkeuze later opnieuw.';}
        }
    }
    $laborRates=[];
    $laborRateCatalog=null;
    if(getenv('OFFICE_CALC_LABOR_RATES_SCHEMA_VERIFIED')==='enabled'){
        require_once dirname(__DIR__).'/src/Calculation/OfficeCalcLaborRateCatalog.php';
        $laborRateCatalog=new \Brebo\Office\Calculation\OfficeCalcLaborRateCatalog($db);
        $laborRates=$laborRateCatalog->all();
    }
    require_once dirname(__DIR__).'/src/Crm/OfficeOrderNumbers.php';
    $calculationNumber=\Brebo\Office\Crm\OfficeOrderNumbers::calculation($db,$draft);
    $repo=new \Brebo\Office\Calculation\OfficeCalcCrmDraftLineRepository($db);
    if(getenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED')==='enabled'
        &&getenv('OFFICE_CALC_EXTERNAL_HISTORY_SCHEMA_VERIFIED')==='enabled'){
        require_once dirname(__DIR__).'/src/Calculation/OfficeCalcExternalHistoryStore.php';
        $external=\Brebo\Office\Calculation\OfficeCalcExternalHistoryStore::confirmedWorkbench($db,$draft,$actor,$rights);
        if($external!==null){
            $externalActionError='';
            $externalCsrf=$_COOKIE['office_project_csrf']??null;
            if(!is_string($externalCsrf)||!preg_match('/^[a-f0-9]{64}$/D',$externalCsrf)){
                if($method==='POST')$deny(403,'CSRF_COOKIE');
                $externalCsrf=bin2hex(random_bytes(32));
                if(!setcookie('office_project_csrf',$externalCsrf,['path'=>'/office-test','secure'=>true,'httponly'=>true,'samesite'=>'Strict']))$deny(503);
            }
            $externalExpectedRevision='';
            if($collaboration===null){
                if($method==='POST')$deny(403,'COLLABORATION_REQUIRED');
                $externalActionError='Native revisiebeheer is op deze omgeving niet vrijgegeven.';
            }else{
                $externalState=$collaboration->state($draft);
                $externalExpectedRevision=$collaboration->token($externalState);
            }
            if($method==='POST'){
                if($collaboration===null)$deny(403,'COLLABORATION_REQUIRED');
                if(!is_string($_POST['csrf']??null)||!hash_equals($externalCsrf,$_POST['csrf']))$deny(403,'CSRF_MISMATCH');
                if(($_POST['action']??null)!=='promote_external_revision')$deny(409,'EXTERNAL_READ_ONLY');
                $selectedVersion=filter_var($_POST['source_version_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $expected=$_POST['expected_revision']??null;
                if(!is_int($selectedVersion)||!is_string($expected))$deny(400,'SOURCE_REVISION_INPUT');
                try{
                    require_once dirname(__DIR__).'/src/Documents/OfficeArchiveUpload.php';
                    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcExternalRevisionPromoter.php';
                    $uploads=new \Brebo\Office\Documents\OfficeArchiveUpload(getenv('OFFICE_CALC_PREVIEW_UPLOAD_ROOT')?:'');
                    $promoted=(new \Brebo\Office\Calculation\OfficeCalcExternalRevisionPromoter($db))
                        ->promote($draft,$actor,$selectedVersion,$expected,$rights,$uploads);
                    header('Location: '.$workbenchUrl.'?draft_id='.$draft.'&source_promoted=1&source_version='.$promoted['version_no'],true,303);exit;
                }catch(Throwable $error){
                    $externalActionError=$error instanceof DomainException?$error->getMessage():'De bronrevisie kon niet worden omgezet. Er is niets gewijzigd.';
                }
            }
            $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            require_once dirname(__DIR__).'/src/Calculation/OfficeCalcExternalDisplayNumber.php';
            $money=\Brebo\Office\Calculation\OfficeCalcExternalDisplayNumber::money(...);
            $quantity=\Brebo\Office\Calculation\OfficeCalcExternalDisplayNumber::quantity(...);
            $summary=$external['summary'];$version=(int)$summary['calculation_version'];$deal=$external['deal_id'];
            header('Content-Type: text/html; charset=utf-8');
            header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
            echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Calculatiewerkbank · BREBO Office</title><link rel="stylesheet" href="/office-test/assets/office-calculation.css"></head><body class="calc-list-view"><main><h1>Calculatiewerkbank · '.$e($calculationNumber).' · Revisie '.$version.'</h1>';
            echo '<p><a href="/office-test/crm/verkoopkansen/fase?id='.$deal.'&amp;tab=calculaties">Terug naar Deal</a> · <a href="/office-test/crm/verkoopkansen/fase?id='.$deal.'&amp;tab=offertes&amp;source_draft='.$draft.'&amp;source_version='.$version.'">Controleer offertebron</a></p>';
            echo '<section class="panel"><h2>Bevestigde WpCalc-calculatie (alleen lezen)</h2><p>Financiële bron vastgelegd. De bronindeling wordt alleen getoond ter inzage; geen native herberekening. Geen klantakkoord of project.</p>';
            echo '<p>Bronrevisie: '.$e($external['revision']['modified_at_utc']).' · '.$e($external['revision']['modified_origin']==='embedded_modified'?'Interne WpCalc-datum (Nederlandse tijd)':'Bevestigde externe datum').'</p>';
            echo '<dl><dt>Directe kosten</dt><dd>€ '.$e($money($summary['direct_cost_ex_vat'])).'</dd><dt>Arbeidsuren</dt><dd>'.$e($quantity($external['hours'])).'</dd><dt>Verkoop excl. btw</dt><dd>€ '.$e($money($summary['sales_price_ex_vat'])).'</dd><dt>Btw</dt><dd>€ '.$e($money($summary['vat_amount'])).'</dd><dt>Verkoop incl. btw</dt><dd>€ '.$e($money($summary['sale_incl_vat'])).'</dd></dl></section>';
            if($externalActionError!=='')echo '<p class="calc-alert" role="alert">'.$e($externalActionError).'</p>';
            echo '<section class="panel"><h2>Bronhistorie</h2><p>Elke nieuwe bronhash wordt als aparte revisie aan dezelfde calculatie gekoppeld. De actieve calculatie en bestaande offerte wijzigen hierdoor niet.</p><p>Omzetten maakt een nieuwe bewerkbare native revisie. De huidige versie blijft als eerdere revisie bewaard en de geselecteerde bron wordt actief. De oorspronkelijke bron en bestaande offerte blijven behouden; de verkoopprijs uit de bron wordt niet automatisch een nieuwe offerteprijs.</p><div class="table-wrap"><table><thead><tr><th>Revisie</th><th>Wijzigingsdatum</th><th>Status</th><th>Bronherkenning</th><th>Actie</th></tr></thead><tbody>';
            foreach(($external['source_history']??[]) as $source){
                $label=$source['status']==='external_confirmed'?'Bevestigde bronbasis':'Historische bronrevisie · niet actief';
                echo '<tr><td>Revisie '.$e($source['version_no']).'</td><td>'.$e($source['modified_at_utc']).'</td><td>'.$e($label).'</td><td><code>'.$e(substr((string)$source['source_sha256'],0,12)).'</code></td><td>';
                if(!empty($source['can_promote'])&&$collaboration!==null){
                    echo '<form method="post" action="'.$workbenchUrl.'?draft_id='.$draft.'"><input type="hidden" name="action" value="promote_external_revision">'
                        .'<input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$e($externalCsrf).'">'
                        .'<input type="hidden" name="source_version_id" value="'.(int)$source['version_id'].'">'
                        .'<input type="hidden" name="expected_revision" value="'.$e($externalExpectedRevision).'">'
                        .'<button type="submit">Omzetten naar bewerkbare revisie</button></form>';
                }else echo '<small>Alleen beschikbaar voor de oorspronkelijke bronbeoordelaar.</small>';
                echo '</td></tr>';
            }
            echo '</tbody></table></div></section>';
            echo '<section class="panel"><h2>'.($external['structure']===null?'Financiële calculatieregels':'Calculatieregels').'</h2><div class="table-wrap"><table><thead><tr><th>Omschrijving</th><th>Aantal</th><th>Eenheid</th><th>Norm</th><th>Uren</th><th>Uurtarief</th><th>Arbeid/eh</th><th>Materiaal/eh</th><th>Materieel/eh</th><th>Onderaanneming/eh</th><th>Overig/eh</th><th>Direct totaal</th></tr></thead><tbody>';
            if($external['structure']===null)echo '<tr><td colspan="12">Bronindeling niet beschikbaar voor deze sessie. Alleen bevestigde prijsregels worden getoond.</td></tr>';
            $display=$external['structure']??array_map(static fn(array $row):array=>['kind'=>'priced_leaf','financial'=>$row,'memo'=>''],$external['lines']);
            foreach($display as $item){
                $kind=$item['kind'];$row=$item['financial'];
                if($kind==='group_candidate'||$kind==='paragraph_candidate'){
                    $chapter=$kind==='group_candidate';$code=$chapter?$item['group']:$item['group'].'.'.$item['paragraph'];
                    echo '<tr class="calc-external-'.($chapter?'chapter':'paragraph').'"><th colspan="12" scope="row">'.$e(($chapter?'Hoofdstuk ':'Paragraaf ').$code.' · '.$item['description']).' <small> · '.$e($quantity($item['hours'])).' uur'.($item['hours_complete']?'':' bekend · onvolledig').'</small></th></tr>';
                } elseif($kind==='nonfinancial_leaf_candidate'){
                    $label='Tekstregel';
                    if($item['source_code']!=='')$label.=' · broncode '.$item['source_code'];
                    echo '<tr class="calc-external-text"><td colspan="12"><small>'.$e($label).'</small><div>'.$e($item['description']).'</div></td></tr>';
                }
                if($row===null){
                    if($item['memo']!=='')echo '<tr class="calc-external-text"><td colspan="12"><small>Memo</small><div>'.$e($item['memo']).'</div></td></tr>';
                    continue;
                }
                $unit='0.0000';foreach(['labour_unit_cost','material_unit_cost','equipment_unit_cost','subcontracting_unit_cost','other_unit_cost'] as $key)$unit=bcadd($unit,(string)$row[$key],4);
                echo '<tr>';foreach(['description','quantity','unit','calc_labor_norm','calc_labor_hours','calc_labor_hourly_rate','labour_unit_cost','material_unit_cost','equipment_unit_cost','subcontracting_unit_cost','other_unit_cost'] as $key){
                    $value=$row[$key]??null;
                    if(in_array($key,['quantity','calc_labor_norm','calc_labor_hours'],true))$value=$quantity($value);
                    elseif($key==='calc_labor_hourly_rate'||str_ends_with($key,'_unit_cost'))$value=$money($value);
                    echo '<td>'.$e($value??'—').'</td>';
                }
                echo '<td>'.$e($money(bcmul((string)$row['quantity'],$unit,8))).'</td></tr>';
                if($item['memo']!=='')echo '<tr class="calc-external-text"><td colspan="12"><small>Memo</small><div>'.$e($item['memo']).'</div></td></tr>';
            }
            echo '</tbody></table></div></section>';
            require_once dirname(__DIR__).'/src/Calculation/OfficeCalcExternalTailView.php';
            echo \Brebo\Office\Calculation\OfficeCalcExternalTailView::render($external['tail']);
            echo '</main></body></html>';exit;
        }
    }
    $lines=$repo->list($draft,$actor,$rights);
    $writeAuthorized=true;
    if($method==='GET'&&in_array($worksheetMode,['list','open'],true)){
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcWorksheetHttp.php';
    \Brebo\Office\Calculation\OfficeCalcWorksheetHttp::api($db,$draft,$actor,$rights,$worksheetMode);
}
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcPrintProfileRepository.php';
    $printProfileRepository=new \Brebo\Office\Calculation\OfficeCalcPrintProfileRepository($db);
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcUnitCatalog.php';
    $unitCatalog=new \Brebo\Office\Calculation\OfficeCalcUnitCatalog($db);
    require __DIR__.'/office-calc-document-bootstrap.php';
    require __DIR__.'/office-calc-ai-bootstrap.php';
    $csrf=$_COOKIE['office_project_csrf']??null;
    if (!is_string($csrf)||!preg_match('/^[a-f0-9]{64}$/D',$csrf)) {
        if ($method==='POST') $deny(403,'CSRF_COOKIE');
        $csrf=bin2hex(random_bytes(32));
        if (!setcookie('office_project_csrf',$csrf,['path'=>'/office-test','secure'=>true,'httponly'=>true,'samesite'=>'Strict'])) $deny(503);
    }
    if ($method==='POST') {
        $submitted=$_POST['csrf']??null;
        if (!is_string($submitted)||!hash_equals($csrf,$submitted)) $deny(403,'CSRF_MISMATCH');
        $action=(string)($_POST['action']??'save_line');
        if($action==='save_bouwcalc'){
        if(!$collaborationEnabled||$collaboration===null||$worksheetMode!=='save')$deny(403,'WORKSHEET_ACCESS');
        require_once dirname(__DIR__).'/src/Calculation/OfficeCalcWorksheetHttp.php';
        \Brebo\Office\Calculation\OfficeCalcWorksheetHttp::api($db,$draft,$actor,$rights,$worksheetMode);
    }
    if($action==='promote_external_revision'){
            if(!$collaborationEnabled||$collaboration===null)$deny(403,'COLLABORATION_REQUIRED');
            $selectedVersion=filter_var($_POST['source_version_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $expected=$_POST['expected_revision']??null;
            if(!is_int($selectedVersion)||!is_string($expected))$deny(400,'SOURCE_REVISION_INPUT');
            try{
                require_once dirname(__DIR__).'/src/Documents/OfficeArchiveUpload.php';
                require_once dirname(__DIR__).'/src/Calculation/OfficeCalcExternalRevisionPromoter.php';
                $uploads=new \Brebo\Office\Documents\OfficeArchiveUpload(getenv('OFFICE_CALC_PREVIEW_UPLOAD_ROOT')?:'');
                $promoted=(new \Brebo\Office\Calculation\OfficeCalcExternalRevisionPromoter($db))
                    ->promote($draft,$actor,$selectedVersion,$expected,$rights,$uploads);
                header('Location: '.$workbenchUrl.'?draft_id='.$draft.'&source_promoted=1&source_version='.$promoted['version_no'],true,303);exit;
            }catch(DomainException $error){
                http_response_code(409);exit(htmlspecialchars($error->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'));
            }catch(Throwable){
                http_response_code(503);exit('De bronrevisie kon niet worden omgezet. Er is niets gewijzigd.');
            }
        }
        if($action==='save_company_unit'){
            if(!$collaborationEnabled||!$unitCatalog->canManage((string)$actor))$deny(403,'UNIT_CATALOG_ADMIN');
            foreach(['unit_code','unit_label','unit_reason','expected_unit_revision'] as $name)
                if(!is_string($_POST[$name]??null))$deny(400,'UNIT_CATALOG_INPUT');
            $expected=filter_var($_POST['expected_unit_revision'],FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            if(!is_int($expected))$deny(400,'UNIT_CATALOG_INPUT');
            try{$saved=$unitCatalog->save((string)$actor,$_POST['unit_code'],$expected,$_POST['unit_label'],
                ($_POST['unit_active']??'')==='1',$_POST['unit_reason']);}
            catch(DomainException $e){http_response_code(409);exit(htmlspecialchars($e->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'));}
            header('Location: '.$workbenchUrl.'?draft_id='.$draft.'&manage_unit='.rawurlencode($saved['code']).'#calc-unit-management',true,303);exit;
        }
        if($action==='save_company_print_profile'){
            if(!$collaborationEnabled||!$printProfileRepository->canManage((string)$actor))$deny(403,'PRINT_PROFILE_ADMIN');
            foreach(['profile_key','profile_label','profile_reason','expected_profile_revision'] as $name)
                if(!is_string($_POST[$name]??null))$deny(400,'PRINT_PROFILE_INPUT');
            $expected=filter_var($_POST['expected_profile_revision'],FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            $columns=$_POST['profile_columns']??[];
            if(!is_int($expected)||!is_array($columns))$deny(400,'PRINT_PROFILE_INPUT');
            try{
                $saved=$printProfileRepository->save((string)$actor,$_POST['profile_key'],$expected,$_POST['profile_label'],$columns,
                    ($_POST['profile_details']??'')==='1',($_POST['profile_notes']??'')==='1',$_POST['profile_reason']);
            }catch(DomainException $e){http_response_code(409);exit(htmlspecialchars($e->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'));}
            header('Location: '.$workbenchUrl.'?draft_id='.$draft.'&manage_profile='.$saved['key'].'#calc-management',true,303);exit;
        }
        require __DIR__.'/office-calc-document-actions.php';
        require __DIR__.'/office-calc-ai-actions.php';
        if($action==='save_measured_conversion'){
            if(!$collaborationEnabled||$documentTakeoff===null)throw new DomainException('Maatvoeringomzetting is niet beschikbaar.');
            foreach(['line_id','geometry_basis','geometry_proposal_hash','expected_revision'] as $name)
                if(!is_string($_POST[$name]??null))throw new DomainException('Onvolledige bevestiging van het omrekenvoorstel.');
            $repo->saveMeasuredConversion($draft,$actor,$_POST['line_id'],$_POST['geometry_basis'],
                $_POST['geometry_proposal_hash'],$_POST['expected_revision'],$rights,$documentTakeoff);
            header('Location: '.$workbenchUrl.'?draft_id='.$draft.'&edit_line_id='.rawurlencode($_POST['line_id']),true,303);exit;
        }
        if($action==='preview_sheet_cutting'){
            if(!$collaborationEnabled||!is_array($_POST['sheet_cutting']??null))$deny(400,'SHEET_CUTTING_INPUT');
            $sheetCuttingSubmission=$_POST['sheet_cutting'];
        }
        if($action==='preview_profile_cutting'){
            if(!$collaborationEnabled||!is_array($_POST['profile_cutting']??null))$deny(400,'PROFILE_CUTTING_INPUT');
            $profileCuttingSubmission=$_POST['profile_cutting'];
        }
        if($action==='preview_ordered_tail'){
            require_once dirname(__DIR__).'/src/Calculation/OfficeCalcCommercialRepository.php';
            require_once dirname(__DIR__).'/src/Calculation/OfficeCalcOrderedTailInput.php';
            if(!$collaborationEnabled||!\Brebo\Office\Calculation\OfficeCalcCommercialRepository::available())$deny(403,'COMMERCIAL_PREVIEW_DISABLED');
            try{
                $submittedRows=$_POST['tail_rows']??[];
                if(!is_array($submittedRows)||count($submittedRows)>50||!array_is_list($submittedRows))throw new DomainException('Ongeldige staartregels.');
                foreach($submittedRows as $r)if(!is_array($r))throw new DomainException('Ongeldige staartregel.');
                $orderedTailRows=$submittedRows;
                $command=$_POST['tail_command']??'calculate';
                if(!is_string($command))throw new DomainException('Ongeldige actie.');
                if($command==='add'){
                    if(count($orderedTailRows)>=50)throw new DomainException('Maximaal 50 regels.');
                    $used=array_column($orderedTailRows,'id');$n=1;
                    while(in_array('s'.$n,$used,true))++$n;
                    $orderedTailRows[]=['id'=>'s'.$n,'label'=>'','type'=>'percentage','basis'=>'direct','percentage'=>'0'];
                }elseif(preg_match('/^(remove|up|down):([0-9]{1,2})$/D',$command,$m)){
                    $i=(int)$m[2];
                    if(!isset($orderedTailRows[$i]))throw new DomainException('Staartregel ontbreekt.');
                    if($m[1]==='remove')array_splice($orderedTailRows,$i,1);
                    else{
                        $j=$i+($m[1]==='up'?-1:1);
                        if(isset($orderedTailRows[$j]))[$orderedTailRows[$i],$orderedTailRows[$j]]=[$orderedTailRows[$j],$orderedTailRows[$i]];
                    }
                }elseif(!in_array($command,['calculate','save'],true))throw new DomainException('Ongeldige actie.');
                if($command!=='add'){
                    $rules=\Brebo\Office\Calculation\OfficeCalcOrderedTailInput::rules($orderedTailRows);
                    $tailRepo=new \Brebo\Office\Calculation\OfficeCalcCommercialRepository($db);
                    if($command==='save'){
                        $orderedTailPreview=$tailRepo->saveOrderedTailDraft($draft,$actor,$rules,$rights,(string)($_POST['expected_revision']??''));
                        $orderedTailSaved=true;
                    }else{
                        $orderedTailPreview=$tailRepo->previewOrderedTail($draft,$actor,$rules,$rights,(string)($_POST['expected_revision']??''));
                    }
                }
            }catch(DomainException $e){$orderedTailError=$e->getMessage();http_response_code(422);}
        }
        if(!in_array($action,['quantity_control','review_recipe_dwellings','review_recipe_geometry','preview_ordered_tail','preview_sheet_cutting','preview_profile_cutting'],true)){
        if($action==='move_calc_block'){
            require_once dirname(__DIR__).'/src/Calculation/OfficeCalcBlockOrderService.php';
            $headingId=$_POST['heading_id']??'';$blockKey=$_POST['block_key']??'';$beforeKey=$_POST['before_block_key']??'';
            if(!is_string($headingId)||($headingId!==''&&!ctype_digit($headingId))||!is_string($blockKey)||!is_string($beforeKey))throw new DomainException('Kies een geldig blok en een eindparagraaf.');
            (new \Brebo\Office\Calculation\OfficeCalcBlockOrderService($db))->move($draft,$actor,$blockKey,$beforeKey===''?null:$beforeKey,$headingId===''?null:(int)$headingId,$rights,(string)($_POST['expected_revision']??''));
            header('Location: '.$workbenchUrl.'?draft_id='.$draft.'#calc-block-order',true,303);exit;
        }
        if ($action==='save_line_properties') {
            $properties=$_POST;
            if(($properties['distribution_targets_present']??'')==='1'){
                if(isset($properties['distribution_targets'])&&!is_array($properties['distribution_targets']))throw new DomainException('Kies geldige doelparagrafen.');
                $properties['distribution_targets']=$properties['distribution_targets']??[];
            }
            $repo->saveLineProperties($draft,$actor,(string)($_POST['line_id']??''),$properties,$rights,(string)($_POST['expected_revision']??''));
            header('Location: '.$workbenchUrl.'?draft_id='.$draft.'#calc-data',true,303);exit;
        }
        if ($action==='add_heading') {
            $parentId=$_POST['parent_heading_id']??'';
            if(!is_string($parentId)||($parentId!==''&&!ctype_digit($parentId)))throw new DomainException('Kies een geldige bovenliggende groep.');
            $repo->addHeading($draft,$actor,(string)($_POST['code_system']??''),(string)($_POST['heading_code']??''),(string)($_POST['heading_title']??''),$rights,(string)($_POST['expected_revision']??''),$parentId===''?null:(int)$parentId);
            header('Location: '.$workbenchUrl.'?draft_id='.$draft.'#calc-headings',true,303);exit;
        }
        if (in_array($action,['rename_heading','remove_empty_heading'],true)) {
            $headingId=filter_var($_POST['heading_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!$collaborationEnabled||!is_int($headingId))throw new DomainException('Kies een geldige paragraaf.');
            if($action==='rename_heading'){
                foreach(['code_system','heading_code','heading_title'] as $field)
                    if(!is_string($_POST[$field]??null))throw new DomainException('Vul de paragraafgegevens in.');
                $repo->renameHeading($draft,$actor,$headingId,$_POST['code_system'],$_POST['heading_code'],$_POST['heading_title'],$rights,(string)($_POST['expected_revision']??''));
            }else{
                if(($_POST['confirmed']??'')!=='1')throw new DomainException('Bevestig het verwijderen van de lege paragraaf.');
                $repo->removeEmptyHeading($draft,$actor,$headingId,$rights,(string)($_POST['expected_revision']??''));
            }
            header('Location: '.$workbenchUrl.'?draft_id='.$draft.'#calc-data',true,303);exit;
        }
        if ($action==='assign_heading') {
            $headingId=$_POST['heading_id']??'';
            if(!is_string($headingId)||($headingId!==''&&!ctype_digit($headingId)))throw new DomainException('Kies een geldige hoofdgroep.');
            $repo->assignHeading($draft,$actor,(string)($_POST['line_id']??''),$headingId===''?null:(int)$headingId,$rights,(string)($_POST['expected_revision']??''));
            header('Location: '.$workbenchUrl.'?draft_id='.$draft.'#calc-headings',true,303);exit;
        }
        if ($action==='apply_housing_recipe_package') {
            if(!is_array($_POST['package']??null))throw new DomainException('Het woningtypepakket ontbreekt.');
            $result=$repo->applyApprovedHousingPackage($draft,$actor,$_POST['package'],$rights,(string)($_POST['expected_revision']??''),$materialSource);
            header('Location: '.$workbenchUrl.'?draft_id='.$draft.'&recipe_id='.rawurlencode($result['instances'][0]).'#calc-recipes',true,303);exit;
        }
        if ($action==='apply_glass_position') {
            $repo->applyGlassPosition($draft,$actor,$_POST,$rights,(string)($_POST['expected_revision']??''),$materialSource);
            header('Location: '.$workbenchUrl.'?draft_id='.$draft.'#calc-recipes',true,303);exit;
        }
        if ($action==='save_building_recipe') {
            $recipeId=$repo->saveBuildingRecipe($draft,$actor,(int)($_POST['element_id']??0),(int)($_POST['element_revision']??0),$_POST,$rights,(string)($_POST['expected_revision']??''),$materialSource);
            header('Location: '.$workbenchUrl.'?draft_id='.$draft.'&recipe_id='.rawurlencode($recipeId).'#calc-recipes',true,303);exit;
        }
        if (in_array($action,['save_commercial_defaults','save_recipe_overrides','save_line_overrides'],true)) {
            require_once dirname(__DIR__).'/src/Calculation/OfficeCalcCommercialRepository.php';
            $commercialRepository=new \Brebo\Office\Calculation\OfficeCalcCommercialRepository($db);
            $reason=is_string($_POST['reason']??null)?trim($_POST['reason']):'';
            $input=[];
            foreach(['ak','risk','profit','adjustment'] as $name){
                $raw=$_POST[$name]??'';
                if(!is_string($raw))throw new DomainException('Vul geldige percentages en een correctie in.');
                $input[$name]=str_replace(',','.',trim($raw));
            }
            if (\Brebo\Office\Calculation\OfficeCalcCommercialRepository::marginAvailable()) {
                foreach (['margin','method'] as $name) {
                    $raw=$_POST[$name]??'';
                    if(!is_string($raw))throw new DomainException('Ongeldige commerciële prijsopbouw.');
                    if($action==='save_commercial_defaults'||$name==='margin') {
                        $input[$name]=str_replace(',','.',trim($raw));
                    }
                }
            } elseif (isset($_POST['method']) || isset($_POST['margin'])) {
                throw new DomainException('De margemethode is nog niet vrijgegeven.');
            }
            if($action==='save_commercial_defaults') {
                $commercialRepository->saveDefaults($draft,$actor,$input,$rights,(string)($_POST['expected_revision']??''),$reason);
            } else {
                $overrides=array_intersect_key($input,array_flip(['ak','risk','profit','margin']));
                if ($action==='save_line_overrides') {
                    $line=filter_var($_POST['calculation_line_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    if (!is_int($line)) throw new DomainException('Ongeldige calculatieregel.');
                    $commercialRepository->saveLineOverrides($draft,$actor,$line,$overrides,$rights,(string)($_POST['expected_revision']??''),$reason);
                } else {
                    $commercialRepository->saveRecipeOverrides($draft,$actor,(string)($_POST['recipe_instance_id']??''),$overrides,$rights,(string)($_POST['expected_revision']??''),$reason);
                }
            }
            header('Location: '.$workbenchUrl.'?draft_id='.$draft.'#calc-tail',true,303);exit;
        }
        if ($action==='review_deal_revision') {
            require_once dirname(__DIR__).'/src/Calculation/OfficeCalcDealRevisionGuard.php';
            (new \Brebo\Office\Calculation\OfficeCalcDealRevisionGuard($db))->review($draft,$actor,(int)($_POST['deal_revision']??0),$rights);
            header('Location: /office-test/calculatie?draft_id='.$draft, true, 303);
            exit;
        }
        if ($action==='apply_montage_recipe') {
            try {
                $repo->applyMontageRecipe($draft,$actor,(int)($_POST['element_id']??0),(int)($_POST['element_revision']??0),$_POST,$rights,(string)($_POST['expected_revision']??''));
            } catch (DomainException $error) {
                http_response_code(409);
                header('Content-Type: text/html; charset=utf-8');
                echo '<p role="alert">'.htmlspecialchars($error->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p><a href="'.$workbenchUrl.'?draft_id='.$draft.'">Terug naar calculatie</a>';
                exit;
            }
            header('Location: '.$workbenchUrl.'?draft_id='.$draft,true,303);
            exit;
        }
    if($method==='POST'&&$action==='save_labor_rate'){
        if($laborRateCatalog===null)$deny(503,'LABOR_RATE_CATALOG_DISABLED');
        if($collaboration===null||!$collaboration->owns($actor,$draft))$deny(403,'LABOR_RATE_ADMIN_REQUIRED');
        $laborRateCatalog->save((string)($_POST['rate_code']??''),(string)($_POST['rate_description']??''),str_replace(',','.',(string)($_POST['rate_hourly']??'')),isset($_POST['rate_active']));
        header('Location: '.$workbenchUrl.'?draft_id='.$draft,true,303);exit;
    }
        if($action==='add_material'){
            if($materialWarning!=='')$deny(503,'PRICE_SOURCE_UNAVAILABLE');
            if($collaboration===null||$materialSource===null)throw new DomainException('Geen materiaalrecht.');
            $articleId=filter_var($_POST['supplier_article_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$priceId=filter_var($_POST['price_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $materialQuantity=str_replace(',','.',trim((string)($_POST['material_quantity']??'1')));
            if(!is_int($articleId)||!is_int($priceId)||!preg_match('/^[0-9]{1,6}(?:\\.[0-9]{1,4})?$/D',$materialQuantity)||bccomp($materialQuantity,'0',4)<=0)$deny(400,'INVALID_MATERIAL');
            $source=$materialSource->choose($operator->operatorId,$articleId,$priceId,(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d'));
            $targetLine=trim((string)($_POST['material_line_id']??''));
            if($targetLine!==''&&!preg_match('/^[a-zA-Z0-9_-]{1,60}$/D',$targetLine))$deny(400,'INVALID_LINE_ID');
            if($targetLine!==''){
                $existing=array_values(array_filter($repo->list($draft,$actor,$rights),static fn(array $line):bool=>(string)$line['line_id']===$targetLine));
                if(count($existing)!==1)$deny(404,'LINE_NOT_FOUND');
                if((string)$existing[0]['cost_type']!=='material')$deny(400,'NOT_MATERIAL_LINE');
            }
            require_once dirname(__DIR__).'/src/Calculation/OfficeCalcRecipeMaterialWriter.php';
            (new \Brebo\Office\Calculation\OfficeCalcRecipeMaterialWriter($repo,$materialSource))->save(
                $draft,$actor,$targetLine!==''?$targetLine:bin2hex(random_bytes(12)),
                (string)($_POST['expected_revision']??''),$rights,
                $articleId,$priceId,
                (new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d'),
                $materialQuantity,(string)$source['unit']
            );
            header('Location: '.$workbenchUrl.'?draft_id='.$draft,true,303);exit;
        }
        if($collaboration!==null&&in_array($action,['grant','remove','checkpoint'],true)){
            $expected=(string)($_POST['expected_revision']??'');
            if($action==='checkpoint')$collaboration->checkpoint($draft,$actor,(string)($_POST['reason']??''),$expected,$rights);
            else{
                $target=filter_var($_POST['operator_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if(!is_int($target))throw new DomainException('Kies een geldige Office-gebruiker.');
                $collaboration->grant($draft,$actor,$target,$action==='remove',$expected,$rights);
            }
            header('Location: '.$workbenchUrl.'?draft_id='.$draft,true,303);exit;
        }
        if ($action==='delete_line' && $collaborationEnabled && ($_POST['confirmed']??'')==='1') {
            $repo->remove($draft,$actor,(string)($_POST['line_id']??''),(string)($_POST['expected_revision']??''),(string)($_POST['reason']??''),$rights);
            header('Location: '.$workbenchUrl.'?draft_id='.$draft,true,303);exit;
        }
        if($action!=='save_line')throw new DomainException('Onbekende calculatieactie.');
        $lineId=(string)($_POST['line_id']??'');
        $newLine=$lineId==='';
        $costKinds=['labor','material','equipment','subcontract','other'];
        // Native worksheet entry records all five amounts. The stored line code
        // remains a compatibility identity, not a required accounting choice.
        if($collaborationEnabled&&$newLine&&($_POST['combined_entry']??'')==='1'){
            $primary=(string)($_POST['cost_type']??'labor');
            if(!in_array($primary,$costKinds,true))$deny(400,'INVALID_COMPONENT');
            $suppliedLabor=trim((string)($_POST['labor_norm']??''))!==''||trim((string)($_POST['labor_hours']??''))!==''
                ||trim((string)($_POST['labor_hourly_rate']??''))!==''||trim((string)($_POST['labor_rate_code']??''))!=='';
            $suppliedLoss=trim((string)($_POST['material_loss_percent']??''))!=='';
            if($suppliedLabor)$primary='labor';
            elseif($suppliedLoss)$primary='material';
            else {
                $entered=[];
                foreach($costKinds as $kind){
                    $value=$_POST['component_'.$kind]??null;
                    if(is_string($value)&&preg_match('/^[0-9]{1,8}(?:[.,][0-9]{1,4})?$/D',trim($value))
                        &&bccomp(str_replace(',','.',trim($value)),'0',4)>0)$entered[]=$kind;
                }
                if($entered!==[]&&!in_array($primary,$entered,true))$primary=$entered[0];
            }
            $_POST['cost_type']=$primary;
        }
        if ($lineId==='') $lineId=bin2hex(random_bytes(12));
        if($collaborationEnabled&&!$newLine&&($_POST['worksheet_entry']??'')==='1'){
            $current=null;
            foreach($lines as $candidate)if($candidate['line_id']===$lineId){$current=$candidate;break;}
            if($current===null)throw new DomainException('De op te slaan calculatieregel bestaat niet meer.');
            if(trim((string)($_POST['unit']??''))!==$current['unit']){
                if(str_starts_with($lineId,'rcp-')||($current['quantity_source_ref']??'')!==''||$current['building_element_id']!==null
                    ||$current['price_source_type']!=='manual'||$current['rule_type']!=='normal'||$current['actual_quantity']!==null
                    ||$current['material_loss_percent']!==null||$current['extra_labor_hours']!==null||($current['component_adjustment']??null)!==null){
                    throw new DomainException('Wijzig de eenheid via de gekoppelde bron of het recept; deze regel is niet vrij om te rekenen.');
                }
                $unchanged=static function(mixed $raw,mixed $stored):bool {
                    if(!is_string($raw))return false;
                    $raw=str_replace(',','.',trim($raw));
                    if($stored===null)return $raw==='';
                    return preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D',$raw)===1&&bccomp($raw,(string)$stored,4)===0;
                };
                if(!$unchanged($_POST['quantity']??null,$current['quantity_decimal'])
                    ||(string)($_POST['cost_type']??'')!==$current['cost_type']
                    ||trim((string)($_POST['material_loss_percent']??''))!==''
                    ||trim((string)($_POST['extra_labor_hours']??''))!==''){
                    throw new DomainException('Wijzig bij een eenheidsomzetting eerst uitsluitend de eenheid.');
                }
                foreach($costKinds as $kind)if(!$unchanged($_POST['component_'.$kind]??null,$current['cost_components'][$kind])){
                    throw new DomainException('Sla de gewijzigde prijzen op vóór de eenheidsomzetting.');
                }
                require_once dirname(__DIR__).'/src/Calculation/OfficeCalcWorksheetUnitConversion.php';
                $converted=\Brebo\Office\Calculation\OfficeCalcWorksheetUnitConversion::convert($current['unit'],trim((string)$_POST['unit']),$current['quantity_decimal'],$current['cost_components']);
                if($current['labor_driver']!==null){
                    foreach(['labor_hours','labor_norm','labor_hourly_rate'] as $name)if(!$unchanged($_POST[$name]??null,$current[$name])){
                        throw new DomainException('Sla de gewijzigde arbeidswaarden op vóór de eenheidsomzetting.');
                    }
                    if((string)($_POST['labor_rate_code']??'')!==(string)$current['labor_rate_code']||($_POST['refresh_labor_rate']??'')==='1'){
                        throw new DomainException('Sla het gewijzigde tarief op vóór de eenheidsomzetting.');
                    }
                    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcLaborNorm.php';
                    $norm=\Brebo\Office\Calculation\OfficeCalcLaborNorm::calculate($converted['quantity'],'hours',$current['labor_hours'],$current['labor_hourly_rate']);
                    if(bccomp($norm['labor_unit_cost'],$converted['components']['labor'],4)!==0
                        ||bccomp(bcmul($norm['norm'],$converted['quantity'],8),$current['labor_hours'],8)!==0){
                        throw new DomainException('De arbeidseenheidsnorm kan niet exact worden omgerekend.');
                    }
                    $_POST['labor_driver']='hours';
                }else {
                    foreach(['labor_norm','labor_hours','labor_hourly_rate','labor_rate_code'] as $field)
                        if(trim((string)($_POST[$field]??''))!=='')throw new DomainException('Sla de arbeidsnorm op vóór de eenheidsomzetting.');
                }
                $_POST['quantity']=$converted['quantity'];
                foreach($converted['components'] as $kind=>$amount)$_POST['component_'.$kind]=$amount;
                $_POST['reason']='Exacte eenheidsomzetting '.$current['unit'].' → '.trim((string)$_POST['unit']);
            }
        }

        $exactQuantity=null;$exactUnitCost=null;$unit=null;
        if($collaborationEnabled){
            $exactQuantity=str_replace(',','.',trim((string)($_POST['quantity']??'')));
            // Stored quantities can have more trailing zeroes than the two-decimal input scale.
            // Remove insignificant zeroes without rounding any nonzero digit.
            if(preg_match('/^[0-9]+\\.[0-9]+$/D',$exactQuantity))$exactQuantity=rtrim(rtrim($exactQuantity,'0'),'.');
            if(!preg_match('/^[0-9]{1,6}(?:\\.[0-9]{1,4})?$/D',$exactQuantity))$deny(400,'QUANTITY_FORMAT');
            if(bccomp($exactQuantity,'0',4)<=0)$deny(400,'QUANTITY_NONPOSITIVE');
            $quantity=1;$unit=trim((string)($_POST['unit']??''));
        }else $quantity=filter_var($_POST['quantity']??null,FILTER_VALIDATE_INT);
        // Legacy callers use cents; reviewed native inputs preserve four decimal places.
        $price=$_POST['unit_price_eur']??null;
        // Inline component editing has its own authoritative cost inputs.
        // Validate those first and derive the unit price rather than trusting
        // a redundant, possibly stale display field.
        if($collaborationEnabled&&isset($_POST['component_labor'])){
            $primary=(string)($_POST['cost_type']??'');
            $price=$_POST['component_'.$primary]??null;
        }
        if (!is_string($price)) $deny(400,'PRICE_MISSING');
        $price=trim(str_replace(',', '.', $price));
        // Existing decimal values may contain storage-scale trailing zeroes.
        // Strip only insignificant zeroes; never round a non-zero digit.
        if (preg_match('/^[0-9]+\\.[0-9]+$/D', $price)) {
            $price=rtrim(rtrim($price, '0'), '.');
        }
        if (!preg_match($collaborationEnabled?'/^[0-9]{1,8}(?:\\.[0-9]{1,4})?$/D':'/^(?:0|[1-9][0-9]{0,9})(?:\\.[0-9]{1,2})?$/D',$price)) $deny(400,'PRICE_FORMAT');
        [$whole,$fraction]=array_pad(explode('.',$price,2),2,'');
        $cost=((int)$whole)*100+(int)substr(str_pad($fraction,2,'0'),0,2);
        if($collaborationEnabled)$exactUnitCost=$price;
        if (!is_int($quantity)||$quantity<1) $deny(400,'QUANTITY_LEGACY_INVALID');
        // Optional adjustments are calculated only on new lines. Source quantities in Gebouwen are never written.
        $adjustmentReason='';$adjustmentMetadata=null;$componentAdjustment=null;$loss='';$extra='';
        $componentMode=($_POST['component_adjustment_mode']??null)==='1';
        if($componentMode&&(!$componentEditorEnabled||!isset($_POST['component_labor'])||!($newLine?($_POST['combined_entry']??null)==='1':($_POST['worksheet_entry']??null)==='1')))throw new DomainException('Componentcorrecties vereisen het geautoriseerde werkblad.');
        if($collaborationEnabled&&getenv('OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED')!=='enabled'&&(
            trim((string)($_POST['material_loss_percent']??''))!==''||
            trim((string)($_POST['extra_labor_hours']??''))!==''))$deny(400,'ADJUSTMENT_SCHEMA_UNVERIFIED');
        if($collaborationEnabled){
            $loss=trim(str_replace(',','.',(string)($_POST['material_loss_percent']??'')));
            $extra=trim(str_replace(',','.',(string)($_POST['extra_labor_hours']??'')));
            if($loss===''&&$extra===''&&trim((string)($_POST['line_id']??''))!==''&&getenv('OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED')==='enabled'){
                $adjustmentMetadata=['net_quantity'=>$exactQuantity,'material_loss_percent'=>null,'extra_labor_hours'=>null];
                $adjustmentReason='Nettohoeveelheid opnieuw vastgesteld zonder correctie';
            }
            if(!$componentMode&&($loss!==''||$extra!=='')){
                // These legacy adjustments scale the canonical row quantity.
                // Never multiply unrelated cost columns of a combined activity.
                if(isset($_POST['component_labor'])){
                    $adjustedKind=$loss!==''?'material':'labor';
                    foreach($costKinds as $kind){
                        if($kind===$adjustedKind)continue;
                        $amount=str_replace(',','.',trim((string)($_POST['component_'.$kind]??'')));
                        if(preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D',$amount)&&bccomp($amount,'0',4)!==0)
                            throw new DomainException('Gebruik voor deze bestaande hoeveelheidsbewerking een aparte materiaal- of arbeidsregel. Andere kosten mogen niet meestijgen.');
                    }
                }
                require_once dirname(__DIR__).'/src/Calculation/OfficeCalcQuantityAdjustments.php';
                if($loss!==''&&$extra!=='')$deny(400,'ADJUSTMENT_CONFLICT');
                if($loss!==''){
                    if((string)($_POST['cost_type']??'')!=='material')$deny(400,'ADJUSTMENT_TYPE');
                    if(!preg_match('/^[0-9]{1,3}(?:\\.[0-9]{1,2})?$/D',$loss)||bccomp($loss,'100',2)>0)$deny(400,'INVALID_MATERIAL_LOSS');
                    $calc=\Brebo\Office\Calculation\OfficeCalcQuantityAdjustments::material($exactQuantity,$loss,$price);
                    $adjustmentReason='Netto '.$calc['net_quantity'].' + '.$loss.'% materiaalverlies = '.$calc['gross_quantity'].' '.$unit;
                    $exactQuantity=$calc['gross_quantity'];
                    $adjustmentMetadata=['net_quantity'=>$calc['net_quantity'],'material_loss_percent'=>$loss,'extra_labor_hours'=>null];
                }else{
                    if((string)($_POST['cost_type']??'')!=='labor')$deny(400,'ADJUSTMENT_TYPE');
                    if($unit!=='uur'||!preg_match('/^[0-9]{1,6}(?:\\.[0-9]{1,2})?$/D',$extra))$deny(400,'INVALID_EXTRA_HOURS');
                    $calc=\Brebo\Office\Calculation\OfficeCalcQuantityAdjustments::labor($exactQuantity,$extra,$price);
                    $adjustmentReason='Basis '.$calc['base_hours'].' + '.$extra.' extra uren = '.$calc['total_hours'].' uur';
                    $exactQuantity=$calc['total_hours'];
                    $adjustmentMetadata=['net_quantity'=>$calc['base_hours'],'material_loss_percent'=>null,'extra_labor_hours'=>$extra];
                }
            }
        }
        if($laborRateCatalog!==null&&trim((string)($_POST['labor_rate_code']??''))!==''){
            $rateCode=(string)$_POST['labor_rate_code'];
            $storedLabor=null;
            foreach($lines as $storedLine)if((string)$storedLine['line_id']===$lineId)$storedLabor=$storedLine;
            if(is_array($storedLabor)&&(string)($storedLabor['labor_rate_code']??'')===$rateCode&&($_POST['refresh_labor_rate']??'')!=='1'){
                // Editing quantities preserves the already reviewed hourly snapshot.
                $selectedRate=['code'=>$rateCode,'hourly_rate'=>(string)$storedLabor['labor_hourly_rate']];
                $submittedHourly=str_replace(',','.',trim((string)($_POST['labor_hourly_rate']??'')));
                if($submittedHourly!==''&&!preg_match('/^[0-9]{1,6}(?:\\.[0-9]{1,4})?$/D',$submittedHourly))throw new DomainException('Vul een geldig uurtarief in.');
                if($submittedHourly!==''&&bccomp($submittedHourly,(string)$selectedRate['hourly_rate'],4)!==0)$selectedRate=['code'=>'','hourly_rate'=>$submittedHourly];
            }else $selectedRate=$laborRateCatalog->resolve($rateCode);
            $_POST['labor_hourly_rate']=(string)$selectedRate['hourly_rate'];
        }
        $canStoreLabor=(string)($_POST['cost_type']??'')==='labor'||($collaborationEnabled&&isset($_POST['component_labor']));
        if(trim((string)($_POST['labor_norm']??''))!==''||trim((string)($_POST['labor_hours']??''))!==''){
            if(getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')!=='enabled'||!$canStoreLabor||trim((string)($_POST['labor_hourly_rate']??''))==='')$deny(400,'LABOR_INPUT_INCOMPLETE');
        }
        $labor=null;
        if(getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled'&&$canStoreLabor&&trim((string)($_POST['labor_hourly_rate']??''))!==''){
            if(!$collaborationEnabled||(!$componentMode&&($loss!==''||$extra!=='')))$deny(400,'LABOR_NOT_AVAILABLE');
            require_once dirname(__DIR__).'/src/Calculation/OfficeCalcLaborNorm.php';
            $driver=(string)($_POST['labor_driver']??'norm');
            $input=str_replace(',','.',trim((string)($_POST[$driver==='hours'?'labor_hours':'labor_norm']??'')));
            $rate=str_replace(',','.',trim((string)($_POST['labor_hourly_rate']??'')));
            $labor=\Brebo\Office\Calculation\OfficeCalcLaborNorm::calculate($exactQuantity,$driver,$input,$rate);
            $labor['input']=$input;
            $labor['rate_code']=$selectedRate['code']??'';
            if((string)($_POST['cost_type']??'')==='labor'){
                $exactUnitCost=$labor['labor_unit_cost'];
                $cost=(int)bcdiv(bcmul($exactUnitCost,'100',4),'1',0);
            }
            $adjustmentReason='Arbeid '.$labor['hours'].' uur, norm '.$labor['norm'].', tarief '.$labor['hourly_rate'].' (leidend '.$driver.')';
        }
        if(getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled'&&$collaborationEnabled&&$labor===null){
            foreach($repo->list($draft,$actor,$rights) as $existingLabor){
                if((string)$existingLabor['line_id']===$lineId&&($existingLabor['labor_driver']??null)!==null)
                    throw new DomainException('Arbeidsregel vereist norm/uren en tarief; bestaande waarden worden niet gewist.');
            }
        }
        $components=null;
        if($collaborationEnabled&&isset($_POST['component_labor'])){
            $components=[];
            foreach(['labor','material','equipment','subcontract','other'] as $kind){
                $raw=$_POST['component_'.$kind]??null;
                if(!is_string($raw))$deny(400,'INVALID_COMPONENT');
                $amount=str_replace(',','.',trim($raw));
                if(!preg_match('/^[0-9]{1,8}(?:\\.[0-9]{1,4})?$/D',$amount))$deny(400,'INVALID_COMPONENT');
                $components[$kind]=$amount;
            }
            $primary=(string)($_POST['cost_type']??'');
            if(!isset($components[$primary]))$deny(400,'INVALID_COMPONENT');
            if ($labor!==null) $components['labor']=$labor['labor_unit_cost'];
            $exactUnitCost=$components[$primary];
        }
        if($componentMode){
            $base=\Brebo\Office\Calculation\OfficeCalcComponentAdjustments::apply($exactQuantity,$components,$labor,$loss,$extra);
            $prior=null;
            foreach($lines as $line)if($line['line_id']===$lineId){$prior=$line['component_adjustment']??null;break;}
            if($base['metadata']!==null||$prior!==null){
                $components=$base['components'];$labor=$base['labor'];
                $componentAdjustment=$base['metadata']??[];
                $exactUnitCost=$components[(string)$_POST['cost_type']];
                $cost=(int)bcdiv(bcmul($exactUnitCost,'100',4),'1',0);
                $adjustmentMetadata=['net_quantity'=>$exactQuantity,'material_loss_percent'=>null,'extra_labor_hours'=>null];
                $adjustmentReason=($adjustmentReason!==''?$adjustmentReason.' | ':'').'Componentcorrectie: alleen materiaalverlies '.($base['metadata']['material_loss_percent']??'0').'% en extra arbeid '.($base['metadata']['extra_labor_hours']??'0').' uur.';
            }
        }
        $buildingElementId=null;$buildingElementRevision=null;
        if(($_POST['building_element_id']??'')!==''){
            $buildingElementId=filter_var($_POST['building_element_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $buildingElementRevision=filter_var($_POST['building_element_revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!is_int($buildingElementId)||!is_int($buildingElementRevision))$deny(400,'INVALID_ELEMENT');
            // Never trust the browser's building context: bind the element to this draft's Deal.
            $sourceBuildingId=filter_var($_POST['source_building_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!is_int($sourceBuildingId)||getenv('OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED')!=='enabled'
                ||getenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED')!=='enabled')$deny(409,'BUILDING_CONTEXT');
            $elementScope=$db->prepare('SELECT 1 FROM office_building_elements e
                JOIN office_crm_deal_buildings b ON b.building_id=e.building_id
                JOIN office_calc_crm_drafts d ON d.opportunity_id=b.opportunity_id
                LEFT JOIN office_housing_types h ON h.id=e.housing_type_id AND h.building_id=e.building_id
                WHERE d.id=? AND e.id=? AND e.building_id=? AND e.revision=?
                AND (e.housing_type_id IS NULL OR h.id IS NOT NULL) LIMIT 1');
            $elementScope->execute([$draft,$buildingElementId,$sourceBuildingId,$buildingElementRevision]);
            if(!$elementScope->fetchColumn())$deny(409,'ELEMENT_SCOPE');
        }
        $newHeadingId=null;
        if(($_POST['new_heading_id']??'')!==''){
            $newHeadingId=filter_var($_POST['new_heading_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!$collaborationEnabled||!is_int($newHeadingId))throw new DomainException('Kies een geldige eindparagraaf.');
        }
        $repo->save($draft,$actor,$lineId,(string)($_POST['cost_type']??''),(string)($_POST['description']??''),
            $quantity,$cost,null,$rights,$collaborationEnabled?(string)($_POST['expected_revision']??''):null,(string)($_POST['reason']??'Calculatieregel gewijzigd').($adjustmentReason!==''?' | '.$adjustmentReason:''),$exactQuantity,$exactUnitCost,$unit,null,$adjustmentMetadata,$labor,$components,$buildingElementId,$buildingElementRevision,$sourceBuildingId??null,null,$newHeadingId,$componentAdjustment);
        header('Location: '.$workbenchUrl.'?draft_id='.$draft,true,303);exit;
        }
    }
    $lines=$repo->list($draft,$actor,$rights);
    $revisionQuery=$db->prepare('SELECT d.crm_revision,o.revision,d.opportunity_id FROM office_calc_crm_drafts d JOIN office_crm_opportunities o ON o.id=d.opportunity_id WHERE d.id=?');
    $revisionQuery->execute([$draft]);
    $dealRevisionState=$revisionQuery->fetch(PDO::FETCH_ASSOC);
    $dealRevisionReviewed=false;
    if (is_array($dealRevisionState) && (int)$dealRevisionState['crm_revision'] !== (int)$dealRevisionState['revision']) {
        try {
            $reviewQuery=$db->prepare('SELECT 1 FROM office_calc_deal_revision_reviews WHERE draft_id=? AND deal_revision=? LIMIT 1');
            $reviewQuery->execute([$draft,(int)$dealRevisionState['revision']]);
            $dealRevisionReviewed=(bool)$reviewQuery->fetchColumn();
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') throw $error;
            $reviewSchemaMissing = true;
        }
    }
} catch (\Brebo\Office\Calculation\OfficeCalcDraftConflict $error) {if (($_SERVER['HTTP_X_CALC_GRID']??'')==='1') {http_response_code(409);exit($error->getMessage());}http_response_code(409);$conflict=$error->getMessage();}
catch (DomainException $error) {
    if(!$writeAuthorized)$deny(403,'DRAFT_ACCESS');
    if (($_SERVER['HTTP_X_CALC_GRID']??'')==='1') {http_response_code(422);header('Content-Type: text/plain; charset=utf-8');exit($error->getMessage());}
    http_response_code(422);$actionError=$error->getMessage();
}
catch (PDOException) { $deny(503,'DATABASE'); }
catch (Throwable) { $deny(503,'RUNTIME'); }
$calcDealBuildings=[];
$calcDealBuildingNotice='Gebouwgegevens nog niet beschikbaar.';
if(getenv('OFFICE_CALC_BUILDING_CONTEXT_ENABLED')==='enabled'){
    try{
        $dealQuery=$db->prepare('SELECT opportunity_id FROM office_calc_crm_drafts WHERE id=?');
        $dealQuery->execute([$draft]);
        $dealId=(int)$dealQuery->fetchColumn();
        if($dealId>0){
            require_once dirname(__DIR__).'/src/Calculation/OfficeCalcDealBuildingResolver.php';
            require_once dirname(__DIR__).'/src/Project/OfficeCalcBuildingTruthReader.php';
            $verified=getenv('OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED')==='enabled';
            $buildingIds=(new \Brebo\Office\Calculation\OfficeCalcDealBuildingResolver($db,$verified))->resolveAll($dealId);
            $reader=new \Brebo\Office\Project\OfficeCalcBuildingTruthReader($db);
            foreach($buildingIds as $buildingId){
                $building=$reader->forBuilding($buildingId);
                if($building===null) throw new RuntimeException('Building missing');
                $calcDealBuildings[]=$building;
            }
            $calcDealBuildingNotice=$calcDealBuildings===[]?'Geen eenduidige gebouwen gekoppeld aan deze deal.':'';
        }
    }catch(Throwable){$calcDealBuildings=[];$calcDealBuildingNotice='Gebouwgegevens konden niet worden gelezen.';}
}
$buildingElements=[];$buildingElementsNotice='Bouwdelenregister nog niet vrijgegeven.';
if($calcDealBuildings!==[] && getenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED')==='enabled'){
    try{
        require_once dirname(__DIR__).'/src/Project/OfficeBuildingElementRepository.php';
        $elementRepository=new \Brebo\Office\Project\OfficeBuildingElementRepository($db);
        foreach($calcDealBuildings as $building){
            foreach($elementRepository->forBuilding((int)$building['building_id']) as $entry){
                $entry['source_building_name']=$building['name'];
                $entry['source_building_id']=(int)$building['building_id'];
                $buildingElements[$entry['classification_code']][]=$entry;
            }
        }
        $buildingElementsNotice=$buildingElements===[]?'Geen bouwdelen geregistreerd.':'Bouwdelen per gekoppeld gebouw; hoeveelheden zijn brongegevens.';
    }catch(Throwable){
        $buildingElements=[];
        $buildingElementsNotice='Bouwdelen konden niet worden gelezen.';
    }
}
$calcHeadings=[];$calcHeadingWarning='';
if(getenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED')==='enabled'){
    try{
        require_once dirname(__DIR__).'/src/Calculation/OfficeCalcHeadingRepository.php';
        $versionQuery=$db->prepare('SELECT v.id FROM office_calc_crm_drafts d JOIN calculations c ON c.office_calculation_id=d.calculation_id JOIN calculation_versions v ON v.calculation_id=c.id WHERE d.id=? AND d.project_id IS NULL AND c.office_project_id IS NULL AND v.status<>\'external_history\' ORDER BY v.version_no DESC LIMIT 1');
        $versionQuery->execute([$draft]);
        $headingVersion=$versionQuery->fetchColumn();
        if($headingVersion!==false)$calcHeadings=(new \Brebo\Office\Calculation\OfficeCalcHeadingRepository($db))->list((int)$headingVersion);
    }catch(Throwable){$calcHeadingWarning='Hoofdgroepen zijn tijdelijk niet beschikbaar.';}
}
$expectedRevision='';$history=[];$members=[];$eligible=[];$auditDetail=null;$canManageCollaborators=false;$comparison=null;$comparisonError='';
if($collaboration!==null){
    try{
        $workspace=$collaboration->read($draft,$actor,$rights,$repo);$lines=$workspace['lines'];$expectedRevision=$workspace['token'];
        $history=$collaboration->history($draft,$actor,$rights);$members=$collaboration->members($draft);$canManageCollaborators=$collaboration->owns($actor,$draft);
        if($canManageCollaborators)$eligible=$db->query('SELECT id,username FROM office_operator_accounts WHERE active=1 AND can_edit_crm=1 ORDER BY username,id LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
        if(isset($_GET['change_id'])){
            $changeId=filter_var($_GET['change_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!is_int($changeId))$deny(400,'INVALID_CHANGE');
            $auditDetail=$collaboration->detail($draft,$actor,$changeId,$rights);if($auditDetail===null)$deny(404,'CHANGE_NOT_FOUND');
        }
    }catch(DomainException){$deny(403,'DRAFT_ACCESS');}catch(Throwable){$deny(503,'HISTORY_UNAVAILABLE');}
    try{
        require_once dirname(__DIR__).'/src/Calculation/OfficeCalcDraftComparison.php';
        $comparison=(new \Brebo\Office\Calculation\OfficeCalcDraftComparison($db))->read($draft,$actor,$rights,is_string($_GET['compare_from']??null)?$_GET['compare_from']:null,is_string($_GET['compare_to']??null)?$_GET['compare_to']:null,max(1,(int)($_GET['compare_page']??1)),max(1,(int)($_GET['compare_reference_page']??1)),is_string($_GET['compare_reference_search']??null)?$_GET['compare_reference_search']:'');
    }catch(DomainException $error){$comparisonError=$error->getMessage();}catch(Throwable){$comparisonError='De vergelijking is tijdelijk niet beschikbaar.';}
}
if($materialSource!==null){
    $query=$_GET['material_q']??$_POST['material_q']??'';$materialQuery=is_string($query)?mb_substr(trim($query),0,120):'';
    try{if($materialQuery!=='')$materialRows=$catalog->search($materialQuery,null,(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d'),reviewedOnly:true);}catch(Throwable){$materialWarning='De prijslijst is tijdelijk niet beschikbaar. Probeer de materiaalkeuze later opnieuw.';}
    $materialRows=array_slice($materialRows,0,50);
}
if($collaboration!==null && $repo::recipesAvailable()){
    try{$recipeGroups=$repo->recipeGroups($draft,$actor,$rights);}catch(DomainException $error){$actionError=$error->getMessage();}catch(Throwable){$actionError='Recepten zijn tijdelijk niet beschikbaar.';}
}
if($collaboration!==null && getenv('OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED')==='enabled'){
    try{
        require_once dirname(__DIR__).'/src/Calculation/OfficeCalcCommercialRepository.php';
        $commercial=(new \Brebo\Office\Calculation\OfficeCalcCommercialRepository($db))->read($draft,$actor,$rights);
    }catch(DomainException $error){$actionError=$error->getMessage();}catch(Throwable){$actionError='De commerciële opbouw is tijdelijk niet beschikbaar.';}
}
$ruleSummary=null;
if($repo::linePropertiesAvailable()){
    try{$ruleSummary=$repo->ruleSummary($draft,$actor,$rights);}catch(DomainException $error){$actionError=$error->getMessage();}catch(Throwable){$actionError='Regeleigenschappen zijn tijdelijk niet beschikbaar.';}
}
$typedQuantitySource=null;$quantityControlComparison=null;$quantityControlError='';$quantityRequestValues=[];$quantityRequestReference='Aanvraag';
try{
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcTypedQuantitySource.php';
    $typedQuantitySource=(new \Brebo\Office\Calculation\OfficeCalcTypedQuantitySource($db))->forDraft($draft,$actor,$rights);
    if($method==='POST'&&($_POST['action']??'')==='quantity_control'){
        $quantityRequestValues=is_array($_POST['quantity_request']??null)?$_POST['quantity_request']:[];
        $quantityRequestReference=is_string($_POST['quantity_request_reference']??null)?trim($_POST['quantity_request_reference']):'';
        $quantityHash=$_POST['quantity_source_hash']??null;
        if(!is_string($quantityHash)||!hash_equals($typedQuantitySource['source_hash'],$quantityHash))throw new DomainException('De gebouwbron is intussen gewijzigd. Controleer de actuele hoeveelheden en vergelijk opnieuw.');
        $requestRows=\Brebo\Office\Calculation\OfficeCalcQuantityControl::submissionRows($typedQuantitySource['lines'],$quantityRequestValues,$quantityRequestReference);
        $quantityControlComparison=\Brebo\Office\Calculation\OfficeCalcQuantityControl::compare($requestRows,$typedQuantitySource['lines']);
    }
}catch(DomainException $error){$quantityControlError=$error->getMessage();if($method==='POST'&&($_POST['action']??'')==='quantity_control')http_response_code(422);}catch(Throwable){$quantityControlError='De hoeveelhedencontrole is tijdelijk niet beschikbaar.';if($method==='POST'&&($_POST['action']??'')==='quantity_control')http_response_code(503);}
$calcBlockOrder=null;$calcBlockOrderError='';
try{
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcBlockOrderService.php';
    if(\Brebo\Office\Calculation\OfficeCalcBlockOrderService::available())$calcBlockOrder=(new \Brebo\Office\Calculation\OfficeCalcBlockOrderService($db))->blocks($draft,$actor,$rights);
}catch(DomainException $error){$calcBlockOrderError=$error->getMessage();}catch(Throwable){$calcBlockOrderError='De blokvolgorde is tijdelijk niet beschikbaar.';}
$editId=filter_input(INPUT_GET,'edit_line_id',FILTER_UNSAFE_RAW);
$edit=null;
if (is_string($editId) && preg_match('/^[a-zA-Z0-9_-]{1,60}$/D',$editId)) {
    foreach ($lines as $existingLine) {
        if (hash_equals((string)$existingLine['line_id'],$editId)) {
            $edit=$existingLine;
            break;
        }
    }
}
if(($conflict!==''||$actionError!=='')&&($_POST['action']??'save_line')==='save_line'){
    $edit=['line_id'=>$lineId??(string)($_POST['line_id']??''),'description'=>(string)($_POST['description']??''),'cost_type'=>(string)($_POST['cost_type']??'material'),'quantity'=>$quantity??1,'unit_cost_cents'=>$cost??0,'quantity_decimal'=>$exactQuantity??'1','unit_cost_decimal'=>(string)($_POST['unit_price_eur']??'0'),'unit'=>(string)($_POST['unit']??'')];
}
$h=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
header('Content-Type: text/html; charset=utf-8');
$scriptNonce = base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; script-src 'self' 'nonce-{$scriptNonce}'; style-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$typeLabels=['labor'=>'Arbeid','material'=>'Materiaal','equipment'=>'Materieel','subcontract'=>'Onderaanneming','other'=>'Overig'];
$categoryTotals=array_fill_keys(array_keys($typeLabels),$collaborationEnabled?'0':0);
foreach($lines as $line){
    $quantityValue=$collaborationEnabled?(string)$line['quantity_decimal']:(string)$line['quantity'];
    foreach($typeLabels as $kind=>$label){
        $unitValue=(string)($line['cost_components'][$kind]??((string)$line['cost_type']===$kind?(string)$line['unit_cost_decimal']:'0'));
        $categoryTotals[$kind]=$collaborationEnabled
            ?bcadd((string)$categoryTotals[$kind],(string)($line['effective_component_totals'][$kind]??bcmul($quantityValue,$unitValue,8)),8)
            :$categoryTotals[$kind]+(int)round((float)$unitValue*100)*(int)$line['quantity'];
    }
}
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcProjectLaborTotal.php';
$projectLabor=\Brebo\Office\Calculation\OfficeCalcProjectLaborTotal::summarize($lines);
$canonicalTotal=$collaborationEnabled?(string)($workspace['direct_cost']??'0'):(string)(array_sum($categoryTotals)/100);
$dwellingPrices=null;
if($collaborationEnabled&&$method==='GET'&&!array_key_exists('print_profile',$_GET)){
    try{
        require_once dirname(__DIR__).'/src/Calculation/OfficeCalcDwellingPriceSummary.php';
        require_once dirname(__DIR__).'/src/Calculation/OfficeCalcDwellingSource.php';
        $dwellingPriceSource=new \Brebo\Office\Calculation\OfficeCalcDwellingSource($db);
        $dwellingPrices=\Brebo\Office\Calculation\OfficeCalcDwellingPriceSummary::build($lines,$recipeGroups??[],
            $typedQuantitySource,$commercial,$canonicalTotal,
            static fn(int $element):array=>$dwellingPriceSource->choicesForElement($draft,$actor,$element,$rights));
    }catch(Throwable $error){error_log('Office Calc dwelling price analysis unavailable: '.$error::class);}
}
$printCompanyProfiles=[];$printProfileWarning='';
if($collaborationEnabled&&$printProfileRepository::available()){
    try{$printCompanyProfiles=$printProfileRepository->latest();}
    catch(Throwable){$printProfileWarning='Bedrijfssjablonen zijn tijdelijk niet beschikbaar.';}
}
if($method==='GET'&&array_key_exists('print_profile',$_GET)){
    require __DIR__.'/office-calc-print-preview.php';
    exit;
}
if($method==='GET'&&$worksheetMode==='1'&&$collaboration!==null){
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcWorksheetHttp.php';
    try{
        \Brebo\Office\Calculation\OfficeCalcWorksheetHttp::render($db,$draft,(int)$draftOpportunity,$actor,$rights,
            (string)($calculationNumber??('CC-'.$draft)),$expectedRevision,$csrf,$scriptNonce,$laborRates,$lines,$calcHeadings,$commercial);
    }catch(DomainException){$deny(403,'WORKSHEET_SCOPE');}catch(Throwable){$deny(503,'WORKSHEET_UNAVAILABLE');}
}
$worksheetLink=$collaborationEnabled?'<a class="calc-return" href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;bouwcalc=1">BouwCalc</a>':'';
$returnDealId=(int)($dealRevisionState['opportunity_id']??0);
$calcReturnUrl=$returnDealId>0?'/office-test/crm/verkoopkansen/fase?id='.$returnDealId:$workbenchUrl;
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Calculatie '.($calculationNumber??('concept #'.$draft)).' | CompanyControl Calc</title><link rel="stylesheet" href="/office-test/assets/office-calculation.css"></head><body class="calc-standalone"><main><header class="office-app-bar calc-standalone-bar"><div class="calc-brand-links"><a class="calc-return" href="'.$h($calcReturnUrl).'">← Terug naar CompanyControl</a><strong>Calc</strong><a class="calc-return" href="'.$workbenchUrl.'">Calculatieoverzicht</a>'.$worksheetLink.'</div><!--calc-standalone-controls--></header><header class="calc-document-header"><div><h1>Calculatie '.($calculationNumber??('concept #'.$draft)).'</h1><p class="muted">Concept · Zonder project · Bedragen exclusief btw</p></div></header>';
if(($_GET['source_promoted']??null)==='1')echo '<p class="calc-alert" role="status">Bronrevisie omgezet naar een nieuwe bewerkbare native revisie. De oorspronkelijke bron en bestaande offerte zijn behouden; controleer de commerciële opbouw opnieuw.</p>';
if($actionError!=='')echo '<p class="calc-alert" role="alert">'.$h($actionError).'</p>';
if($collaborationEnabled&&getenv('OFFICE_CALC_EXTERNAL_HISTORY_SCHEMA_VERIFIED')==='enabled'){
    try{
        $sourceHistoryQuery=$db->prepare('SELECT v.id AS version_id,v.version_no,v.status,s.modified_at_utc,s.modified_origin,
                   s.source_sha256,s.reviewed_by,s.confirmed_by
            FROM office_calc_external_version_sources s JOIN calculation_versions v ON v.id=s.version_id AND v.calculation_id=s.calculation_id
            JOIN calculations c ON c.id=s.calculation_id JOIN office_calc_crm_drafts d ON d.calculation_id=c.office_calculation_id
            WHERE d.id=? AND d.project_id IS NULL AND c.office_project_id IS NULL
            ORDER BY s.modified_at_utc,v.version_no');
        $sourceHistoryQuery->execute([$draft]);$nativeSourceHistory=$sourceHistoryQuery->fetchAll(PDO::FETCH_ASSOC);
        foreach($nativeSourceHistory as &$sourceItem){
            $sourceItem['can_promote']=(int)$sourceItem['reviewed_by']===$actor
                &&($sourceItem['confirmed_by']===null||(int)$sourceItem['confirmed_by']===$actor);
            unset($sourceItem['reviewed_by'],$sourceItem['confirmed_by']);
        }
        unset($sourceItem);
        $currentVersionQuery=$db->prepare("SELECT v.id,v.status FROM office_calc_crm_drafts d JOIN calculations c ON c.office_calculation_id=d.calculation_id JOIN calculation_versions v ON v.calculation_id=c.id WHERE d.id=? AND v.status<>'external_history' ORDER BY v.version_no DESC LIMIT 1");
        $currentVersionQuery->execute([$draft]);$currentVersion=$currentVersionQuery->fetch(PDO::FETCH_ASSOC);
        $currentIsPromoted=false;$promotedSourceIds=[];
        if(is_array($currentVersion)&&$currentVersion['status']==='draft'){
            $promotionAuditQuery=$db->prepare('SELECT after_json FROM office_calc_crm_draft_changes WHERE draft_id=? AND event_kind=? ORDER BY id DESC');
            $promotionAuditQuery->execute([$draft,'revision_saved']);
            foreach($promotionAuditQuery->fetchAll(PDO::FETCH_COLUMN) as $auditJson){
                $auditAfter=json_decode((string)$auditJson,true);
                $promotion=$auditAfter['external_promotion']??null;
                if(!is_array($promotion))continue;
                $promotedSource=(int)($promotion['source_version_id']??0);
                if($promotedSource>0)$promotedSourceIds[$promotedSource]=true;
                if((int)($promotion['native_version_id']??0)===(int)$currentVersion['id'])$currentIsPromoted=true;
            }
        }
        if($nativeSourceHistory!==[]){
            $selectedSourceId=null;
            foreach($lines as $nativeLine)if(is_array($nativeLine['external_source']??null)){
                $selectedSourceId=(int)$nativeLine['external_source']['source_version_id'];break;
            }
            echo '<section class="panel"><h2>Bronhistorie .calc</h2><p>De oorspronkelijke bronversies blijven onveranderd bewaard. Iedere omzetting maakt een nieuwe native revisie; de huidige revisie blijft in de historie staan.</p><div class="table-wrap"><table><thead><tr><th>Bronrevisie</th><th>Wijzigingsdatum</th><th>Status</th><th>Bronherkenning</th><th>Actie</th></tr></thead><tbody>';
            foreach($nativeSourceHistory as $source){
                $selected=$selectedSourceId===(int)$source['version_id'];
                $label=$selected?'Bron van deze native revisie':($source['status']==='external_confirmed'?'Bevestigde bronbasis':'Historische bronrevisie · niet actief');
                echo '<tr><td>Bronrevisie '.$h($source['version_no']).'</td><td>'.$h($source['modified_at_utc']).'</td><td>'.$h($label).'</td><td><code>'.$h(substr((string)$source['source_sha256'],0,12)).'</code></td><td>';
                if(!empty($promotedSourceIds[(int)$source['version_id']])){
                    echo '<small>Deze bronrevisie is al omgezet.</small>';
                }elseif($currentIsPromoted&&!empty($source['can_promote'])){
                    echo '<form method="post" action="'.$workbenchUrl.'?draft_id='.$draft.'"><input type="hidden" name="action" value="promote_external_revision">'
                        .'<input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'">'
                        .'<input type="hidden" name="source_version_id" value="'.(int)$source['version_id'].'">'
                        .'<input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'">'
                        .'<button type="submit">Maak nieuwe native revisie</button></form>';
                }else echo '<small>'.($currentIsPromoted?'Alleen beschikbaar voor de oorspronkelijke bronbeoordelaar.':'Nieuwe bronomzetting is beschikbaar zodra de huidige versie uit een .calc-bron is opgebouwd.').'</small>';
                echo '</td></tr>';
            }
            echo '</tbody></table></div></section>';
        }
    }catch(Throwable $error){error_log('Office Calc source history unavailable: '.$error::class);}
}
echo '<p id="calc-grid-status" role="status" class="calc-alert" hidden></p>';
// Read-only navigation to the Deal quotation tab. No quotation is issued here.
if (isset($dealRevisionState) && is_array($dealRevisionState)) {
    $quotationDealQuery=$db->prepare('SELECT opportunity_id FROM office_calc_crm_drafts WHERE id=?');
    $quotationDealQuery->execute([$draft]);
    $quotationDealId=(int)$quotationDealQuery->fetchColumn();
    if ($quotationDealId>0) {
        echo '<p class="panel"><a href="/office-test/crm/verkoopkansen/fase?id='.$quotationDealId.'&amp;tab=offertes">Offertes bij deze Deal bekijken</a>.</p>';
    }
}
if(isset($dealRevisionState)&&is_array($dealRevisionState)&&(int)$dealRevisionState['crm_revision']!==(int)$dealRevisionState['revision']){
    if (!empty($reviewSchemaMissing)) {
        echo '<section class="panel" role="alert">Deal gewijzigd. De registratie van revisiecontroles is nog niet beschikbaar. Acceptatie blijft geblokkeerd.</section>';
    } elseif (!empty($dealRevisionReviewed)) {
        echo '<section class="panel"><strong>Deal-wijzigingen gecontroleerd.</strong> De actuele revisie is vastgelegd; de oorspronkelijke calculatierevisie blijft behouden.</section>';
    } else {
    echo '<form method="post" action="/office-test/calculatie"><input type="hidden" name="action" value="review_deal_revision"><input type="hidden" name="draft_id" value="'.(int)$draft.'"><input type="hidden" name="csrf" value="'.htmlspecialchars($csrf,ENT_QUOTES,'UTF-8').'"><input type="hidden" name="deal_revision" value="'.(int)$dealRevisionState['revision'].'"><button type="submit">Deal-wijzigingen gecontroleerd</button></form>';

    echo '<section class="panel" role="alert"><strong>Deal gewijzigd.</strong> Controleer de scope en calculatie voordat deze wordt geaccepteerd. Oorspronkelijke Deal-revisie: '.(int)$dealRevisionState['crm_revision'].'; actuele revisie: '.(int)$dealRevisionState['revision'].'.</section>';
    }
}
if(getenv('OFFICE_CALC_BUILDING_CONTEXT_ENABLED')==='enabled'){
    echo '<section class="panel calc-building-context" aria-label="Gebouwen bij deal"><h2>Gebouwen bij deal</h2><div class="calc-context-links">';
    if($calcDealBuildings===[])echo '<span>'.$h($calcDealBuildingNotice).'</span>';
    else foreach($calcDealBuildings as $calcDealBuilding){
        $buildingLabel=$h((string)$calcDealBuilding['name']);
        $canOpenBuilding=false;
        if(isset($dealId)&&getenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED')==='enabled'){
            try{
                require_once dirname(__DIR__).'/src/Project/OfficeBuildingElementAccess.php';
                $canOpenBuilding=(new \Brebo\Office\Project\OfficeBuildingElementAccess($db))->canManageBeforeProject($actor,(int)$calcDealBuilding['building_id'],(int)$dealId);
            }catch(Throwable){}
        }
        echo '<span class="calc-building-link">';
        if($canOpenBuilding)echo '<a href="/office-test/gebouwen?id='.(int)$calcDealBuilding['building_id'].'&amp;deal_id='.(int)$dealId.'">'.$buildingLabel.'</a>';
        else echo '<strong>'.$buildingLabel.'</strong>';
        if($calcDealBuilding['housing_types']!==[])echo ' · '.count($calcDealBuilding['housing_types']).' woningtypen';
        echo '</span>';
    }
    echo '</div></section>';
}
// Read-only recipe preview: explicit operator-selected service, never persisted as Deal scope.
if($method==='GET' && $calcDealBuildings!==[] && $collaborationEnabled
    && getenv('OFFICE_CALC_RECIPE_PREVIEW_ENABLED')==='enabled'
    && getenv('OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED')==='enabled'
    && getenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED')==='enabled'){
    $serviceOptions=[
        'montage'=>'Montage','kozijnen_leveren'=>'Kozijnen leveren',
        'kozijnen_leveren_plaatsen'=>'Kozijnen leveren en plaatsen',
        'glas_leveren'=>'Glas leveren','glas_plaatsen'=>'Glas plaatsen',
        'glas_leveren_plaatsen'=>'Glas leveren en plaatsen',
        'bouw'=>'Bouw','mjop'=>'MJOP','bouwadvies'=>'Bouwadvies',
        'bouwbegeleiding'=>'Bouwbegeleiding',
    ];
    $selectedService=(string)($_GET['recipe_service']??'');
    echo '<section class="panel" aria-label="Receptvoorstellen"><h2>Receptvoorstellen per gebouw</h2>';
    echo '<p class="muted">Voorvertoning op basis van een gekozen dienst. Controleer eerst of deze dienst daadwerkelijk in de Deal is opgedragen. Er worden geen calculatieregels opgeslagen.</p>';
    echo '<form method="get" action="'.$workbenchUrl.'"><input type="hidden" name="draft_id" value="'.(int)$draft.'">';
    echo '<label for="recipe-service">Dienst</label> <select id="recipe-service" name="recipe_service"><option value="">Kies een dienst</option>';
    foreach($serviceOptions as $key=>$label)echo '<option value="'.$h($key).'"'.($selectedService===$key?' selected':'').'>'.$h($label).'</option>';
    echo '</select> <button type="submit">Toon voorstellen</button></form>';
    if($selectedService!=='' && isset($serviceOptions[$selectedService])){
        try{
            require_once dirname(__DIR__).'/src/Crm/OfficeCrmDealBuildingLink.php';
            require_once dirname(__DIR__).'/src/Building/OfficeBuildingServiceRouter.php';
            require_once dirname(__DIR__).'/src/Building/OfficeBuildingRecipeProposal.php';
            require_once dirname(__DIR__).'/src/Building/OfficeDealBuildingRecipeContext.php';
            $preview=(new \Brebo\Office\Building\OfficeDealBuildingRecipeContext($db))
                ->proposeFromOfficeElements((int)$dealId,[$selectedService]);
            foreach($preview['buildings'] as $candidate){
                echo '<h3>'.$h((string)$candidate['building_name']).'</h3>';
                echo '<table><thead><tr><th>Bouwdeel</th><th>Recept</th><th>Hoeveelheid</th><th>Controle</th></tr></thead><tbody>';
                foreach($candidate['lines'] as $candidateLine){
                    echo '<tr><td>'.$h((string)$candidateLine['building_part_id']).'</td><td>'.$h((string)$candidateLine['recipe_code']).'</td><td>'.$h((string)($candidateLine['quantity']??'Onbekend')).' '.$h((string)$candidateLine['unit']).'</td><td>Te controleren';
                    if($candidateLine['quantity']!==null){
                        echo ' · <a class="calc-recipe-prefill" href="#calc-inline-new" data-recipe-code="'.$h((string)$candidateLine['recipe_code']).'" data-recipe-quantity="'.$h((string)$candidateLine['quantity']).'" data-recipe-unit="'.$h((string)$candidateLine['unit']).'">Voorbereiden</a>';
                    }
                    echo '</td></tr>';
                }
                if($candidate['lines']===[])echo '<tr><td colspan="4">Geen automatisch passende bouwdelen; controleer de scope.</td></tr>';
                echo '</tbody></table>';
                foreach($candidate['questions'] as $question)echo '<p class="muted">'.$h((string)$question).'</p>';
            }
        }catch(Throwable){
            echo '<p role="alert">Receptvoorstellen niet beschikbaar; controleer de gebouw- en bouwdelenkoppeling.</p>';
        }
    }
    echo '</section>';
}
// Prepared proposals are intentionally not saved. The calculator must enter a
// verified cost type and unit price through the existing canonical save form.
echo '<div class="calc-view-controls"><button type="button" id="calc-toggle-elements" aria-expanded="true" aria-controls="calc-elements">Elementen inklappen</button> <button type="button" id="calc-pin-elements" aria-pressed="true">Elementen vastgezet</button> <button type="button" id="calc-popout-elements">Elementen in nieuw venster</button></div><div class="workbench" id="calc-workbench"><aside id="calc-elements" class="element-tree" aria-label="Elementenboom"><h2>Elementen · Bouwkosten</h2><label for="calc-element-search">Zoek groep of bouwdeel</label><input id="calc-element-search" type="search" placeholder="Code of omschrijving" autocomplete="off" aria-controls="calc-element-list"><p id="calc-element-search-status" role="status" aria-live="polite"></p><ul id="calc-element-list">';
foreach(['00 Bouwdeel algemeen','10 Sloopwerkzaamheden','16 Funderingen','21 Buitenwanden','22 Binnenwanden','23 Vloeren','24 Trappen en hellingen','27 Daken','31 Buitenwandopeningen','32 Binnenwandopeningen','33 Vloeropeningen','34 Balustrades en leuningen','37 Dakopeningen','41 Buitenwandafwerkingen','42 Binnenwandafwerkingen','43 Vloerafwerkingen','45 Plafondafwerkingen','47 Dakafwerkingen','50 Energieopwekking','51 Warmteopwekking','52 Afvoeren','53 Water','54 Gassen','56 Warmtedistributie','57 Luchtbehandeling','61 Elektrotechnische voorzieningen','62 Krachtstroom','63 Verlichting','65 Beveiliging','73 Vaste keukenvoorzieningen','74 Vaste sanitaire voorzieningen','90 Terrein','98 Stelposten'] as $element){$group=substr($element,0,2);$children=$buildingElements[$group]??[];
echo '<li><details><summary>'.$h($element).'</summary><a href="#calc-inline-new" class="calc-element-select" data-element="'.$h($element).'">Nieuwe regel in deze groep</a>';
foreach($children as $entry){
    echo '<a href="#calc-inline-new" class="calc-element-select calc-building-element" data-element="'.$h((string)$entry['description']).'" data-unit="'.$h((string)$entry['unit']).'" data-quantity="'.$h((string)$entry['quantity']).'" data-building-revision="'.(int)$entry['revision'].'" data-building-id="'.(int)$entry['id'].'" data-source-building-id="'.(int)$entry['source_building_id'].'" data-building-total="'.($entry['housing_type_id']===null&&getenv('OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED')==='enabled'&&$collaborationEnabled&&getenv('OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED')==='enabled'?'true':'false').'">'.$h((string)$entry['element_code']).' · '.$h((string)$entry['description']).' ('.$h((string)$entry['source_building_name']).') <small>'.$h((string)$entry['quantity']).' '.$h((string)$entry['unit']).'</small></a>';
    if ($entry['housing_type_id']===null && $repo::linkedRecipesAvailable()) {
        echo '<a href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;recipe_id=new&amp;recipe_element='.(int)$entry['id'].'#calc-recipes">Gekoppeld recept maken</a>';
    } elseif ($group==='31' && $entry['housing_type_id']===null && $repo::recipeAvailable()) {
        $sourceUnit=$h((string)$entry['unit']);
        echo '<details class="calc-montage-recipe"><summary>Recept montage en afdichting</summary><form method="post" action="'.$workbenchUrl.'">';
        echo '<p>'.$h((string)$entry['description']).' · '.$h((string)$entry['quantity']).' '.$sourceUnit.'</p>';
        echo '<input type="hidden" name="action" value="apply_montage_recipe"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'">';
        echo '<input type="hidden" name="element_id" value="'.(int)$entry['id'].'"><input type="hidden" name="element_revision" value="'.(int)$entry['revision'].'"><input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'">';
        foreach (['hours_factor'=>'Montage-uren per '.$sourceUnit,'hourly_rate'=>'Uurtarief (€)','seal_factor'=>'Meters afdichting per '.$sourceUnit,'seal_price'=>'Afdichting (€ per meter)'] as $field=>$label) {
            echo '<label>'.$label.' <input name="'.$field.'" inputmode="decimal" pattern="[0-9]+([,.][0-9]{1,2})?" maxlength="11" required></label>';
        }
        echo '<button type="submit">Beide regels toevoegen</button></form></details>';
    }
}
if($children===[])echo '<small class="muted">Geen geregistreerde bouwdelen</small>';
echo '</details></li>';}
echo '</ul><p class="muted">'.$h($buildingElementsNotice).' Selectie vult omschrijving voor. Gebouwtotalen vullen ook eenheid en hoeveelheid voor; woningtypehoeveelheden worden niet automatisch vermenigvuldigd. Bij vrijgegeven bronopslag wordt het bouwdeel met revisie vastgelegd; controleer de invoer.</p></aside><div class="workspace"><div class="metrics">';
echo '<div class="metric"><span>Directe kosten</span><strong>€ '.number_format((float)$canonicalTotal,2,',','.').'</strong></div>';
echo '<div class="metric"><span>Begrote arbeid</span><strong>'.($projectLabor['complete']?$h($projectLabor['hours']).' uur':'Onvolledig · '.$h($projectLabor['hours']).' uur bekend').'</strong></div>';
if($commercial!==null)echo '<div class="metric"><span>Verkoop excl. btw</span><strong>€ '.number_format((int)$commercial['totals']['sale_cents']/100,2,',','.').'</strong></div>';
if($dwellingPrices!==null)echo \Brebo\Office\Calculation\OfficeCalcDwellingPriceSummary::metrics($dwellingPrices);
elseif($collaborationEnabled)echo '<div class="metric"><span>Prijs per woning</span><strong>Niet vastgesteld</strong></div>';
echo '<div class="metric"><span>Regels</span><strong>'.count($lines).'</strong></div>';
echo '<div class="metric"><span>Status</span><strong>Concept</strong></div>';
echo '</div>';
if($dwellingPrices!==null)echo \Brebo\Office\Calculation\OfficeCalcDwellingPriceSummary::render($dwellingPrices);
echo '<nav class="sheet-tabs" role="tablist" aria-label="Calculatiebladen"><button type="button" role="tab" id="tab-data" data-calc-tab="data" aria-controls="panel-data" aria-selected="true">Werkblad</button><button type="button" role="tab" id="tab-hours" data-calc-tab="hours" aria-controls="panel-hours" aria-selected="false">Uren</button><button type="button" role="tab" id="tab-tail" data-calc-tab="tail" aria-controls="panel-tail" aria-selected="false">Staart</button><button type="button" role="tab" id="tab-structure" data-calc-tab="structure" aria-controls="panel-structure" aria-selected="false">Structuur</button><button type="button" role="tab" id="tab-recipes" data-calc-tab="recipes" aria-controls="panel-recipes" aria-selected="false">Recepten</button><button type="button" role="tab" id="tab-sources" data-calc-tab="sources" aria-controls="panel-sources" aria-selected="false">Bronnen</button><button type="button" role="tab" id="tab-quantities" data-calc-tab="quantities" aria-controls="panel-quantities" aria-selected="false">Hoeveelheden</button><button type="button" role="tab" id="tab-history" data-calc-tab="history" aria-controls="panel-history" aria-selected="false">Revisies</button><button type="button" role="tab" id="tab-print" data-calc-tab="print" aria-controls="panel-print" aria-selected="false">Afdrukken</button><button type="button" role="tab" id="tab-management" data-calc-tab="management" aria-controls="panel-management" aria-selected="false">Beheer</button></nav><div id="panel-hours" class="calc-tab-panel" role="tabpanel" aria-labelledby="tab-hours" hidden>'; 
echo '<section class="panel" aria-label="Arbeidsbudget project"><h3>Arbeid · projecttotaal</h3><p><strong>'.$h($projectLabor['hours']).' begrote arbeidsuren</strong> uit '.$projectLabor['labor_lines'].' arbeidsregels.</p>';
if(!$projectLabor['complete'])echo '<p role="status">Onvolledig: '.$projectLabor['unknown_lines'].' arbeidsregels hebben geen vastgelegde uren. Dit is nog geen definitief arbeidsbudget.</p>';
echo '<p class="muted">Bij een nieuwe offerte-uitgifte worden de vastgelegde normen en uren met de calculatie bewaard. De geaccepteerde uitgifte is de bron voor het urenbudget. OnSite registreert de werkelijke uren op projectniveau.</p></section>';
if($laborRateCatalog!==null){
    echo '<section id="calc-hours"><h3>Uurtarieven op code</h3><p>Gebruik een tariefcode bij arbeidsregels. Een wijziging in de prijslijst wijzigt bestaande calculatieregels niet.</p><table><thead><tr><th>Code</th><th>Functie</th><th>Uurtarief</th><th>Status</th></tr></thead><tbody>';
    foreach($laborRates as $tariff)echo '<tr><td>'.$h((string)$tariff['code']).'</td><td>'.$h((string)$tariff['description']).'</td><td>€ '.$h((string)$tariff['hourly_rate']).'</td><td>'.((int)$tariff['active']===1?'Actief':'Inactief').'</td></tr>';
    echo '</tbody></table>';
    if($collaboration!==null&&$collaboration->owns($actor,$draft)){
        echo '<form method="post" action="'.$workbenchUrl.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="action" value="save_labor_rate">';
        echo '<label>Code <input name="rate_code" maxlength="16" required placeholder="GZ, A, B"></label><label>Functie <input name="rate_description" maxlength="160" required placeholder="Glaszetter"></label><label>€/uur <input type="number" name="rate_hourly" min="0" step="0.01" required></label><label>Actief <input type="checkbox" name="rate_active" checked></label><button type="submit">Tarief opslaan</button></form>';
    }
    echo '</section>';
}

echo '</div><div id="panel-structure" class="calc-tab-panel" role="tabpanel" aria-labelledby="tab-structure" hidden>';
require __DIR__.'/office-calc-crm-heading-panel.php';
require __DIR__.'/office-calc-block-order-panel.php';
echo '</div><div id="panel-sources" class="calc-tab-panel" role="tabpanel" aria-labelledby="tab-sources" hidden>';
require __DIR__.'/office-calc-document-panel.php';
require __DIR__.'/office-calc-glass-panel.php';
require __DIR__.'/office-calc-ai-panel.php';
echo '</div><div id="panel-recipes" class="calc-tab-panel" role="tabpanel" aria-labelledby="tab-recipes" hidden>';
require __DIR__.'/office-calc-crm-recipe-panel.php';
if($collaborationEnabled)require __DIR__.'/office-calc-sheet-cutting-panel.php';
if($collaborationEnabled)require __DIR__.'/office-calc-profile-cutting-panel.php';
require __DIR__.'/office-calc-cutting-preview-panel.php';
echo '</div><div id="panel-data" class="calc-tab-panel" role="tabpanel" aria-labelledby="tab-data"><div id="calc-data" class="sheet-label">Data · Calculatieregels</div>';
// Keep the quantity control computation in its original sequence, but render its output in the source panel.
ob_start();
require __DIR__.'/office-calc-quantity-control-panel.php';
$calcQuantityPanelHtml=ob_get_clean();
$unitField=static function(string $formId,string $value) use ($h):string {
    return '<input form="'.$h($formId).'" class="calc-inline-input" name="unit" list="calc-worksheet-units" maxlength="32" value="'.$h($value).'" required aria-label="Eenheid">';
};
echo '<datalist id="calc-worksheet-units">';
try{$worksheetUnitOptions=$unitCatalog->options();}catch(Throwable){$worksheetUnitOptions=$unitCatalog::standard();}
foreach($worksheetUnitOptions as $unitOption=>$unitLabel)echo '<option value="'.$h($unitOption).'" label="'.$h($unitLabel).'"></option>';
echo '</datalist>';
echo '<div class="gridlayout"><section class="panel"><div class="grid-toolbar"><strong>Calculatieregels</strong> <span class="calc-grid-hint">Hoofdstukken, paragrafen en recepten inklappen; instellingen via de regel.</span></div><div class="table-scroll"><table><thead><tr><th>Nr.</th><th>Omschrijving</th><th>Kostensoort</th><th class="numeric">Hoeveelheid</th><th>Eenheid</th><th class="numeric">Verliesfactor %</th><th class="numeric">Norm</th><th class="numeric">Uren</th><th title="Discipline">Disc.</th><th class="numeric">Tarief</th><th class="numeric">Loon</th><th class="numeric">Materiaal</th><th class="numeric">Materieel</th><th class="numeric">Overig</th><th class="numeric">Ond.aann.</th><th class="numeric">Kosten/eh</th><th class="numeric">Subtotaal</th><th>Prijsbron</th><th>Btw</th><th>Controle</th><th>Actie</th></tr></thead><tbody>';

$total=0;
$rowNumber=0;
// Format displayed quantities to two decimals without modifying stored precision.
$displayQuantity=static function($value):string {
    $raw=str_replace(',','.',trim((string)$value));
    if(!preg_match('/^[0-9]+(?:\\.[0-9]+)?$/D',$raw))return (string)$value;
    if(preg_match('/^[0-9]+\\.[0-9]+$/D',$raw))$raw=rtrim(rtrim($raw,'0'),'.');
    return rtrim(rtrim(number_format((float)$raw,4,',','.'),'0'),',');
};
// Present the canonical heading tree without changing the saved block order or financial data.
$gridEntries=[];
$gridStructured=getenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED')==='enabled'
    && getenv('OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED')==='enabled' && $calcHeadingWarning==='' && $calcHeadings!==[];
$headingLabor=$gridStructured?\Brebo\Office\Calculation\OfficeCalcProjectLaborTotal::byHeading($lines,$calcHeadings):[];
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcExternalDisplayNumber.php';
if($gridStructured){
    $byHeading=[];$knownHeadings=array_column($calcHeadings,null,'id');
    foreach($lines as $gridLine){
        $key=(int)($gridLine['heading_id']??0);
        $byHeading[isset($knownHeadings[$key])?$key:0][]=$gridLine;
    }
    foreach($calcHeadings as $gridHeading){
        $key=(int)$gridHeading['id'];
        $gridEntries[]=['heading'=>$gridHeading];
        $path=array_merge($gridHeading['ancestor_ids']??[],[$key]);
        foreach($byHeading[$key]??[] as $gridLine)$gridEntries[]=['line'=>$gridLine,'path'=>$path];
    }
    if(!empty($byHeading[0])){
        $gridEntries[]=['heading'=>['id'=>0,'title'=>'Nog niet ingedeeld','heading_code'=>'','depth'=>0]];
        foreach($byHeading[0] as $gridLine)$gridEntries[]=['line'=>$gridLine,'path'=>[0]];
    }
}else foreach($lines as $gridLine)$gridEntries[]=['line'=>$gridLine,'path'=>[]];
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcGridRecipeRows.php';
$gridEntries=\Brebo\Office\Calculation\OfficeCalcGridRecipeRows::group($gridEntries,$recipeGroups);
foreach($gridEntries as $gridEntry) {
    if(isset($gridEntry['recipe'])){
        $recipe=$gridEntry['recipe'];
        $recipePath=$gridStructured?' data-calc-heading-path="'.$h(implode(' ',array_map('intval',$gridEntry['path']))).'"':'';
        echo '<tr class="calc-recipe-grid-row"'.$recipePath.'><th colspan="16" scope="row"><button type="button" class="calc-heading-toggle" data-calc-recipe-toggle="'.$h($recipe['token']).'" aria-expanded="true" aria-label="Recept in- of uitklappen">▾</button> <strong>'.$h($recipe['name']).'</strong> <small>'.($recipe['partial']?'Deel van recept · ':'').$recipe['count'].' regels</small></th><td class="numeric"><strong>€ '.number_format((float)$recipe['direct_total'],2,',','.').'</strong></td><td colspan="4"><a href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;recipe_id='.rawurlencode($recipe['instance_id']).'#calc-recipes">Recept wijzigen</a></td></tr>';
        continue;
    }
    if(isset($gridEntry['heading'])){
        $node=$gridEntry['heading'];$key=(int)$node['id'];$depth=(int)($node['depth']??0);
        $path=implode(' ',array_map('intval',$node['ancestor_ids']??[]));
        echo '<tr class="calc-heading-row calc-heading-depth-'.$depth.'" data-calc-heading-path="'.$h($path).'"><th colspan="16" scope="row"><button type="button" class="calc-heading-toggle" data-calc-heading-toggle="'.$key.'" aria-expanded="true" aria-label="Paragraaf in- of uitklappen">▾</button> <strong>'.$h(str_repeat('› ', $depth).trim($node['heading_code'].' '.$node['title'])).'</strong>';
        if(isset($headingLabor[$key])){
            $hoursText=\Brebo\Office\Calculation\OfficeCalcExternalDisplayNumber::quantity($headingLabor[$key]['hours']);
            echo ' <small> · '.$h($hoursText).' uur'.($headingLabor[$key]['complete']?'':' bekend · onvolledig').'</small>';
        }
        if($collaborationEnabled&&$key>0&&$depth<3)echo ' <button type="button" class="calc-grid-action" data-calc-add-paragraph="'.$key.'">+ Paragraaf</button>';
        if($collaborationEnabled&&$edit===null&&$key>0&&$depth>0&&($node['is_leaf']??false))echo ' <button type="button" class="calc-grid-action" data-calc-add-line="'.$key.'">+ Regel</button>';
        if($collaborationEnabled&&$key>0){
            echo '<details class="calc-heading-maintenance"><summary>Wijzigen</summary>';
            $headingFields='<input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'"><input type="hidden" name="heading_id" value="'.$key.'">';
            echo '<form method="post" action="'.$workbenchUrl.'">'.$headingFields.'<input type="hidden" name="action" value="rename_heading"><label>Classificatie <select name="code_system">';
            foreach(['nlsfb'=>'NL-SfB','stabu'=>'STABU','free'=>'Vrije code'] as $system=>$label)
                echo '<option value="'.$system.'"'.($node['code_system']===$system?' selected':'').'>'.$label.'</option>';
            echo '</select></label><label>Code <input name="heading_code" maxlength="40" required value="'.$h($node['heading_code']).'"></label><label>Omschrijving <input name="heading_title" maxlength="200" required value="'.$h($node['title']).'"></label><button type="submit">Opslaan</button></form>';
            if(($node['is_leaf']??false)&&($headingCounts[$key]??0)===0)
                echo '<form method="post" action="'.$workbenchUrl.'">'.$headingFields.'<input type="hidden" name="action" value="remove_empty_heading"><label><input type="checkbox" name="confirmed" value="1" required> Lege paragraaf verwijderen</label><button type="submit">Verwijderen</button></form>';
            echo '</details>';
        }
        echo '</th><td colspan="5" class="numeric">'.($key===0?'':('€ '.number_format((float)($headingTotals[$key]??'0'),2,',','.'))).'</td></tr>';
        continue;
    }
    $line=$gridEntry['line'];
    $gridPath=$gridStructured?' data-calc-heading-path="'.$h(implode(' ',array_map('intval',$gridEntry['path']))).'"':'';
    if(isset($gridEntry['recipe_token']))$gridPath.=' data-calc-recipe-member="'.$h($gridEntry['recipe_token']).'"';
    ++$rowNumber;
    $unitSum='0.0000';
    foreach(['labor','material','equipment','subcontract','other'] as $componentKind){
        $unitSum=bcadd($unitSum,(string)($line['cost_components'][$componentKind]??((string)$line['cost_type']===$componentKind?(string)$line['unit_cost_decimal']:'0')),4);
    }
    $subtotal=$collaborationEnabled?(string)($line['direct_total']??bcmul((string)$line['quantity_decimal'],$unitSum,8)):(int)round((float)$unitSum*100)*(int)$line['quantity'];
    if(!$collaborationEnabled)$total+=$subtotal;
    $sourceLabel=($line['price_source_type']??'manual')==='article'?($line['source_supplier'].' · '.$line['source_reference']):'Handmatig';
    $unitCost=number_format((float)$unitSum,2,',','.');
    $rowTotal=number_format($collaborationEnabled?(float)$subtotal:$subtotal/100,2,',','.');
    $costCells=['labor','material','equipment','other','subcontract'];
    $editing=$edit!==null&&(string)$edit['line_id']===(string)$line['line_id'];
    if($editing){
        $formId='calc-inline-edit';
        $net=(string)($line['net_quantity_decimal']??$line['quantity_decimal']??$line['quantity']);
        $componentMeta=$line['component_adjustment']??null;
        $componentEdit=$componentEditorEnabled&&$line['price_source_type']==='manual'&&$line['quantity_source_ref']===''
            &&$line['building_element_id']===null&&!str_starts_with($line['line_id'],'rcp-')&&$line['rule_type']==='normal'
            &&$line['material_loss_percent']===null&&$line['extra_labor_hours']===null;
        $lossValue=(string)($componentMeta['material_loss_percent']??$line['material_loss_percent']??'');
        $extraValue=(string)($componentMeta['extra_labor_hours']??$line['extra_labor_hours']??'');
        $baseLabor=$componentMeta['base_labor']??null;
        echo '<tr class="calc-inline-row"'.$gridPath.'><td>'.$rowNumber.'</td>';
        echo '<td><input form="'.$formId.'" class="calc-inline-input calc-inline-description" name="description" maxlength="500" value="'.$h((string)$line['description']).'" required>';
        if($materialSource!==null&&(string)$line['cost_type']==='material'){
            $materialLineId=(string)$line['line_id'];
            echo '<details class="calc-inline-material-picker"'.($materialQuery!==''?' open':'').'><summary>Materiaal vervangen</summary>';
            require __DIR__.'/office-calc-crm-material-panel.php';echo '</details>';
        }
        echo '</td>';
        if($collaborationEnabled)echo '<td>—<input form="'.$formId.'" type="hidden" name="cost_type" value="'.$h((string)$line['cost_type']).'"></td>';
        else {
            echo '<td><select form="'.$formId.'" class="calc-inline-input" name="cost_type">';
            foreach($typeLabels as $kind=>$label)echo '<option value="'.$h($kind).'"'.((string)$line['cost_type']===$kind?' selected':'').'>'.$h($label).'</option>';
            echo '</select></td>';
        }
        echo '<td><input form="'.$formId.'" class="calc-inline-input" type="number" name="quantity" min="0.0001" step="0.0001" value="'.$h($net).'" required></td>';
        echo '<td>'.$unitField($formId,(string)($line['unit']??'st'));
        if($documentTakeoff!==null&&($line['building_element_id']??null)!==null&&($line['unit']??null)==='st'
            &&!str_starts_with((string)$line['line_id'],'rcp-')){
            $geometryUrl=$workbenchUrl.'?draft_id='.$draft.'&edit_line_id='.rawurlencode($line['line_id']);
            echo '<details'.(isset($_GET['geometry_basis'])?' open':'').'><summary>Omrekenvoorstel</summary><a href="'.$h($geometryUrl.'&geometry_basis=area').'">Oppervlakte m²</a> · <a href="'.$h($geometryUrl.'&geometry_basis=perimeter').'">Omtrek m¹</a>';
            if(is_string($_GET['geometry_basis']??null)){
                try{
                    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcMeasuredConversion.php';
                    $proposal=\Brebo\Office\Calculation\OfficeCalcMeasuredConversion::forLine($db,$documentTakeoff,$actor,$draft,$line,$_GET['geometry_basis']);
                    echo '<p data-calc-measured-conversion="verified"><strong>'.$h($proposal['quantity'].' '.$proposal['unit']).'</strong> · bronrevisie '.$proposal['element_revision'].' · oorspronkelijke '.$h($proposal['original_quantity']).' st.</p><dl>';
                    foreach($proposal['components'] as $kind=>$price)echo '<dt>'.$h($typeLabels[$kind]).' / '.$h($proposal['unit']).'</dt><dd>€ '.$h($price).'</dd>';
                    if($proposal['labor']!==null)echo '<dt>Arbeidsuren</dt><dd>'.$h($proposal['labor']['hours']).'</dd><dt>Norm</dt><dd>'.$h($proposal['labor']['norm']).'</dd>';
                    echo '</dl><p>Alle bedragen per kostensoort blijven gelijk. Voorstel, niets opgeslagen.</p>';
                    if(\Brebo\Office\Calculation\OfficeCalcMeasuredConversion::enabled()&&$collaborationEnabled){
                        $proposalHash=\Brebo\Office\Calculation\OfficeCalcMeasuredConversion::proposalHash($proposal);
                        echo '<form method="post" action="'.$workbenchUrl.'"><input type="hidden" name="action" value="save_measured_conversion">'
                            .'<input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'">'
                            .'<input type="hidden" name="line_id" value="'.$h($line['line_id']).'"><input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'">'
                            .'<input type="hidden" name="geometry_basis" value="'.$h($proposal['basis']).'"><input type="hidden" name="geometry_proposal_hash" value="'.$h($proposalHash).'">'
                            .'<button type="submit">Omrekening bevestigen</button></form>';
                    }
                }catch(Throwable){echo '<p role="status">Geen exact omrekenvoorstel beschikbaar: controleer rechten, bronrevisie, maatvoering en precisie. Niets gewijzigd.</p>';}
            }
            echo '</details>';
        }
        echo '</td>';
        echo '<td><input form="'.$formId.'" class="calc-inline-input calc-inline-factor" type="number" name="material_loss_percent" min="0" max="100" step="0.01" value="'.$h($lossValue).'" placeholder="0" aria-label="Materiaalverlies (%)">';
        if($componentEdit)echo '<input form="'.$formId.'" type="hidden" name="component_adjustment_mode" value="1">';
        echo '</td>';
        if(getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled'&&((string)$line['cost_type']==='labor'||($collaborationEnabled&&!str_starts_with((string)$line['line_id'],'rcp-')))){
            echo '<td><input form="'.$formId.'" name="labor_norm" type="number" min="0" step="0.0001" value="'.$h((string)($baseLabor['norm']??$line['labor_norm']??'')).'" placeholder="Norm"></td>';
            echo '<td><input form="'.$formId.'" name="labor_hours" type="number" min="0" step="0.0001" value="'.$h((string)($baseLabor['hours']??$line['labor_hours']??'')).'" placeholder="Basisuren">';
            if($componentEdit)echo '<label class="muted">Extra uren <input form="'.$formId.'" name="extra_labor_hours" type="number" min="0" step="0.0001" value="'.$h($extraValue).'" aria-label="Extra arbeidsuren"></label>';
            echo '</td>';
            if($laborRateCatalog!==null){$rateOptions='<option value="">Handmatig tarief</option>';
            foreach($laborRates as $rate)if((int)$rate['active']===1)$rateOptions.='<option value="'.$h((string)$rate['code']).'" data-hourly-rate="'.$h((string)$rate['hourly_rate']).'"'.((string)($line['labor_rate_code']??'')===(string)$rate['code']?' selected':'').'>'.$h((string)$rate['code'].' · '.$rate['description']).'</option>';
            echo '<td><select form="'.$formId.'" name="labor_rate_code" class="calc-labor-discipline">'.$rateOptions.'</select></td><td><input form="'.$formId.'" name="labor_hourly_rate" type="number" min="0" step="0.0001" value="'.$h((string)($line['labor_hourly_rate']??'')).'" placeholder="€/uur"></td>';}else echo '<td>—</td><td><input form="'.$formId.'" name="labor_hourly_rate" type="number" min="0" step="0.0001" value="'.$h((string)($line['labor_hourly_rate']??'')).'" placeholder="€/uur"></td>';
        }else echo '<td>—</td><td>—</td><td>—</td><td>—</td>';
        foreach($costCells as $kind){
            $amount=(string)($kind==='material'&&$componentMeta!==null?$componentMeta['material_base_unit_cost']:($line['cost_components'][$kind]??'0'));
            echo '<td><input form="'.$formId.'" class="calc-inline-input" type="number" min="0" step="0.0001" name="component_'.$kind.'" value="'.$h($amount).'" aria-label="'.$h($typeLabels[$kind]).' per eenheid"'.(!$collaborationEnabled?' disabled':'').'></td>';
        }
        echo '<td><input form="'.$formId.'" class="calc-inline-input" name="unit_price_eur" inputmode="decimal" value="'.$h($collaborationEnabled?$unitSum:(string)$line['unit_cost_decimal']).'" '.($collaborationEnabled?'readonly':'required').'></td>';
        echo '<td class="numeric">€ '.$rowTotal.'</td><td>'.$h($sourceLabel).'</td><td>'.$h((string)($line['vat_percent']??'21')).'%</td><td>'.(!empty($line['reviewed'])?'OK':'Open').'</td>';
        echo '<td><button form="'.$formId.'" type="submit">Opslaan</button> <a href="'.$workbenchUrl.'?draft_id='.$draft.'">Annuleren</a></td></tr>';
    }else{
        $externalSource=$line['external_source']??null;$sourceMarkup='';
        if(is_array($externalSource)){
            $fragmentIndex=(int)($externalSource['source_fragment_index']??1);
            $fragmentCount=(int)($externalSource['source_fragment_count']??1);
            $sourceMarkup='<small class="calc-rule-label">Bronregel #'.$h((string)$externalSource['source_ordinal'])
                .(!in_array($externalSource['source_code'],['','__OFFICE_NULL_REVIEW__'],true)?' · code '.$h((string)$externalSource['source_code']):'')
                .($fragmentCount>1?' · deel '.$fragmentIndex.' van '.$fragmentCount:'').'</small>';
            if(!in_array(($externalSource['memo']??''),['','__OFFICE_NULL_REVIEW__'],true))$sourceMarkup.='<small class="calc-rule-label">Memo: '.$h((string)$externalSource['memo']).'</small>';
            $rawSource=[];
            foreach(['source_unit'=>'eenheid','source_quantity'=>'aantal','source_price'=>'prijs','source_cost_per_unit'=>'kost/eh','source_norm'=>'norm','source_minutes'=>'minuten'] as $field=>$label){
                $rawValue=(string)($externalSource[$field]??'');
                if(!in_array($rawValue,['','__OFFICE_NULL_REVIEW__'],true))$rawSource[]=$label.': '.$rawValue;
            }
            if($rawSource!==[])$sourceMarkup.='<small class="calc-rule-label">Oorspronkelijke brondata: '.$h(implode(' · ',$rawSource)).'</small>';
        }
        $quantityDisplay=($line['rule_type']??'normal')==='note'?'—':$displayQuantity($line['effective_quantity']??$line['quantity_decimal']??$line['quantity']);
        $costTypeDisplay=($line['rule_type']??'normal')==='note'?'Tekst/notitie':($typeLabels[(string)$line['cost_type']]??(string)$line['cost_type']);
        echo '<tr class="calc-collapsible-line'.(!empty($line['reviewed'])?' calc-line-reviewed':'').(in_array($line['rule_type']??'normal',['option','note'],true)?' calc-line-excluded':'').'"'.$gridPath.' tabindex="0" data-calc-row="'.$rowNumber.'"><td>'.$rowNumber.'</td><td>'.$h((string)$line['description']).(($line['rule_type']??'normal')!=='normal'?'<small class="calc-rule-label">'.$h((string)($line['rule_label']??'')).'</small>':'').$sourceMarkup.'</td><td>'.$h($costTypeDisplay).'</td><td class="numeric">'.$h($quantityDisplay).(($line['actual_quantity']??null)!==null?'<small class="calc-rule-label">Contract: '.$h($displayQuantity($line['quantity_decimal'])).'</small>':'').'</td><td>'.$h((string)($line['unit']??'')).'</td><td class="numeric">'.$h((string)($line['component_adjustment']['material_loss_percent']??$line['material_loss_percent']??'—')).(isset($line['component_adjustment'])?'<small class="calc-rule-label">Bruto '.$h($displayQuantity($line['component_adjustment']['material_gross_quantity']).' '.$line['unit']).'</small>':'').'</td><td class="numeric">'.$h((string)($line['labor_norm']??'—')).'</td><td class="numeric">'.$h((string)(array_key_exists('effective_labor_hours',$line)?($line['effective_labor_hours']??'—'):($line['labor_hours']??'—'))).(isset($line['component_adjustment']['base_labor'])?'<small class="calc-rule-label">Basis '.$h($line['component_adjustment']['base_labor']['hours']).' + '.$h($line['component_adjustment']['extra_labor_hours']).'</small>':'').'</td><td>'.$h((string)($line['labor_rate_code']??'—')).'</td><td class="numeric">'.$h((string)($line['labor_hourly_rate']??'—')).'</td>';
        foreach($costCells as $kind){
            $component=(string)($line['cost_components'][$kind]??'0');
            echo '<td class="numeric">€ '.number_format((float)$component,2,',','.').'</td>';
        }
        echo '<td class="numeric">€ '.$unitCost.'</td><td class="numeric">€ '.$rowTotal.'</td><td>'.$h($sourceLabel).'</td><td>'.$h((string)($line['vat_percent']??'21')).'%</td><td>';
        if($repo::linePropertiesAvailable())echo '<input form="calc-properties-'.$rowNumber.'" type="hidden" name="reviewed" value="0"><label><input form="calc-properties-'.$rowNumber.'" class="calc-review-toggle" type="checkbox" name="reviewed" value="1"'.(!empty($line['reviewed'])?' checked':'').' aria-label="Regel '.$rowNumber.' gecontroleerd"> OK</label>';
        else echo '—';
        echo '</td><td><a href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;edit_line_id='.rawurlencode((string)$line['line_id']).'">Wijzigen</a> '.($collaborationEnabled?'<button type="button" class="calc-delete">Verwijderen</button>':'').' <button type="button" class="calc-rule-edit" data-calc-rule-dialog="calc-rule-dialog-'.$rowNumber.'">Instellingen</button><dialog class="calc-rule-dialog" id="calc-rule-dialog-'.$rowNumber.'" aria-labelledby="calc-rule-title-'.$rowNumber.'"><h2 id="calc-rule-title-'.$rowNumber.'">Regelinstellingen · '.$h((string)$line['description']).'</h2>';
        if($collaborationEnabled&&getenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED')==='enabled'&&$calcHeadingWarning===''){
            echo '<form method="post" action="'.$workbenchUrl.'" class="calc-heading-assignment"><input type="hidden" name="action" value="assign_heading"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'"><input type="hidden" name="line_id" value="'.$h((string)$line['line_id']).'"><label>Paragraaf <select name="heading_id"><option value="">Nog niet ingedeeld</option>';
            foreach($calcHeadings as $heading){
                if(getenv('OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED')==='enabled'&&(($heading['depth']??0)===0||!($heading['is_leaf']??false)))continue;
                echo '<option value="'.(int)$heading['id'].'"'.((int)($line['heading_id']??0)===(int)$heading['id']?' selected':'').'>'.$h(str_repeat('› ',(int)($heading['depth']??0)).$heading['heading_code'].' · '.$heading['title']).'</option>';
            }
            echo '</select></label><button type="submit">Indeling opslaan</button></form>';
        }
        require __DIR__.'/office-calc-crm-line-properties.php';
        echo '<button type="button" data-calc-rule-close>Sluiten</button></dialog></td></tr>';
    }
}
$guidedOptions=['crane'=>['Kraan nodig?','Kraanhuur','equipment','dag'],'scaffold'=>['Steiger nodig?','Steigerhuur','equipment','week'],'toilet'=>['Bouwtoilet nodig?','Bouwtoilet','other','week'],'labor'=>['Extra arbeidsuren nodig?','Extra montageuren','labor','uur'],'transport'=>['Extra transport nodig?','Extra transportkosten','other','rit'],'waste'=>['Materiaalverlies voorzien?','Extra materiaal wegens snijverlies','material','m2'],'protection'=>['Bescherming werkgebied nodig?','Beschermingsmateriaal werkgebied','material','m2']];
$guidedKey=is_string($_GET['guided']??null)?(string)$_GET['guided']:'';
$guidedPreset=$edit===null?($guidedOptions[$guidedKey]??null):null;
$editIdValue=$edit===null?'':$h((string)$edit['line_id']);
$editDescription=$edit===null?($guidedPreset===null?'':$h($guidedPreset[1])):$h((string)$edit['description']);
$editQuantity=$edit===null?'':$h((string)($edit['net_quantity_decimal']??$edit['quantity_decimal']??$edit['quantity']));
$editPrice=$edit===null?'':($collaborationEnabled?$h(str_replace('.',',',(string)$edit['unit_cost_decimal'])):number_format((int)$edit['unit_cost_cents']/100,2,',',''));
$editUnit=$edit===null?($guidedPreset===null?'st':$h($guidedPreset[3])):$h((string)(($edit['unit']??'')?:'st'));
$selectedCost=$edit===null?($guidedPreset===null?'labor':$guidedPreset[2]):(string)$edit['cost_type'];
if($lines===[]) echo '<tr><td colspan="21" class="empty">Nog geen calculatieregels. Vul hieronder de eerste regel in.</td></tr>';
if($edit===null){
    $inlineForm='calc-inline-new';
    echo '<tr class="calc-inline-row"><td>+</td><td><input form="'.$inlineForm.'" class="calc-inline-input calc-inline-description" name="description" maxlength="500" placeholder="Omschrijving" required>';
    if($gridStructured&&$collaborationEnabled){
        echo '<label class="calc-new-heading-label">Paragraaf <select form="'.$inlineForm.'" name="new_heading_id"><option value="">Nog niet ingedeeld</option>';
        foreach($calcHeadings as $node)if(($node['depth']??0)>0&&($node['is_leaf']??false))echo '<option value="'.(int)$node['id'].'">'.$h($node['heading_code'].' '.$node['title']).'</option>';
        echo '</select></label>';
    }
    if($materialSource!==null){
        $materialLineId='';
        echo '<details class="calc-inline-material-picker"'.($materialQuery!==''?' open':'').'><summary>Materiaal kiezen</summary>';
        require __DIR__.'/office-calc-crm-material-panel.php';echo '</details>';
    }
    echo '</td>';
    if($collaborationEnabled)echo '<td>—<input form="'.$inlineForm.'" type="hidden" name="cost_type" value="labor"><input form="'.$inlineForm.'" type="hidden" name="combined_entry" value="1"></td>';
    else echo '<td><select form="'.$inlineForm.'" class="calc-inline-input" name="cost_type" id="calc-inline-type"><option value="labor">Arbeid</option><option value="material">Materiaal</option><option value="equipment">Materieel</option><option value="subcontract">Onderaanneming</option><option value="other">Overig</option></select></td>';
    echo '<td><input form="'.$inlineForm.'" class="calc-inline-input" type="number" name="quantity" min="'.($collaborationEnabled?'0.0001':'1').'" step="'.($collaborationEnabled?'0.0001':'1').'" value="1" required></td>';
    echo '<td>'.$unitField($inlineForm,'st').'</td>';
    echo '<td><input form="'.$inlineForm.'" class="calc-inline-input calc-inline-factor" type="number" name="material_loss_percent" min="0" max="100" step="0.01" placeholder="0" title="Alleen voor materiaal" '.(!($collaborationEnabled&&getenv('OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED')==='enabled')?'disabled':'').'>';
    if($componentEditorEnabled)echo '<input form="'.$inlineForm.'" type="hidden" name="component_adjustment_mode" value="1">';
    echo '</td>';
    if(getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled'){
        echo '<td><input form="'.$inlineForm.'" name="labor_norm" type="number" min="0" step="0.0001" placeholder="Norm"></td><td><input form="'.$inlineForm.'" name="labor_hours" type="number" min="0" step="0.0001" placeholder="Basisuren">';
        if($componentEditorEnabled)echo '<label class="muted">Extra uren <input form="'.$inlineForm.'" name="extra_labor_hours" type="number" min="0" step="0.0001" aria-label="Extra arbeidsuren"></label>';
        echo '</td>';
        if($laborRateCatalog!==null){
            $rateOptions='<option value="">Handmatig tarief</option>';
            foreach($laborRates as $rate)if((int)$rate['active']===1)$rateOptions.='<option value="'.$h((string)$rate['code']).'" data-hourly-rate="'.$h((string)$rate['hourly_rate']).'">'.$h((string)$rate['code'].' · '.$rate['description'].' (€ '.$rate['hourly_rate'].'/uur)').'</option>';
            echo '<td><select form="'.$inlineForm.'" name="labor_rate_code" class="calc-labor-discipline">'.$rateOptions.'</select></td><td><input form="'.$inlineForm.'" name="labor_hourly_rate" type="number" min="0" step="0.0001" placeholder="€/uur"></td>';
        }else echo '<td>—</td><td><input form="'.$inlineForm.'" name="labor_hourly_rate" type="number" min="0" step="0.0001" placeholder="€/uur"></td>';
    }else echo '<td>—</td><td>—</td><td>—</td><td>—</td>';
    if($collaborationEnabled){
        foreach(['labor','material','equipment','other','subcontract'] as $kind)
            echo '<td><input form="'.$inlineForm.'" class="calc-inline-input" type="number" min="0" step="0.0001" name="component_'.$kind.'" value="0" aria-label="'.$h($typeLabels[$kind]).' per eenheid" required></td>';
        echo '<td><output form="'.$inlineForm.'" name="component_total" aria-label="Kosten per eenheid">0,00</output></td>';
    }else echo '<td colspan="5"><input form="'.$inlineForm.'" class="calc-inline-input" name="unit_price_eur" inputmode="decimal" pattern="[0-9]+([,.][0-9]{1,'.($collaborationEnabled?'4':'2').'})?" placeholder="Kostprijs per eenheid (€)" required></td><td>—</td>';
    echo '<td>—</td><td>Handmatig</td><td>21%</td><td>Open</td><td><button form="'.$inlineForm.'" type="submit">Opslaan</button></td></tr>';
}
echo '</tbody></table></div><p class="amount">Totaal: € '.number_format($collaborationEnabled?(float)$canonicalTotal:$total/100,2,',','.').'</p></section>';
if($ruleSummary!==null)echo '<p class="muted">Opties buiten de basis: € '.number_format((float)$ruleSummary['options_total'],2,',','.').' · '.$ruleSummary['reviewed_lines'].' van '.$ruleSummary['line_count'].' regels gecontroleerd.</p>';
if($edit!==null){
 echo '<form id="calc-inline-edit" method="post" action="'.$workbenchUrl.'"><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="line_id" value="'.$h((string)$edit['line_id']).'">';
 if($collaborationEnabled)echo '<input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'"><input type="hidden" name="worksheet_entry" value="1"><input type="hidden" name="reason" value="Calculatieregel direct in tabel gewijzigd">';
 if(!($componentEdit??false))echo '<input type="hidden" name="extra_labor_hours" value="'.$h((string)($edit['extra_labor_hours']??'')).'">';
 echo '<input type="hidden" name="refresh_labor_rate" value="">';
 if(getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled')echo '<input type="hidden" name="labor_driver" value="'.$h((string)($edit['component_adjustment']['base_labor']['driver']??$edit['labor_driver']??'norm')).'">';
 echo '</form>';
}
if($edit===null){
 echo '<form id="calc-inline-new" method="post" action="'.$workbenchUrl.'"><input type="hidden" name="building_element_id" value=""><input type="hidden" name="building_element_revision" value=""><input type="hidden" name="source_building_id" value=""><input type="hidden" name="draft_id" value="'.$draft.'"><input type="hidden" name="csrf" value="'.$h($csrf).'">';
 if($collaborationEnabled)echo '<input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'"><input type="hidden" name="reason" value="Nieuwe calculatieregel ingevoerd">';
 echo '<input type="hidden" name="line_id" value="">';
 if(!$componentEditorEnabled)echo '<input type="hidden" name="extra_labor_hours" value="">';
 if(getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled')echo '<input type="hidden" name="labor_driver" value="norm">';
 echo '</form>';
}
if($guidedPreset!==null||$conflict!==''){echo '<section id="calc-line-editor" class="panel line-editor'.($edit!==null||$guidedPreset!==null?' is-editing':'').($conflict!==''?' has-conflict':'').'"><h2>'.($edit===null?'Nieuwe calculatieregel':'Calculatieregel wijzigen').'</h2>';
if($edit!==null&&(($edit['material_loss_percent']??null)!==null||($edit['extra_labor_hours']??null)!==null)){
    echo '<p role="alert">Deze regel heeft een opgeslagen calculatiecorrectie. Nettohoeveelheid: '.$h((string)$edit['net_quantity_decimal']).'; materiaalverlies: '.$h((string)($edit['material_loss_percent']??'-')).'%; extra arbeidsuren: '.$h((string)($edit['extra_labor_hours']??'-')).'. Controleer de nettohoeveelheid en correctie voordat je opslaat.</p>';
}
if($conflict!=='')echo '<p role="alert" class="calc-alert">'.$h($conflict).'</p>';
echo '<form method="post" action="'.$workbenchUrl.'">';
echo '<input type="hidden" name="draft_id" value="'.$draft.'">';
echo '<input type="hidden" name="csrf" value="'.$h($csrf).'">';
if($collaborationEnabled)echo '<input type="hidden" name="expected_revision" value="'.$h($expectedRevision).'"><label>Wijzigingsreden <input name="reason" maxlength="1000" required value="'.($conflict!==''?$h((string)($_POST['reason']??'Calculatieregel gewijzigd')):'Calculatieregel gewijzigd').'"></label>';
echo '<input type="hidden" name="line_id" value="'.$editIdValue.'">';
echo '<div class="calc-fields">';
echo '<label>Omschrijving <input name="description" maxlength="500" value="'.$editDescription.'" required></label>';
echo '<label>Kostensoort <select name="cost_type">';
foreach(['labor'=>'Arbeid','material'=>'Materiaal','equipment'=>'Materieel','subcontract'=>'Onderaanneming','other'=>'Overig'] as $key=>$label) {
    echo '<option value="'.$key.'"'.($selectedCost===$key?' selected':'').'>'.$label.'</option>';
}
echo '</select></label>';
echo '<label>Aantal <input type="number" min="'.($collaborationEnabled?'0.0001':'1').'" step="'.($collaborationEnabled?'0.0001':'1').'" name="quantity" value="'.$editQuantity.'" required></label>';
if($collaborationEnabled)echo '<label>Eenheid <input name="unit" maxlength="32" value="'.$editUnit.'" required></label>';
echo '<label>Prijs per eenheid (€) <input type="text" inputmode="decimal" pattern="[0-9]+([,.][0-9]{1,'.($collaborationEnabled?'4':'2').'})?" name="unit_price_eur" value="'.$editPrice.'" placeholder="45,00" required></label>';
if($collaborationEnabled&&getenv('OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED')==='enabled')echo '<fieldset><legend>Optionele calculatiecorrectie</legend><p class="muted">Materiaalverlies alleen bij type Materiaal; extra uren alleen bij type Arbeid. De ingevoerde hoeveelheid is de netto-/basishoeveelheid. Correcties worden bij opslaan doorgerekend en in de revisiereden vastgelegd.</p><label>Materiaalverlies (%) <input type="text" inputmode="decimal" name="material_loss_percent" value="'.$h((string)($edit['material_loss_percent']??'')).'" placeholder="bijv. 8"></label> <label>Extra arbeidsuren <input type="text" inputmode="decimal" name="extra_labor_hours" value="'.$h((string)($edit['extra_labor_hours']??'')).'" placeholder="bijv. 12"></label></fieldset>';
echo '</div><button type="submit">'.($edit===null?'Regel toevoegen':'Wijzigingen opslaan').'</button>';
echo ' <a href="'.$workbenchUrl.'?draft_id='.$draft.'">Sluiten</a>';
echo '</form></section>';}
echo '</div><details class="calc-data-secondary"><summary>Kostenverdeling · details tonen</summary><section class="panel"><h2>Kostenverdeling</h2><dl>';
foreach($typeLabels as $key=>$label) echo '<dt>'.$h($label).'</dt><dd>€ '.number_format($collaborationEnabled?(float)$categoryTotals[$key]:$categoryTotals[$key]/100,2,',','.').'</dd>';
echo '</dl><p class="muted">Deze verdeling bevat directe kosten. De commerciële opbouw en verkoopprijs staan op het tabblad Staart.</p></section></details>';
echo '<details class="calc-data-secondary"><summary>Vraaggestuurd calculeren · voorstellen tonen</summary><section class="panel"><h2>Vraaggestuurd calculeren</h2><p class="muted">Kies een voorziening. Controleer de hoeveelheid en prijs voordat je de voorgestelde regel opslaat.</p><div class="guided-questions">';
foreach($guidedOptions as $key=>$option)echo '<a class="guided-choice" href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;guided='.rawurlencode($key).'#calc-line-editor">'.$h($option[0]).' · + Voorstel</a>';
if($laborRateCatalog!==null)echo '<p><a href="#calc-hours" id="calc-check-hourly-rate">Is het uurtarief nog actueel? Controleer de actieve tarieven in het tabblad Uren voordat je arbeidsregels goedkeurt.</a></p>';
echo '</div><p class="muted">Geen automatische boeking. Bij materiaalverlies wordt alleen een aanvullende materiaalpost voorgesteld; een procentuele berekening op de nettohoeveelheid uit Gebouwen is nog niet gekoppeld. Gebouwhoeveelheden en tarieven zijn nog niet gekoppeld aan deze vragen.</p></section></details>';
if($materialWarning!=='')echo '<section class="panel"><p role="status">'.$h($materialWarning).'</p></section>';
echo '</div><div id="panel-quantities" class="calc-tab-panel" role="tabpanel" aria-labelledby="tab-quantities" hidden>'.$calcQuantityPanelHtml.'</div><div id="panel-history" class="calc-tab-panel" role="tabpanel" aria-labelledby="tab-history" hidden>';
echo '<details class="calc-support-panel"'.(isset($_GET['compare_from'])||isset($_GET['compare_to'])||isset($_GET['compare_page'])||isset($_GET['change_id'])?' open':'').'><summary>Revisies, samenwerking en wijzigingen</summary>';
require __DIR__.'/office-calc-crm-collaboration-panels.php';
require __DIR__.'/office-calc-crm-comparison-panel.php';
echo '</details>';
echo '</div><div id="panel-tail" class="calc-tab-panel" role="tabpanel" aria-labelledby="tab-tail" hidden>';
require __DIR__.'/office-calc-crm-commercial-panel.php';
echo '</div><div id="panel-print" class="calc-tab-panel" role="tabpanel" aria-labelledby="tab-print" hidden><section id="calc-print" class="panel"><h2>Afdrukbeheer</h2>';
if($collaborationEnabled){
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcPrintProjection.php';
    echo '<p>Open een intern afdrukprofiel en kies welke details en kolommen zichtbaar zijn. De calculatie blijft ongewijzigd. Geen offerte of vrijgegeven werkbegroting.</p><div class="calc-print-profile-links">';
    foreach(\Brebo\Office\Calculation\OfficeCalcPrintProjection::PROFILES+$printCompanyProfiles as $profileKey=>$printPreset){
        echo '<a class="guided-choice" href="'.$workbenchUrl.'?draft_id='.$draft.'&amp;print_profile='.$h($profileKey).'" target="_blank" rel="noopener">'.$h($printPreset['label']).' · v'.$printPreset['version'].'</a>';
    }
    echo '</div>';
    if($printProfileWarning!=='')echo '<p role="status">'.$h($printProfileWarning).'</p>';
}else echo '<p>Afdrukprofielen zijn beschikbaar in de gezamenlijke werkbank.</p>';
echo '</section></div><div id="panel-management" class="calc-tab-panel" role="tabpanel" aria-labelledby="tab-management" hidden>';
require __DIR__.'/office-calc-management-panel.php';
require __DIR__.'/office-calc-unit-management-panel.php';
echo '</div></div></div><script nonce="'.$scriptNonce.'" src="/office-test/assets/office-calc-workbench.js" defer></script>';
if ($collaborationEnabled) {
    echo '<script nonce="'.$scriptNonce.'" src="/office-test/assets/office-calc-grid.js" defer></script>';
}
echo '</main></body></html>';
