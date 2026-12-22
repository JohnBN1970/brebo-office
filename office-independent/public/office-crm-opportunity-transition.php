<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
// Native calculation and quotation forms retain same-origin context; never send a cross-site Referer.
header('Referrer-Policy: '.(in_array($_GET['tab']??null,['calculaties','offertes'],true) ? 'same-origin' : 'no-referrer'));
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$method=$_SERVER['REQUEST_METHOD']??'GET';
if (!in_array($method,['GET','POST'],true)) { header('Allow: GET, POST'); http_response_code(405); exit; }
if (getenv('OFFICE_TEST_CRM_ENABLED')!=='enabled' || getenv('OFFICE_CRM_AUTH_MODE')!=='session_only'
    || getenv('OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED')!=='enabled') { http_response_code(503); exit('Deals niet beschikbaar.'); }
$host=$_SERVER['HTTP_HOST']??'';
$allowed=getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowed) || $allowed==='' || !hash_equals($allowed,(string)$host) || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') { http_response_code(403); exit; }
try {
    foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) require_once dirname(__DIR__).'/src/Intake/'.$file;
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $provider=new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
    $operator=$provider->currentOperator();
    if ($operator===null) { header('Location: '.\Brebo\Office\Intake\OfficeMount::route('inloggen'),true,302); exit; }
    $active=$db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 LIMIT 1');
    $active->execute([$operator->operatorId]);
    if (!$active->fetchColumn()) { http_response_code(403); exit('Geen CRM-toegang.'); }
    if (getenv('OFFICE_CRM_OPPORTUNITIES_WRITE_ENABLED')!=='enabled') { http_response_code(403); exit('Deals wijzigen niet ingeschakeld.'); }
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmFunnel.php';
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmOpportunityRepository.php';
} catch (Throwable $e) { http_response_code(503); exit('CRM tijdelijk niet beschikbaar.'); }
$id=filter_var($_GET['id']??0,FILTER_VALIDATE_INT)?:0;
if ($id<1) { http_response_code(400); exit('Ongeldige deal.'); }
$stmt=$db->prepare("SELECT id,title,description,stage,status,revision,relation_id,contact_id,expected_value,expected_close_date,next_action,next_action_at,currency FROM office_crm_opportunities WHERE id=? LIMIT 1");
$stmt->execute([$id]); $item=$stmt->fetch(PDO::FETCH_ASSOC);
if (!$item) { http_response_code(404); exit('Deal niet gevonden.'); }
if (session_status()!==PHP_SESSION_ACTIVE) {
    session_name('BREBO_CRM_OPPORTUNITY_FORM');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/crm','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    if (!session_start()) { http_response_code(503); exit('Formuliersessie niet beschikbaar.'); }
}
if (!isset($_SESSION['crm_opportunity_csrf'])) $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$error='';
$buildingReady=\Brebo\Office\Intake\OfficeMount::isTest() && $operator->canEditCrm && $item['status']==='open' && !in_array($item['stage'],['won','lost'],true) && getenv('OFFICE_CRM_DEAL_MULTI_BUILDINGS_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED')==='enabled';
$choices=[];$linked=[];$missing=[];
if ($buildingReady) {
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmDealBuildingLink.php';
    $linkService=new \Brebo\Office\Crm\OfficeCrmDealBuildingLink($db);
    $linked=$linkService->buildingIds($id);
    $q=$db->prepare("SELECT b.id,b.building_name FROM office_buildings b WHERE b.active=1 AND (EXISTS (SELECT 1 FROM office_building_register_grants g WHERE g.building_id=b.id AND g.operator_id=?) OR EXISTS (SELECT 1 FROM office_project_buildings pb JOIN office_project_memberships m ON m.project_id=pb.project_id WHERE pb.building_id=b.id AND m.operator_id=? AND m.permission IN ('read','manage'))) ORDER BY b.building_name,b.id");
    $q->execute([$operator->operatorId,$operator->operatorId]);$choices=$q->fetchAll(PDO::FETCH_ASSOC);
    $missing=array_diff($linked,array_map('intval',array_column($choices,'id')));
}
$storedStage=(string)$item['stage'];
$next=$item['status']==='open' ? (\Brebo\Office\Crm\OfficeCrmFunnel::NEXT[$storedStage]??[]) : [];
if (getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')==='enabled'
    && getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')==='enabled') {
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmOpportunityProgress.php';
    $enriched=\Brebo\Office\Crm\OfficeCrmOpportunityProgress::enrich($db,[$item],(int)$operator->operatorId);
    $item=$enriched[0]??$item;
    if ($storedStage==='onhold') {
        $resume=$item['workflow_resume_stage']??null;
        $next=is_string($resume)?array_values(array_intersect([$resume,'lost'],\Brebo\Office\Crm\OfficeCrmFunnel::NEXT['onhold'])):[];
    } elseif (!empty($item['workflow_auto_stage'])) {
        $effective=(string)$item['stage'];
        $next=array_values(array_intersect(['onhold','won','lost'],\Brebo\Office\Crm\OfficeCrmFunnel::NEXT[$effective]??[]));
    }
}
if (getenv('OFFICE_CRM_DEAL_STAGE_HISTORY_SCHEMA_VERIFIED')!=='enabled') $next=array_values(array_diff($next,['onhold']));
$directEnabled=\Brebo\Office\Intake\OfficeMount::isTest()
    && getenv('OFFICE_TEST_CRM_DIRECT_PROJECT_TRANSFER_ENABLED')==='enabled'
    && getenv('OFFICE_TEST_CRM_DIRECT_PROJECT_TRANSFER_SCHEMA_VERIFIED')==='enabled';
// Test-only original .calc preview. Independent of calculation editor/launch flags.
$calcPreviewAccess=false;
if (\Brebo\Office\Intake\OfficeMount::isTest() && $operator->canEditCrm
    && getenv('OFFICE_TEST_ARCHIVE_UPLOAD_ENABLED')==='enabled'
    && getenv('OFFICE_TEST_CALC_EXTERNAL_PREVIEW_ENABLED')==='enabled'
    && $item['status']==='open' && in_array($item['stage'],['prospect','opportunity','proposal','negotiation'],true)) {
    require_once dirname(__DIR__).'/src/Approval/OfficeTestSiteAdministratorAccess.php';
    require_once dirname(__DIR__).'/src/Documents/OfficeArchiveUpload.php';
    try {
        $archiveRoot=realpath(getenv('OFFICE_ARCHIVE_UPLOAD_ROOT')?:'/');
        $calcRoot=realpath(getenv('OFFICE_CALC_PREVIEW_UPLOAD_ROOT')?:'/');
        $separateRoot=is_string($archiveRoot)&&is_string($calcRoot)&&$archiveRoot!=='/'&&$calcRoot!=='/'
            && $archiveRoot!==$calcRoot && !str_starts_with($calcRoot,$archiveRoot.'/')
            && !str_starts_with($archiveRoot,$calcRoot.'/');
        $calcPreviewAccess=$separateRoot && $db->query('SELECT DATABASE()')->fetchColumn()==='brebo_office_test'
            && (new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($db))->isAuthorized((string)$operator->operatorId,true);
    } catch (Throwable $e) { $calcPreviewAccess=false; }
}
$calcConfirmAccess=$calcPreviewAccess
    && getenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED')==='enabled'
    && getenv('OFFICE_TEST_CALC_EXTERNAL_HISTORY_ENABLED')==='enabled'
    && getenv('OFFICE_CALC_EXTERNAL_HISTORY_SCHEMA_VERIFIED')==='enabled'
    && getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')==='enabled'
    && getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')==='enabled';
require_once dirname(__DIR__).'/src/Crm/OfficeDealContract.php';
$contracts=new \Brebo\Office\Crm\OfficeDealContract($db);
$manualFlow=$operator->canEditCrm && $contracts::enabled() && in_array($storedStage,$contracts::PHASES,true);
if($manualFlow)$next=array_values(array_diff($contracts::PHASES,[$item['stage']]));
if ($method==='POST') {
    if (!is_string($_POST['csrf']??null) || !hash_equals((string)$_SESSION['crm_opportunity_csrf'],$_POST['csrf'])) {
        http_response_code(403); exit('Ongeldige formulierbeveiliging.');
    }
    $action=is_string($_POST['action']??null)?$_POST['action']:'';
    if(in_array($action,['contract_draft','contract_confirm'],true)){
        if(!$manualFlow){http_response_code(403);exit('Geen toegang tot contractinvoer.');}
        $confirm=$action==='contract_confirm';
        $actor=(int)$operator->operatorId;
        try{
            $data=$contracts->save($item,$actor,$_POST,$_FILES['contract_pdf']??null,$confirm);
        }catch(Throwable $e){
            http_response_code(422);exit('Contract niet opgeslagen. Controleer de actuele revisie, opdrachtgever, datum, bedrag, bevestiging en eventuele PDF. Ga terug naar de deal.');
        }
        $notice=$confirm?'Contract bevestigd · Gegund. Projectoverdracht nog te controleren.':'Contractconcept opgeslagen. De fase is behouden.';
        if($confirm && $directEnabled && !str_contains((string)$item['description'],'PLANBOARD_V25_FICTITIOUS')){
            try{
                $accept=new \Brebo\Office\Crm\OfficeCrmDirectProjectAcceptance($db);
                if($data['document']!==null)$accept->transferForOperator($actor,$id,$data['document'],$data['amount']);
                else $accept->transferManuallyConfirmedForOperator($actor,$id,$data['amount']);
                $notice='Contract bevestigd · Gegund. Directe projectoverdracht geregistreerd.';
            }catch(Throwable $e){
                $notice='Contract bevestigd · Gegund. Controleer de projectkoppeling op Overzicht. Gebruik bij een calculatie of uitgebrachte offerte de bestaande offerteoverdracht.';
            }
        }
        $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
        $_SESSION['contract_notice'][$id]=$notice;
        header('Location: /office-test/crm/verkoopkansen/fase?id='.$id.'&tab=contract',true,303);exit;
    }
    if ($action==='preview_quotation_pdf') {
        $origin=(string)($_SERVER['HTTP_ORIGIN']??'');
        $fetchSite=(string)($_SERVER['HTTP_SEC_FETCH_SITE']??'');
        if (!$operator->canEditCrm || !\Brebo\Office\Intake\OfficeMount::isTest()
            || $item['status']!=='open'
            || getenv('OFFICE_CALC_QUOTATION_DRAFT_ENABLED')!=='enabled'
            || getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')!=='enabled'
            || ($origin!==''&&!hash_equals('https://'.$allowed,$origin))
            || ($fetchSite!==''&&!in_array($fetchSite,['same-origin','none'],true))) {
            http_response_code(403);exit('Offertepreview niet beschikbaar.');
        }
        $quotationId=filter_var($_POST['quotation_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $quotationVersion=filter_var($_POST['quotation_version']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!is_int($quotationId)||!is_int($quotationVersion)) {http_response_code(400);exit('Ongeldige offerteversie.');}
        try {
            require_once dirname(__DIR__).'/src/Quotation/OfficeIssuedQuotationPdf.php';
            $bytes=\Brebo\Office\Quotation\OfficeIssuedQuotationPdf::previewDraft(
                $db,$id,$quotationId,$quotationVersion,(int)$operator->operatorId);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="offerte-concept-deal-'.$id.'-v'.$quotationVersion.'.pdf"');
            header('Content-Length: '.strlen($bytes));
            header('Cache-Control: no-store, private');
            header('X-Robots-Tag: noindex, nofollow, noarchive');
            echo $bytes;
            exit;
        } catch (\DomainException $e) {
            http_response_code(409);exit($e->getMessage());
        } catch (\Throwable $e) {
            error_log('Deal quotation PDF preview failed ('.get_class($e).')');
            http_response_code(503);exit('PDF-preview tijdelijk niet beschikbaar.');
        }
    }
    if ($action==='preview_external_calc') {
        if (!$calcPreviewAccess) {http_response_code(403);exit('Externe calculatieproef niet vrijgegeven.');}
        $origin=(string)($_SERVER['HTTP_ORIGIN']??'');
        $fetchSite=(string)($_SERVER['HTTP_SEC_FETCH_SITE']??'');
        if (($origin!==''&&!hash_equals('https://'.$allowed,$origin))
            || ($fetchSite!==''&&!in_array($fetchSite,['same-origin','none'],true))) {http_response_code(403);exit('Bestandscontrole geweigerd: herkomst van het formulier niet bevestigd. Open de Deal opnieuw.');}
        $store=null;$job=null;$actor=(string)$operator->operatorId;
        try {
            $rev=filter_var($_POST['deal_revision']??null,FILTER_VALIDATE_INT);
            $file=$_FILES['external_calc']??null;
            if ($rev!==(int)$item['revision'] || !is_array($file) || ($file['error']??null)!==UPLOAD_ERR_OK
                || !is_string($file['name']??null) || !is_string($file['tmp_name']??null)
                || !is_int($file['size']??null) || $file['size']<24
                || $file['size']>\Brebo\Office\Documents\OfficeArchiveUpload::MAX_CALC_PREVIEW_BYTES
                || !is_uploaded_file($file['tmp_name'])) throw new DomainException('calc_upload_invalid');
            $bytes=file_get_contents($file['tmp_name'],false,null,0,\Brebo\Office\Documents\OfficeArchiveUpload::MAX_CALC_PREVIEW_BYTES+1);
            if (!is_string($bytes)||strlen($bytes)!==$file['size']||substr($bytes,0,19)!=="\x00\x01\x00\x00Standard Jet DB")
                throw new DomainException('calc_source_invalid');
            $store=new \Brebo\Office\Documents\OfficeArchiveUpload(getenv('OFFICE_CALC_PREVIEW_UPLOAD_ROOT')?:'');
            $job=$store->beginCalcPreview($actor,$file['name'],strlen($bytes),$id,$rev);
            $store->chunk($actor,$job['id'],0,$bytes,hash('sha256',$bytes));
            $message='Bron ontvangen. De afgeschermde importworker voert de leesproef uit. Vernieuw dit tabblad om de uitslag te zien.';
        } catch (Throwable $e) {
            if ($store!==null && $job!==null) {
                try { $store->cancel($actor,$job['id']); } catch (Throwable $ignored) {}
            }
            $message='De bron is niet bevestigd. Controleer het .calc-bestand (maximaal 8 MiB), de Deal-revisie en de importopslag.';
        }
        $_SESSION['external_calc_preview_notice']=['actor'=>$actor,'deal'=>$id,'message'=>$message];
        $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
        header('Location: /office-test/crm/verkoopkansen/fase?id='.$id.'&tab=calculaties',true,303);exit;
    }
    if ($action==='confirm_external_calc') {
        if (!$calcConfirmAccess) {http_response_code(403);exit('Externe bronvrijgave niet beschikbaar.');}
        $origin=(string)($_SERVER['HTTP_ORIGIN']??'');$fetchSite=(string)($_SERVER['HTTP_SEC_FETCH_SITE']??'');
        if (($origin!==''&&!hash_equals('https://'.$allowed,$origin))||($fetchSite!==''&&!in_array($fetchSite,['same-origin','none'],true))) {http_response_code(403);exit;}
        try {
            $revision=filter_var($_POST['deal_revision']??null,FILTER_VALIDATE_INT);
            foreach(['job_id','review_sha256','source_modified_utc','source_sale_ex_vat'] as $name)
                if(!is_string($_POST[$name]??null))throw new DomainException('Ongeldige bronbevestiging.');
            if($revision!==(int)$item['revision']||($_POST['confirm_source']??null)!=='yes')throw new DomainException('Bevestiging of actuele Deal-revisie ontbreekt.');
            require_once dirname(__DIR__).'/src/Calculation/OfficeCalcExternalHistoryStore.php';
            $actor=(int)$operator->operatorId;
            $uploads=new \Brebo\Office\Documents\OfficeArchiveUpload(getenv('OFFICE_CALC_PREVIEW_UPLOAD_ROOT')?:'');
            $rights=static fn(PDO $db,int $reviewer,int $opportunity):bool=>$reviewer===$actor&&$opportunity===$id;
            $result=(new \Brebo\Office\Calculation\OfficeCalcExternalHistoryStore($db))->importConfirmedUpload($id,$revision,$actor,
                $_POST['job_id'],$_POST['review_sha256'],trim($_POST['source_modified_utc']),trim(str_replace(',','.',$_POST['source_sale_ex_vat'])),$rights,$uploads);
            $_SESSION['quotation_number_notice']=match($result['status']??'') {
                'external_confirmed'=>'Eerste financiële bron bevestigd. Offerte- en klantacceptatie blijven afzonderlijke stappen.',
                'historical_revision_stored'=>'Nieuwe .calc-bron als revisie aan dezelfde calculatie toegevoegd. De actieve calculatie is niet gewijzigd.',
                'already_registered'=>'Deze .calc-bron was al bekend. Er is geen dubbele calculatie of revisie aangemaakt.',
                default=>'De bron is verwerkt in de bestaande calculatiehistorie.'
            };
            $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
            header('Location: /office-test/calculatie/samenwerken?draft_id='.$result['draft_id'],true,303);exit;
        } catch (Throwable $e) {
            $_SESSION['external_calc_preview_notice']=['actor'=>(string)$operator->operatorId,'deal'=>$id,
                'message'=>'Bron niet vrijgegeven. Controleer bronidentiteit, interne WpCalc-datum of ontbrekende UTC-bestandsdatum, verkoopwaarde, rechten en of de Deal-calculatie nog leeg is.'];
            $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
            header('Location: /office-test/crm/verkoopkansen/fase?id='.$id.'&tab=calculaties',true,303);exit;
        }
    }
    if (in_array($action,['customer_intake_issue','customer_intake_send','customer_intake_revoke','customer_intake_review'],true)) {
        require_once dirname(__DIR__).'/src/Crm/OfficeDealCustomerIntakePanel.php';
        $origin=(string)($_SERVER['HTTP_ORIGIN']??'');
        $fetchSite=(string)($_SERVER['HTTP_SEC_FETCH_SITE']??'');
        if (!$operator->canEditCrm || !\Brebo\Office\Crm\OfficeDealCustomerIntakePanel::available()
            || ($origin!==''&&!hash_equals('https://'.$allowed,$origin))
            || ($fetchSite!==''&&!in_array($fetchSite,['same-origin','none'],true))) {http_response_code(403);exit('Klantintake niet vrijgegeven.');}
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        try {
            $result=\Brebo\Office\Crm\OfficeDealCustomerIntakePanel::handle($db,$id,(int)$operator->operatorId,$_POST,time());
            $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
            if (isset($result['issued'],$result['draft'])) {
                $preview=\Brebo\Office\Crm\OfficeDealCustomerIntakePanel::preview($db,$id,(int)$operator->operatorId,$_SESSION['crm_opportunity_csrf'],$result['issued'],$result['draft']);
                echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Klantuitnodiging · Office</title><link rel="stylesheet" href="/office-test/assets/office-forms.css"></head><body class="office-deal-invitation"><main>'.$preview.'</main></body></html>';
                exit;
            }
            $_SESSION['deal_customer_intake_notice']=['id'=>$id,'message'=>$result['notice']];
        } catch (Throwable $e) {
            // No secret-bearing exception, POST body or mail content in the log/response.
            $_SESSION['deal_customer_intake_notice']=['id'=>$id,'message'=>'De actie is geweigerd of niet bevestigd. Controleer de actuele Deal, uitnodiging, rechten en bij verzending de Office-mailregistratie.'];
        }
        header('Location: /office-test/crm/verkoopkansen/fase?id='.$id.'&tab=communicatie',true,303);exit;
    }
    if ($action==='save_deal_intake') {
        if (!$operator->canEditCrm || $item['status']!=='open' || !\Brebo\Office\Intake\OfficeMount::isTest() || !(getenv('OFFICE_CRM_DEAL_INTAKE_SCHEMA_VERIFIED')==='enabled')) {http_response_code(403);exit('Deal-intake niet vrijgegeven.');}
        try {
            require_once dirname(__DIR__).'/src/Crm/OfficeCrmDealIntake.php';
            $revision=filter_var($_POST['intake_revision']??null,FILTER_VALIDATE_INT);
            $values=$_POST['intake']??null;
            $reason=$_POST['intake_reason']??null;
            if (!is_int($revision) || !is_array($values) || !is_string($reason)) throw new DomainException('Ongeldige invoer');
            (new \Brebo\Office\Crm\OfficeCrmDealIntake($db))->save($id,(int)$operator->operatorId,$revision,$values,$reason);
            $_SESSION['deal_intake_notice']='Deal-aanvullingen opgeslagen met wijzigingshistorie.';
            $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
            header('Location: '.\Brebo\Office\Intake\OfficeMount::route('crm/verkoopkansen/fase').'?id='.$id.'&tab=overzicht',true,303);exit;
        } catch (DomainException $e) {http_response_code(409);exit('Deal-intake niet opgeslagen: '.$e->getMessage());}
        catch (Throwable $e) {http_response_code(503);exit('Deal-intake tijdelijk niet beschikbaar.');}
    }
    if (in_array($action,['propose_quotation_ai','review_quotation_ai','discard_quotation_ai'],true)) {
        $origin=(string)($_SERVER['HTTP_ORIGIN']??'');$fetchSite=(string)($_SERVER['HTTP_SEC_FETCH_SITE']??'');
        if (!$operator->canEditCrm || !\Brebo\Office\Intake\OfficeMount::isTest()
            || getenv('OFFICE_CALC_QUOTATION_DRAFT_ENABLED')!=='enabled'
            || getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')!=='enabled'
            || ($origin!==''&&!hash_equals('https://'.$allowed,$origin))
            || ($fetchSite!==''&&!in_array($fetchSite,['same-origin','none'],true))) {http_response_code(403);exit('Offertebewerking niet vrijgegeven.');}
        require_once dirname(__DIR__).'/src/Quotation/OfficeCalculationQuotationDraft.php';
        $actor=(int)$operator->operatorId;
        $quote=filter_var($_POST['quotation_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $version=filter_var($_POST['quotation_version']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $hash=$_POST['snapshot_sha256']??null;
        $identity=['actor'=>$actor,'deal'=>$id,'quote'=>$quote,'version'=>$version,'hash'=>$hash];
        try {
            if (!is_int($quote)||!is_int($version)||!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))
                throw new DomainException('Ongeldige offerteversie.');
            $saved=$_SESSION['quotation_ai_proposal']??null;
            $matches=is_array($saved)&&($saved['identity']??null)===$identity&&($saved['expires']??0)>=time();
            if ($action==='discard_quotation_ai') {
                if ($matches) unset($_SESSION['quotation_ai_proposal']);
                $message='AI-voorstel verworpen; de opgeslagen offerte blijft ongewijzigd.';
            } elseif ($action==='propose_quotation_ai') {
                $proposal=\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::proposeCustomerText($db,$id,$quote,$version,$actor,$hash,($_POST['confirm_ai_context']??null)==='yes');
                $_SESSION['quotation_ai_proposal']=['identity'=>$identity,'expires'=>time()+1800,'text'=>$proposal['text']];
                $message='AI-tekstvoorstel ontvangen. Controleer en bewerk het voorstel; er is nog geen offerteversie opgeslagen.';
            } else {
                if (!$matches || !is_array($_POST['reviewed_text']??null) || !is_array($saved['text']??null)
                    || array_diff_key($_POST['reviewed_text'],$saved['text']) || array_diff_key($saved['text'],$_POST['reviewed_text'])) throw new DomainException('Vraag eerst een actueel AI-tekstvoorstel aan en beoordeel alle getoonde onderdelen.');
                $next=\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::reviewAiCustomerText($db,$id,$quote,$version,$actor,$hash,$_POST['reviewed_text'],($_POST['confirm_reviewed_text']??null)==='yes');
                unset($_SESSION['quotation_ai_proposal']);
                $message='Beoordeelde tekst opgeslagen in conceptversie '.$next.'. De prijs en termijnen zijn ongewijzigd.';
            }
        } catch (DomainException $e) {
            $message=$e->getMessage();
        } catch (Throwable $e) {
            $message='AI-offertebewerking niet bevestigd. De handmatige offertebewerking blijft beschikbaar.';
        }
        $_SESSION['quotation_ai_notice']=['actor'=>$actor,'deal'=>$id,'message'=>$message];
        $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
        header('Location: /office-test/crm/verkoopkansen/fase?id='.$id.'&tab=offertes',true,303);exit;
    }
    if (in_array($action, ['set_quotation_sale_price', 'approve_quotation'], true)) {
        if (!$operator->canEditCrm || !\Brebo\Office\Intake\OfficeMount::isTest()
            || getenv('OFFICE_CALC_QUOTATION_DRAFT_ENABLED')!=='enabled'
            || getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')!=='enabled') {http_response_code(403);exit('Offertebewerking niet vrijgegeven.');}
        $quotationId=filter_var($_POST['quotation_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $quotationVersion=filter_var($_POST['quotation_version']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $salePrice=$_POST['sale_price']??null;
        if (!is_int($quotationId) || !is_int($quotationVersion) || ($action==='set_quotation_sale_price' && !is_string($salePrice))) {
            http_response_code(400);exit('Ongeldige offerteversie of verkoopprijs.');
        }
        try {
            require_once dirname(__DIR__).'/src/Quotation/OfficeCalculationQuotationDraft.php';
            if ($action==='approve_quotation') {
                \Brebo\Office\Quotation\OfficeCalculationQuotationDraft::approve($db,$id,$quotationId,$quotationVersion,(int)$operator->operatorId);
                $_SESSION['quotation_number_notice']='Offerteversie '.$quotationVersion.' goedgekeurd.';
            } else {
                $version=\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::setSalePrice($db,$id,$quotationId,$quotationVersion,(int)$operator->operatorId,trim($salePrice),
                    isset($_POST['term_schedule']) ? (is_string($_POST['term_schedule']) ? $_POST['term_schedule'] : throw new DomainException('Ongeldig termijnschema.')) : null,
                    isset($_POST['customer_text']) ? (is_array($_POST['customer_text']) ? $_POST['customer_text'] : throw new DomainException('Ongeldige offertetekst.')) : null,
                    ($_POST['generate_customer_text']??null)==='1');
                $_SESSION['quotation_number_notice']='Offerte opgeslagen in nieuwe offerteversie '.$version.'.';
            }
            header('Location: /office-test/crm/verkoopkansen/fase?id='.$id.'&tab=offertes',true,303);exit;
        } catch (\DomainException $e) {http_response_code(409);exit($e->getMessage());}
        catch (\Throwable $e) {http_response_code(503);exit('Offertebewerking tijdelijk niet beschikbaar.');}
    }
    if ($action==='create_quotation_draft') {
        if (!$operator->canEditCrm || !\Brebo\Office\Intake\OfficeMount::isTest()
            || getenv('OFFICE_CALC_QUOTATION_DRAFT_ENABLED')!=='enabled'
            || getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')!=='enabled'
            || getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')!=='enabled') {
            http_response_code(403); exit('Offerteconcepten niet vrijgegeven.');
        }
        $sourceDraft=filter_var($_POST['source_draft']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $sourceVersion=filter_var($_POST['source_version']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!is_int($sourceDraft) || !is_int($sourceVersion)) {http_response_code(400);exit('Ongeldige calculatierevisie.');}
        try {
            require_once dirname(__DIR__).'/src/Quotation/OfficeCalculationQuotationDraft.php';
            $created=\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::create($db,$id,$sourceDraft,$sourceVersion,(int)$operator->operatorId);
            $_SESSION['quotation_number_notice']='Offerteconcept #'.$created.' vastgelegd; nog niet goedgekeurd of uitgegeven.';
            header('Location: /office-test/crm/verkoopkansen/fase?id='.$id.'&tab=offertes',true,303);exit;
        } catch (\DomainException $e) {http_response_code(409);exit('Offerteconcept niet aangemaakt: '.$e->getMessage());}
        catch (\Throwable $e) {http_response_code(503);exit('Offerteconcept tijdelijk niet beschikbaar.');}
    }
    if (in_array($action,['accept_issued_quotation','review_issued_quotation_revision'],true)) {
        if (!$operator->canEditCrm || !\Brebo\Office\Intake\OfficeMount::isTest()) {http_response_code(403);exit;}
        try {
            require_once dirname(__DIR__).'/src/Quotation/OfficeIssuedQuotationProjectAcceptance.php';
            $service=new \Brebo\Office\Quotation\OfficeIssuedQuotationProjectAcceptance($db);
            $quotationId=(int)filter_var($_POST['quotation_id']??null,FILTER_VALIDATE_INT);
            $quotationVersion=(int)filter_var($_POST['quotation_version']??null,FILTER_VALIDATE_INT);
            if ($action==='review_issued_quotation_revision') {
                $service->reviewAwardedRevision((int)$operator->operatorId,$id,$quotationId,$quotationVersion,
                    (int)filter_var($_POST['deal_revision']??null,FILTER_VALIDATE_INT));
                $_SESSION['quotation_number_notice']='De actuele Deal-revisie is gecontroleerd voor deze calculatie.';
                header('Location: /office-test/crm/verkoopkansen/fase?id='.$id.'&tab=offertes',true,303);
                exit;
            }
            $project=$service->accept((int)$operator->operatorId,$id,$quotationId,$quotationVersion,
                (int)filter_var($_POST['evidence_document_id']??null,FILTER_VALIDATE_INT));
            header('Location: '.\Brebo\Office\Intake\OfficeMount::route('projecten/detail',['id'=>$project['project_id']]),true,303);
            exit;
        } catch (Throwable $e) {
            if ($action==='review_issued_quotation_revision') {
                http_response_code(409);exit('De revisiecontrole is niet vastgelegd. Vernieuw de Deal en controleer de offerte en bevoegdheden.');
            }
            http_response_code(409);exit('Overdracht geweigerd. Controleer de gunning, verzending, klantbewijs, calculatiecontrole en bevoegdheden.');
        }
    }
    if ($action==='issue_quotation_number') {
        // This records an immutable number for an ALREADY approved exact version.
        // It does not send the quotation or mark it accepted.
        $enabled=\Brebo\Office\Intake\OfficeMount::isTest()
            && getenv('OFFICE_CRM_ORDER_QUOTATION_SCHEMA_VERIFIED')==='enabled'
            && getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')==='enabled';
        if (!$enabled || !$operator->canEditCrm) { http_response_code(403); exit('Offerte-uitgifte niet beschikbaar.'); }
        $quotationId=filter_var($_POST['quotation_id']??null,FILTER_VALIDATE_INT);
        $quotationVersion=filter_var($_POST['quotation_version']??null,FILTER_VALIDATE_INT);
        if (!is_int($quotationId) || !is_int($quotationVersion) || min($quotationId,$quotationVersion)<1) {
            http_response_code(400); exit('Ongeldige offerteversie.');
        }
        try {
            $db->beginTransaction();
            $rights=$db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
            $rights->execute([(int)$operator->operatorId]);
            if (!$rights->fetchColumn()) throw new \DomainException('Geen uitgifterecht.');
            $dealLock=$db->prepare('SELECT id FROM office_crm_opportunities WHERE id=? AND status=\'open\' AND stage IN (\'prospect\',\'opportunity\',\'proposal\',\'negotiation\') FOR UPDATE');
            $dealLock->execute([$id]);
            if (!$dealLock->fetchColumn()) throw new \DomainException('Deal niet beschikbaar voor offerte-uitgifte.');
            $offer=$db->prepare("SELECT q.id FROM office_quotations q
                JOIN office_quotation_versions v ON v.quotation_id=q.id AND v.version=?
                JOIN office_quotation_budget_bindings b ON b.quotation_id=v.quotation_id AND b.quotation_version=v.version AND b.opportunity_id=q.opportunity_id
                JOIN office_calc_crm_drafts d ON d.id=b.draft_id AND d.opportunity_id=b.opportunity_id AND d.project_id IS NULL
                WHERE q.id=? AND q.opportunity_id=? AND q.version=? AND q.status='approved'
                  AND q.approved_by IS NOT NULL AND q.approved_at IS NOT NULL
                  AND (d.created_by=? OR EXISTS (SELECT 1 FROM office_calc_crm_draft_collaborators k WHERE k.draft_id=d.id AND k.operator_id=?)) FOR UPDATE");
            $offer->execute([$quotationVersion,$quotationId,$id,$quotationVersion,(int)$operator->operatorId,(int)$operator->operatorId]);
            if (!$offer->fetchColumn()) throw new \DomainException('Exacte goedgekeurde offerteversie ontbreekt.');
            require_once dirname(__DIR__).'/src/Crm/OfficeOrderNumbers.php';
            $number=\Brebo\Office\Crm\OfficeOrderNumbers::reserveQuotation($db,$quotationId,$quotationVersion,$id);
            $db->commit();
            $_SESSION['quotation_number_notice']='Offertenummer '.$number.' vastgelegd. Verzending is nog niet bevestigd.';
            $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
            header('Location: /office-test/crm/verkoopkansen/fase?id='.$id.'&tab=offertes',true,303);
            exit;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Deal quotation number issue failed ('.get_class($e).')');
            http_response_code(409);
            exit('Offertenummer niet vastgelegd. Controleer de goedkeuring, calculatiegrondslag en nummerregistratie.');
        }
    }
    if ($action==='register_external_change') {
        if (!$operator->canEditCrm || getenv('OFFICE_CRM_DEAL_FORMAL_REVISION_SCHEMA_VERIFIED')!=='enabled') {http_response_code(403);exit;}
        require_once dirname(__DIR__).'/src/Crm/OfficeExternalChangeRequestWriter.php';
        try {
            $db->beginTransaction();
            $q=$db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
            $q->execute([(int)$operator->operatorId]);
            if (!$q->fetchColumn()) throw new \DomainException('Geen schrijfrecht.');
            $field=static function(string $key): string {
                if (!is_string($_POST[$key]??null)) throw new \InvalidArgumentException('Ongeldige invoer.');
                return $_POST[$key];
            };
            $received=str_replace('T',' ',$field('received_at')).':00';
            (new \Brebo\Office\Crm\OfficeExternalChangeRequestWriter($db))->register($id,(int)$operator->operatorId,$field('requester'),$received,$field('reason'),$field('evidence'),['scope'=>$field('impact_scope'),'cost'=>$field('impact_cost'),'planning'=>$field('impact_planning')],(string)$item['stage']);
            $db->commit();
            $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
            $_SESSION['external_change_notice']='Wijzigingsverzoek geregistreerd.';
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            http_response_code(422);exit('Registratie niet bevestigd. Ga terug en controleer de invoer.');
        }
        header('Location: /office-test/crm/verkoopkansen/fase?id='.$id.'&tab=wijzigingen',true,303);exit;
    }
    $historyEnabled=getenv('OFFICE_CRM_DEAL_MUTATION_HISTORY_SCHEMA_VERIFIED')==='enabled';
    $snapshot=static function(string $action) use ($db,$id): array {
        $columns=match($action) {
            'save_deal_details'=>'title,description',
            'save_commercial'=>'expected_value,expected_close_date,next_action,next_action_at',
            'save_contract_basis'=>'contract_basis',
            'save_regie_ceiling'=>'regie_ceiling',
            default=>null
        };
        if ($columns!==null) {
            $q=$db->prepare('SELECT '.$columns.' FROM office_crm_opportunities WHERE id=? FOR UPDATE');
            $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new DomainException('Deal ontbreekt.');
            return $row;
        }
        if ($action==='save_deal_categories') {
            $q=$db->prepare('SELECT category_code FROM office_crm_deal_categories WHERE opportunity_id=? ORDER BY category_code FOR UPDATE');
            $q->execute([$id]);return ['categories'=>$q->fetchAll(PDO::FETCH_COLUMN)];
        }
        if ($action==='save_deal_team') {
            $q=$db->prepare('SELECT role_code,person_id FROM office_crm_deal_team WHERE opportunity_id=? ORDER BY role_code FOR UPDATE');
            $q->execute([$id]);return ['team'=>$q->fetchAll(PDO::FETCH_KEY_PAIR)];
        }
        throw new LogicException('Unknown history action.');
    };
    $beforeMutation=static function() use ($historyEnabled,$snapshot,$action,$db,$id): array {
        if (!$historyEnabled) return [];
        $q=$db->prepare('SELECT id FROM office_crm_opportunities WHERE id=? FOR UPDATE');
        $q->execute([$id]);if (!$q->fetchColumn()) throw new DomainException('Deal ontbreekt.');
        return $snapshot($action);
    };
    $recordMutation=static function(array $before,int $revision) use ($historyEnabled,$snapshot,$action,$db,$id,$operator): void {
        if (!$historyEnabled) return;
        require_once dirname(__DIR__).'/src/Crm/OfficeDealMutationHistory.php';
        (new \Brebo\Office\Crm\OfficeDealMutationHistory($db))->record($id,(int)$operator->operatorId,$revision+1,$before,$snapshot($action),($_POST['save_source']??'')==='autosave'?'autosave':'manual');
    };
    if ($action==='save_deal_categories') {
        if (!$operator->canEditCrm || $item['status']!=='open' || in_array($item['stage'],['won','lost'],true) || getenv('OFFICE_CRM_DEAL_CATEGORIES_SCHEMA_VERIFIED')!=='enabled') {http_response_code(403);exit;}
        $catalog=['montage'=>'Montage','kozijnen'=>'Kozijnen','glas'=>'Glas','inspectie'=>'Inspectie','advies'=>'Advies','onderhoud'=>'Onderhoud','mjop'=>'MJOP','projectmanagement'=>'Projectmanagement'];
        $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT);
        $categories=$_POST['categories']??[];
        if (!$revision || $revision<1 || !is_array($categories) || count($categories)>count($catalog)) {http_response_code(400);exit;}
        foreach ($categories as $category) if (!is_string($category)||!isset($catalog[$category])) {http_response_code(400);exit;}
        $categories=array_unique($categories);
        try {
            $db->beginTransaction();
            $before=$beforeMutation();
            $q=$db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
            $q->execute([$operator->operatorId]);if (!$q->fetchColumn()) throw new DomainException('Geen schrijfrecht.');
            $q=$db->prepare("UPDATE office_crm_opportunities SET revision=revision+1 WHERE id=? AND revision=? AND status='open' AND stage NOT IN ('won','lost')");
            $q->execute([$id,$revision]);if ($q->rowCount()!==1) throw new DomainException('Deal intussen gewijzigd.');
            $q=$db->prepare('DELETE FROM office_crm_deal_categories WHERE opportunity_id=?');$q->execute([$id]);
            $q=$db->prepare('INSERT INTO office_crm_deal_categories (opportunity_id,category_code,assigned_by) VALUES (?,?,?)');
            foreach ($categories as $category) $q->execute([$id,$category,$operator->operatorId]);
            $recordMutation($before,(int)$revision);
            $db->commit();$_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
            header('Location: /office-test/crm/verkoopkansen/fase?id='.$id,true,303);exit;
        } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();$_SESSION['deal_category_error']=$id;header('Location: /office-test/crm/verkoopkansen/fase?id='.$id,true,303);exit;}
    }
    if ($action==='save_deal_team') {
        if (!$operator->canEditCrm || $item['status']!=='open' || in_array($item['stage'],['won','lost'],true) || getenv('OFFICE_CRM_DEAL_TEAM_SCHEMA_VERIFIED')!=='enabled') {http_response_code(403);exit;}
        $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT);
        if (!$revision || $revision<1) {http_response_code(400);exit;}
        $team=[];
        foreach (['responsible','backup','calculator','reviewer'] as $role) {
            $raw=$_POST[$role]??null;
            if ($raw==='') {$team[$role]=null;continue;}
            $person=is_string($raw)?filter_var($raw,FILTER_VALIDATE_INT):false;
            if (!$person || $person<1) {http_response_code(400);exit;}
            $team[$role]=$person;
        }
        if ($team['responsible']!==null && $team['responsible']===$team['backup']) {
            $_SESSION['deal_team_validation']=['id'=>$id,'revision'=>$revision,'team'=>$team];
            header('Location: /office-test/crm/verkoopkansen/fase?id='.$id,true,303);exit;
        }
        try {
            $db->beginTransaction();
            $before=$beforeMutation();
            $q=$db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
            $q->execute([$operator->operatorId]);if (!$q->fetchColumn()) throw new DomainException('Geen schrijfrecht.');
            $q=$db->prepare('SELECT id FROM office_inzet_people WHERE id=? AND active=1 FOR UPDATE');
            foreach (array_unique(array_filter($team)) as $person) {$q->execute([$person]);if (!$q->fetchColumn()) throw new DomainException('Medewerker niet actief.');}
            $q=$db->prepare("UPDATE office_crm_opportunities SET revision=revision+1 WHERE id=? AND revision=? AND status='open' AND stage NOT IN ('won','lost')");
            $q->execute([$id,$revision]);if ($q->rowCount()!==1) throw new DomainException('Deal intussen gewijzigd.');
            $q=$db->prepare('DELETE FROM office_crm_deal_team WHERE opportunity_id=?');$q->execute([$id]);
            $q=$db->prepare('INSERT INTO office_crm_deal_team (opportunity_id,role_code,person_id,assigned_by) VALUES (?,?,?,?)');
            foreach ($team as $role=>$person) if ($person!==null) $q->execute([$id,$role,$person,$operator->operatorId]);
            $recordMutation($before,(int)$revision);
            $db->commit();$_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
            header('Location: /office-test/crm/verkoopkansen/fase?id='.$id,true,303);exit;
        } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();http_response_code(409);exit('Dealorganisatie niet opgeslagen. Ververs de pagina.');}
    }
    if ($action==='save_commercial') {
        if (!$operator->canEditCrm || $item['status']!=='open' || in_array($item['stage'],['won','lost'],true)) {http_response_code(403);exit;}
        $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT);
        $fields=[];
        foreach (['expected_value','expected_close_date','next_action','next_action_at'] as $key) {
            $fields[$key]=is_string($_POST[$key]??null)?trim($_POST[$key]):null;
        }
        $dateValid=static function($value,$format) {
            if ($value==='') return true;
            if (!is_string($value)) return false;
            $d=DateTimeImmutable::createFromFormat('!'.$format,$value);
            return $d!==false && $d->format($format)===$value && (int)$d->format('Y')>=1000;
        };
        $valid=$revision && $revision>0 && !in_array(null,$fields,true)
            && ($fields['expected_value']==='' || preg_match('/^[0-9]{1,12}(?:[.,][0-9]{1,2})?$/D',$fields['expected_value']))
            && strlen($fields['next_action'])<=255
            && $dateValid($fields['expected_close_date'],'Y-m-d')
            && $dateValid($fields['next_action_at'],'Y-m-d\TH:i');
        if ($valid) {
            try {
                $db->beginTransaction();
            $before=$beforeMutation();
                $q=$db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
                $q->execute([$operator->operatorId]);if (!$q->fetchColumn()) throw new DomainException('Geen schrijfrecht.');
                $q=$db->prepare("UPDATE office_crm_opportunities SET expected_value=?,expected_close_date=?,next_action=?,next_action_at=?,revision=revision+1 WHERE id=? AND revision=? AND status='open' AND stage NOT IN ('won','lost')");
                $q->execute([$fields['expected_value']===''?null:str_replace(',','.',$fields['expected_value']),$fields['expected_close_date']?:null,$fields['next_action']===''?null:$fields['next_action'],$fields['next_action_at']===''?null:str_replace('T',' ',$fields['next_action_at']).':00',$id,$revision]);
                if ($q->rowCount()!==1) throw new DomainException('Deal intussen gewijzigd.');
                $recordMutation($before,(int)$revision);
            $db->commit();$_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
                header('Location: /office-test/crm/verkoopkansen/fase?id='.$id,true,303);exit;
            } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();}
        }
        $_SESSION['deal_commercial_error']=['id'=>$id,'revision'=>$revision,'fields'=>$fields];
        header('Location: /office-test/crm/verkoopkansen/fase?id='.$id,true,303);exit;
    }
    if ($action==='save_regie_ceiling') {
        if (!$operator->canEditCrm || $item['status']!=='open' || in_array($item['stage'],['won','lost'],true) || getenv('OFFICE_CRM_DEAL_REGIE_CEILING_SCHEMA_VERIFIED')!=='enabled' || getenv('OFFICE_CRM_DEAL_CONTRACT_BASIS_SCHEMA_VERIFIED')!=='enabled') {http_response_code(403);exit;}
        $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT);
        $enabled=$_POST['ceiling_enabled']??'0';
        $amount=is_string($_POST['regie_ceiling']??null)?str_replace(',','.',trim($_POST['regie_ceiling'])):'';
        try {
            if (!$revision || $revision<1 || !in_array($enabled,['0','1'],true) || ($enabled==='1' && (!preg_match('/^[0-9]{1,12}(?:[.][0-9]{1,2})?$/D',$amount) || !preg_match('/[1-9]/',$amount)))) throw new DomainException('Ongeldig plafond.');
            $db->beginTransaction();
            $before=$beforeMutation();
            $q=$db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
            $q->execute([$operator->operatorId]);if (!$q->fetchColumn()) throw new DomainException('Geen schrijfrecht.');
            $q=$db->prepare("SELECT contract_basis,regie_ceiling FROM office_crm_opportunities WHERE id=? AND revision=? AND status='open' AND stage NOT IN ('won','lost') FOR UPDATE");
            $q->execute([$id,$revision]);$current=$q->fetch(PDO::FETCH_ASSOC);
            if (!$current || !in_array($current['contract_basis'],['time_materials','mixed'],true)) throw new DomainException('Plafond niet toegestaan.');
            $q=$db->prepare("UPDATE office_crm_opportunities SET regie_ceiling=?,revision=revision+1 WHERE id=? AND revision=?");
            $q->execute([$enabled==='1'?$amount:null,$id,$revision]);
            if ($q->rowCount()!==1) throw new DomainException('Deal intussen gewijzigd.');
            $q=$db->prepare('INSERT INTO office_crm_deal_ceiling_history (opportunity_id,old_amount,new_amount,changed_by,deal_revision) VALUES (?,?,?,?,?)');
            $q->execute([$id,$current['regie_ceiling'],$enabled==='1'?$amount:null,$operator->operatorId,$revision+1]);
            $recordMutation($before,(int)$revision);
            $db->commit();$_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
        } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();$_SESSION['deal_ceiling_error']=$id;}
        header('Location: /office-test/crm/verkoopkansen/fase?id='.$id,true,303);exit;
    }
    if ($action==='save_contract_basis') {
        if (!$operator->canEditCrm || $item['status']!=='open' || in_array($item['stage'],['won','lost'],true) || getenv('OFFICE_CRM_DEAL_CONTRACT_BASIS_SCHEMA_VERIFIED')!=='enabled') {http_response_code(403);exit;}
        $basis=$_POST['contract_basis']??null;
        $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT);
        if (!is_string($basis)||!in_array($basis,['fixed','time_materials','mixed'],true)||!$revision||$revision<1) {http_response_code(400);exit('Ongeldige soort Deal.');}
        try {
            $db->beginTransaction();
            $before=$beforeMutation();
            $q=$db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
            $q->execute([$operator->operatorId]);
            if (!$q->fetchColumn()) throw new DomainException('Geen schrijfrecht.');
            if ($basis==='fixed' && getenv('OFFICE_CRM_DEAL_REGIE_CEILING_SCHEMA_VERIFIED')==='enabled') {
                $q=$db->prepare('SELECT regie_ceiling FROM office_crm_opportunities WHERE id=? FOR UPDATE');$q->execute([$id]);
                if ($q->fetchColumn()!==null) throw new DomainException('Verwijder eerst het regieplafond.');
            }
            $q=$db->prepare("UPDATE office_crm_opportunities SET contract_basis=?,revision=revision+1 WHERE id=? AND revision=? AND status='open' AND stage NOT IN ('won','lost')");
            $q->execute([$basis,$id,$revision]);
            if ($q->rowCount()!==1) throw new DomainException('Deal intussen gewijzigd.');
            $recordMutation($before,(int)$revision);
            $db->commit();
            $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
            header('Location: /office-test/crm/verkoopkansen/fase?id='.$id,true,303);exit;
        } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();http_response_code(409);exit('Soort Deal niet opgeslagen. Ververs de pagina.');}
    }
    if ($action==='save_deal_details') {
        if (!$operator->canEditCrm || $item['status']!=='open' || in_array($item['stage'],['won','lost'],true)) { http_response_code(403); exit('Deal wijzigen niet toegestaan.'); }
        $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT);
        $title=is_string($_POST['title']??null)?trim($_POST['title']):'';
        $description=is_string($_POST['description']??null)?trim($_POST['description']):'';
        if ($revision===false || $revision<1 || $title==='' || strlen($title)>255 || strlen($description)>60000) { http_response_code(400); exit('Ongeldige dealgegevens.'); }
        try {
            $db->beginTransaction();
            $before=$beforeMutation();
            $p=$db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
            $p->execute([$operator->operatorId]);
            if (!$p->fetchColumn()) throw new DomainException('Geen schrijfrecht.');
            $q=$db->prepare("UPDATE office_crm_opportunities SET title=?,description=?,revision=revision+1 WHERE id=? AND revision=? AND status='open' AND stage NOT IN ('won','lost')");
            $q->execute([$title,$description,$id,$revision]);
            if ($q->rowCount()!==1) throw new DomainException('Deal intussen gewijzigd.');
            $recordMutation($before,(int)$revision);
            $db->commit();
            $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
            header('Location: /office-test/crm/verkoopkansen/fase?id='.$id,true,303); exit;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            http_response_code(409); exit('Deal niet opgeslagen. Ververs de pagina.');
        }
    }
    if ($action==='create_building' && ($_POST['building_action']??null)==='search_pdok') {
        if (!$buildingReady || $missing!==[] || getenv('OFFICE_BUILDING_CREATE_ENABLED')!=='enabled' || getenv('OFFICE_BUILDING_BAG_SCHEMA_VERIFIED')!=='enabled') {http_response_code(403);exit;}
        $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT);
        if ($revision===false || $revision!==(int)$item['revision']) {http_response_code(409);exit('Ververs de deal.');}
        $pdokForm=is_array($_POST['new_building']??null)?$_POST['new_building']:[];
        unset($pdokForm['pdok_results']);
        try {
            require_once dirname(__DIR__).'/src/Buildings/OfficePdokAddressLookup.php';
            require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateForm.php';
            $query=\Brebo\Office\Buildings\OfficeBuildingCreateForm::searchQuery($pdokForm);
            if (!is_string($query)) throw new DomainException('Invalid query');
            $pdokForm['pdok_results']=(new \Brebo\Office\Buildings\OfficePdokAddressLookup())->search($query);
            if ($pdokForm['pdok_results']===[]) $error='Geen BAG-adressen gevonden.';
        } catch (Throwable $e) {$error='PDOK zoeken mislukt.';}
    } else {
    if ($action==='create_building') {
        if (!$buildingReady || $missing!==[] || getenv('OFFICE_BUILDING_CREATE_ENABLED')!=='enabled') {http_response_code(403);exit;}
        $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT);
        if ($revision===false || $revision!==(int)$item['revision'] || !is_array($_POST['new_building']??null)) {http_response_code(409);exit('Ververs de deal.');}
        require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateService.php';
        $db->beginTransaction();
        try {
            $p=$db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
            $p->execute([$operator->operatorId]);
            if (!$p->fetchColumn()) throw new DomainException('Geen schrijfrecht.');
            try {
            $bid=(new \Brebo\Office\Buildings\OfficeBuildingCreateService($db))->create($_POST['new_building'],static fn():bool=>true);
            $grant=$db->prepare('INSERT INTO office_building_register_grants (building_id,operator_id) VALUES (?,?)');
            $grant->execute([$bid,$operator->operatorId]);
                    if (getenv('OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED')!=='enabled') throw new DomainException('building_audit_unavailable');
                    require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingAudit.php';
                    $snapshot=$db->prepare('SELECT building_name,street_address,postal_code,city FROM office_buildings WHERE id=?');
                    $snapshot->execute([$bid]);
                    $auditRow=$snapshot->fetch(PDO::FETCH_ASSOC);
                    if (!$auditRow) throw new DomainException('building_snapshot_unavailable');
                    (new \Brebo\Office\Buildings\OfficeBuildingAudit($db))->record((int)$bid,(int)$operator->operatorId,'created','register',null,null,$auditRow);
            } catch (DomainException $duplicate) {
                if ($duplicate->getMessage()!=='building_address_candidate_exists') throw $duplicate;
                $input=$_POST['new_building'];
                if (!empty($input['bag_id'])) {
                    require_once dirname(__DIR__).'/src/Buildings/OfficePdokAddressLookup.php';
                    $input=array_replace($input,(new \Brebo\Office\Buildings\OfficePdokAddressLookup())->verify($input['bag_id']));
                }
                $q=$db->prepare("SELECT b.id FROM office_buildings b WHERE UPPER(REPLACE(b.postal_code,' ',''))=? AND LOWER(TRIM(b.street_address))=LOWER(?) FOR UPDATE");
                $q->execute([strtoupper(str_replace(' ','',trim($input['postal_code']))),trim($input['street_address'])]);
                $matches=$q->fetchAll(PDO::FETCH_COLUMN);
                if (count($matches)!==1) throw new DomainException('building_address_ambiguous');
                $bid=(int)$matches[0];
                $q=$db->prepare("SELECT b.id FROM office_buildings b WHERE b.id=? AND b.active=1 AND (EXISTS (SELECT 1 FROM office_building_register_grants g WHERE g.building_id=b.id AND g.operator_id=?) OR EXISTS (SELECT 1 FROM office_project_buildings pb JOIN office_project_memberships m ON m.project_id=pb.project_id WHERE pb.building_id=b.id AND m.operator_id=? AND m.permission IN ('read','manage'))) FOR UPDATE");
                $q->execute([$bid,$operator->operatorId,$operator->operatorId]);
                if (!$q->fetchColumn()) throw new DomainException('building_address_access_required');
            }
            $linkService->replaceBuildings($id,array_merge($linked,[(int)$bid]),$revision,(int)$operator->operatorId);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            http_response_code(409);exit(match($e->getMessage()) {
                'building_address_ambiguous'=>'Adres niet uniek. Selecteer het juiste gebouw uit het register.',
                'building_address_access_required'=>'Adres kan niet worden gekoppeld met de huidige toegangsrechten.',
                default=>'Gebouwregistratie en koppeling niet opgeslagen. Controleer het adres en ververs de deal.'
            });
        }
        $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
        header('Location: /office-test/crm/verkoopkansen/fase?id='.$id.'&tab=gebouwen',true,303);exit;
    }
    if ($action==='replace_buildings') {
        if (!$buildingReady || $missing!==[]) {http_response_code(403);exit;}
        $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT);
        $raw=$_POST['building_ids']??[];
        if ($revision===false || $revision<0 || !is_array($raw) || count($raw)>200) {http_response_code(400);exit;}
        $allowedIds=array_map('intval',array_column($choices,'id'));$ids=[];
        foreach ($raw as $v) {
            $bid=is_scalar($v)?filter_var($v,FILTER_VALIDATE_INT):false;
            if (!$bid || !in_array($bid,$allowedIds,true)) {http_response_code(403);exit;}
            $ids[]=$bid;
        }
        try {
            $linkService->replaceBuildings($id,$ids,$revision,(int)$operator->operatorId);
            $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
            header('Location: /office-test/crm/verkoopkansen',true,303);exit;
        } catch (Throwable $e) {http_response_code(409);exit('Gebouwkoppelingen niet opgeslagen. Ververs de pagina.');}
    }
    if ($action==='create_direct_project') {
        if (!$directEnabled || !$operator->canEditCrm || $item['stage']!=='won' || !in_array($item['status'],['closed','won'],true)) {
            http_response_code(403); exit('Directe projectoverdracht niet beschikbaar.');
        }
        $documentInput=$_POST['evidence_document_id']??null;
        $priceInput=$_POST['contract_price']??null;
        $manual=($_POST['manual_acceptance']??null)==='1';
        $returnToDeal=static function(string $message) use ($id,$operator,$documentInput,$priceInput,$manual): never {
            $_SESSION['direct_project_notice']=[
                'deal_id'=>$id,'operator_id'=>(int)$operator->operatorId,'message'=>$message,
                'document'=>is_string($documentInput)?substr($documentInput,0,32):'',
                'price'=>is_string($priceInput)?substr($priceInput,0,32):'',
                'manual'=>$manual,
            ];
            header('Location: /office-test/crm/verkoopkansen/fase?id='.$id.'&tab=overzicht',true,303);
            exit;
        };
        try {
            require_once dirname(__DIR__).'/src/Crm/OfficeCrmDirectProjectAcceptance.php';
            $documentId=\Brebo\Office\Crm\OfficeCrmDirectProjectAcceptance::documentIdFromForm($documentInput);
            $price=\Brebo\Office\Crm\OfficeCrmDirectProjectAcceptance::priceFromForm($priceInput);
            if ($price===null) $returnToDeal('Vul de overeengekomen opdrachtwaarde exclusief btw in, bijvoorbeeld 125000 of 125000,00.');
            $upload=$_FILES['evidence_pdf']??null;
            $hasUpload=is_array($upload) && ($upload['error']??null)!==UPLOAD_ERR_NO_FILE;
            if ($hasUpload && $documentInput!==null && $documentInput!=='') {
                $returnToDeal('Kies één opdrachtbewijs: een PDF uploaden of een bestaand documentnummer invullen.');
            }
            if ($manual && ($hasUpload || ($documentInput!==null && $documentInput!==''))) {
                $returnToDeal('Kies handmatige bevestiging óf een opdrachtbewijs. Laat bij handmatige bevestiging het documentnummer leeg.');
            }
            if (!$manual && !$hasUpload && $documentId===null) {
                $returnToDeal('Bevestig de opdracht handmatig of voeg een geldig opdrachtbewijs toe.');
            }
            $acceptance=new \Brebo\Office\Crm\OfficeCrmDirectProjectAcceptance($db);
            $projectId=$hasUpload
                ? $acceptance->transferUploadedForOperator((int)$operator->operatorId,$id,$upload,$price)
                : ($manual
                    ? $acceptance->transferManuallyConfirmedForOperator((int)$operator->operatorId,$id,$price)
                    : $acceptance->transferForOperator((int)$operator->operatorId,$id,$documentId,$price));
            unset($_SESSION['direct_project_notice']);
            $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
            header('Location: '.\Brebo\Office\Intake\OfficeMount::route('projecten/detail',['id'=>$projectId]),true,303);
            exit;
        } catch (DomainException $e) {
            $returnToDeal(match($e->getMessage()) {
                'Geregistreerd opdrachtbewijs ontbreekt.'=>'Het opdrachtbewijs ontbreekt of is niet geldig voor deze relatie. Bevestig de opdracht handmatig of voeg een geldig PDF-opdrachtbewijs toe.',
                'Gebruik de overdracht van de geaccepteerde offerte.'=>'Gebruik de overdracht van de geaccepteerde offerte voor deze Deal.',
                'Ongeldige opdrachtbewijs-upload.','Upload een geldig PDF-opdrachtbewijs van maximaal 25 MB.'=>$e->getMessage(),
                default=>'Projectoverdracht geweigerd; controleer rechten en opdrachtstatus.',
            });
        } catch (Throwable $e) {
            $returnToDeal('Projectoverdracht nog niet beschikbaar; geen project bevestigd. Selecteer het opdrachtbewijs opnieuw bij een nieuwe poging.');
        }
    }
    if ($action!=='') { http_response_code(400); exit('Ongeldige opdracht.'); }
    if (!$operator->canEditCrm) { http_response_code(403); exit('Geen CRM-schrijfrecht.'); }
    if ($manualFlow && ($_POST['phase_revision']??null)!==(string)$item['revision']) { http_response_code(409); exit('Ververs de deal.'); }
    if (!$manualFlow && $item['status'] !== 'open') { http_response_code(409); exit('Afgesloten deal kan niet worden gewijzigd.'); }
    $to=is_string($_POST['stage']??null)?$_POST['stage']:'';
    if (!in_array($to,$next,true)) { http_response_code(400); exit('Ongeldige faseovergang.'); }
    try {
        $ok=(new \Brebo\Office\Crm\OfficeCrmOpportunityRepository($db))->transition($id,(string)($item['stored_stage']??$storedStage),$to,(int)$operator->operatorId,$to==='lost'?['primary'=>$_POST['loss_primary']??null,'reasons'=>array_merge(is_string($_POST['loss_primary']??null)?[$_POST['loss_primary']]:[],is_string($_POST['loss_secondary']??null)&&$_POST['loss_secondary']!==''?[$_POST['loss_secondary']]:[]),'explanation'=>$_POST['loss_explanation']??'']:null,(string)$item['stage'],$manualFlow?(int)$item['revision']:null);
        if (!$ok) { http_response_code(409); exit('De deal is intussen gewijzigd. Vernieuw de pagina.'); }
        $_SESSION['crm_opportunity_csrf']=bin2hex(random_bytes(32));
        header('Location: /office-test/crm/verkoopkansen?updated='.$id,true,303); exit;
    } catch (Throwable $e) { $error='Fasewijziging mislukt.'; }
}
}
header('Content-Type: text/html; charset=utf-8');
$tabs=['overzicht'=>'Overzicht','gebouwen'=>'Gebouwen','engineering'=>'Engineering','calculaties'=>'Calculaties','offertes'=>'Offertes','contract'=>'Contractgegevens','communicatie'=>'Communicatie','historie'=>'Historie'];
if (getenv('OFFICE_CRM_DEAL_FORMAL_REVISION_SCHEMA_VERIFIED')==='enabled') $tabs['wijzigingen']='Wijzigingsverzoeken';
$tab=is_string($_GET['tab']??null)&&isset($tabs[$_GET['tab']])?$_GET['tab']:'overzicht';
if ($method==='POST' && in_array($action??'', ['create_building','replace_buildings'],true)) $tab='gebouwen';
$dealUrl='/office-test/crm/verkoopkansen/fase?id='.$id;
$leadOriginHtml = '';
if (\Brebo\Office\Intake\OfficeMount::isTest() && getenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED') === 'enabled') {
    try {
        $originQuery = $db->prepare('SELECT l.id,l.title,l.campaign,l.received_at,s.code AS source_code FROM office_crm_leads l LEFT JOIN office_crm_lead_sources s ON s.id=l.source_id WHERE l.converted_opportunity_id=? LIMIT 1');
        $originQuery->execute([$id]);
        $leadOrigin = $originQuery->fetch(PDO::FETCH_ASSOC);
        if ($leadOrigin) {
            $leadOriginHtml = '<p>Afkomstig van <a href="/office-test/crm/aanvragen/detail?id='.(int)$leadOrigin['id'].'">lead #'.(int)$leadOrigin['id'].' · '.$h($leadOrigin['title']).'</a>';
            if (($leadOrigin['campaign'] ?? '') !== '') $leadOriginHtml .= ' · Campagne: '.$h($leadOrigin['campaign']);
            require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingAvailability.php';
            if (\Brebo\Office\Marketing\OfficeMarketingAvailability::enabled()) {
                $originFilters = ['bron'=>$leadOrigin['source_code']];
                if (($leadOrigin['campaign'] ?? '') !== '') $originFilters['campagne'] = $leadOrigin['campaign'];
                $originYear = substr((string)$leadOrigin['received_at'],0,4);
                if (ctype_digit($originYear) && (int)$originYear >= 1900 && (int)$originYear <= 9998) $originFilters['jaar'] = $originYear;
                $leadOriginHtml .= ' · <a href="'.$h('/office-test/marketing?'.http_build_query($originFilters,'','&',PHP_QUERY_RFC3986)).'">Marketingresultaten</a>';
            }
            $leadOriginHtml .= '</p>';
        }
    } catch (Throwable $e) {
        $leadOriginHtml = '<p>Leadherkomst tijdelijk niet beschikbaar.</p>';
    }
}
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Deal · BREBO Office</title><link rel="stylesheet" href="/office-test/assets/office-forms.css"></head><body class="office-deal-detail"><main><header class="deal-head"><a href="/office-test/crm/verkoopkansen">← Deals</a><h1>'.$h($item['title']).'</h1><p>Deal #'.$id.' · Revisie '.(int)$item['revision'].'</p>'.$leadOriginHtml;
require_once dirname(__DIR__).'/src/Intake/OfficePhaseChevronView.php';
$dealPhases=[];
foreach (['prospect','opportunity','proposal','negotiation','onhold','won','lost'] as $phase) $dealPhases[$phase]=\Brebo\Office\Crm\OfficeCrmFunnel::label($phase);
echo \Brebo\Office\Intake\OfficePhaseChevronView::render($dealPhases,(string)$item['stage'],'Dealfasen');

if (!empty($item['workflow_status'])) echo '<p class="crm-progress-status" role="status"><strong>Actuele voortgang:</strong> '.$h($item['workflow_status']).' <span>· Handmatig wijzigen via Overzicht.</span></p>';
echo '<div class="metrics"><div><small>Status</small><strong>'.$h(\Brebo\Office\Crm\OfficeCrmFunnel::label((string)$item['stage'])).'</strong></div><div><small>Dataversie</small><strong>'.(int)$item['revision'].'</strong></div></div><nav class="tabs" aria-label="Dealwerkruimte">';
foreach ($tabs as $key=>$label) echo '<a href="'.$h($dealUrl.'&tab='.$key).'"'.($tab===$key?' class="active" aria-current="page"':'').'>'.$h($label).'</a>';
echo '</nav></header><section class="workspace-body">';
if ($error!=='') echo '<p role="alert">'.$h($error).'</p>';
if ($tab==='contract'){
    echo '<article class="panel"><h2>Contractgegevens</h2>';
    if(!$manualFlow)echo '<p>Contractinvoer vereist CRM-schrijfrecht en actieve fase- en wijzigingshistorie.</p>';
    else try{
        $terms=$contracts->latest($id);
        if(isset($_SESSION['contract_notice'][$id])){
            echo '<p role="status">'.$h($_SESSION['contract_notice'][$id]).'</p>';unset($_SESSION['contract_notice'][$id]);
        }
        $fixed=!empty($terms['confirmed']);
        $fields=['reference'=>'Contractnummer','amount'=>'Aanneemsom excl. btw (EUR)','date'=>'Opdrachtdatum','start'=>'Start uitvoering','end'=>'Opleverdatum','terms'=>'Omvang, betalingstermijnen en overige afspraken'];
        echo '<p>Opdrachtgever · relatie #'.(int)$item['relation_id'].' · '.($fixed?'Bevestigd':'Concept').'</p>';
        if(!$fixed){
            try{$proposals=$contracts->suggestions($id,(int)$operator->operatorId);}catch(Throwable){$proposals=[];}
            foreach($proposals as $mid=>$suggestion){
                echo '<p>Voorstel uit gekoppelde zakelijke e-mail #'.(int)$mid.' · '.$h(implode(' · ',$suggestion)).' <a href="'.$h($dealUrl.'&tab=contract&proposal='.$mid).'">Bekijken in formulier</a></p>';
            }
            $selected=filter_var($_GET['proposal']??0,FILTER_VALIDATE_INT);
            if(isset($proposals[$selected])){
                $terms=array_replace($terms,$proposals[$selected]);
                echo '<p role="alert">Voorstel uit e-mail. Controleer het oorspronkelijke bericht, de opdrachtgever en het bedrag voor bevestiging.</p>';
            }
            echo '<form method="post" class="office-dossier-form" enctype="multipart/form-data" action="'.$h($dealUrl.'&tab=contract').'">'
                .'<input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="revision" value="'.(int)$item['revision'].'">';
        }
        foreach($fields as $key=>$label){
            $value=$h((string)($terms[$key]??''));
            if($fixed){echo '<p><strong>'.$h($label).'</strong> '.($value===''?'—':$value).'</p>';continue;}
            echo '<label>'.$h($label).($key==='terms'?'<textarea name="terms" maxlength="2000">'.$value.'</textarea>':
                '<input type="'.(in_array($key,['date','start','end'],true)?'date':'text').'" name="'.$key.'" value="'.$value.'">').'</label>';
        }
        if(!empty($terms['document']))echo '<p>Opdrachtbewijs in relatiedossier #'.(int)$terms['document'].'</p>';
        if(!$fixed){
            if($directEnabled)echo '<label>Contract uploaden (PDF, max. 25 MB, optioneel)<input type="file" name="contract_pdf" accept=".pdf,application/pdf"></label>';
            echo '<button name="action" value="contract_draft">Concept opslaan</button>'
                .'<p>Vul voor gunning minimaal de opdrachtdatum en de aanneemsom in. Bij directe opdrachten start ook de projectoverdracht. Een offerteacceptatie blijft afzonderlijk vereist voor de offerteoverdracht.</p>'
                .'<label><input type="checkbox" name="confirmed" value="1"> Ik bevestig deze opdracht en de overeengekomen waarde.</label>'
                .'<button type="submit" name="action" value="contract_confirm">Contract bevestigen en gunnen</button></form>';
        }
        echo '<a href="'.$h($dealUrl.'&tab=overzicht').'">Fase en projectoverdracht bekijken</a>';
    }catch(Throwable $e){echo '<p>Contractgegevens tijdelijk niet beschikbaar.</p>';}
    echo '</article>';
}
if ($tab==='wijzigingen') {
    echo '<h2>Externe wijzigingsverzoeken</h2>';
    if (isset($_SESSION['external_change_notice'])) {echo '<p role="status">'.$h($_SESSION['external_change_notice']).'</p>';unset($_SESSION['external_change_notice']);}
    if ($operator->canEditCrm) {
        echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><label>Externe aanvrager<input name="requester" required maxlength="255"></label><label>Ontvangen op<input type="datetime-local" name="received_at" required></label><label>Aanleiding<textarea name="reason" required maxlength="15000"></textarea></label><label>Bewijsreferentie<input name="evidence" required maxlength="512"></label>';
        foreach (['scope'=>'Scope','cost'=>'Kosten','planning'=>'Planning'] as $key=>$label) echo '<label>Gevolgen voor '.$h($label).'<textarea name="impact_'.$key.'" required maxlength="4000"></textarea></label>';
        echo '<button name="action" value="register_external_change">Wijzigingsverzoek registreren</button></form>';
    }
    $q=$db->prepare('SELECT id,external_requester,received_at,reason,status FROM office_crm_deal_change_requests WHERE opportunity_id=? ORDER BY id DESC LIMIT 100');
    $q->execute([$id]);
    foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $request) echo '<article class="panel"><h3>Verzoek #'.(int)$request['id'].'</h3><p>'.$h($request['external_requester']).' · '.$h($request['received_at']).' · '.$h($request['status']).'</p><p>'.$h($request['reason']).'</p></article>';
}
if ($tab==='historie') {
    if (getenv('OFFICE_CRM_DEAL_EVALUATION_SCHEMA_VERIFIED')==='enabled') {
        echo '<div class="panel"><h2>Dealevaluatie</h2>';
        try {
            $evaluationQuery=$db->prepare('SELECT outcome,primary_reason,reasons_json,explanation,recorded_by,recorded_at FROM office_crm_deal_evaluations WHERE opportunity_id=? ORDER BY id DESC LIMIT 100');
            $evaluationQuery->execute([$id]);
            $evaluationRows=$evaluationQuery->fetchAll(PDO::FETCH_ASSOC);
            $evaluationLabels=['price'=>'Prijs','technical'=>'Technisch','internal'=>'Interne fout','planning'=>'Planning of capaciteit','commercial'=>'Commercieel','competition'=>'Concurrentie','contract'=>'Contractvoorwaarden','customer_cancelled'=>'Project geannuleerd','own_decision'=>'Eigen beslissing','unknown'=>'Onbekend','direct_award'=>'Direct gegund','internal_error'=>'Interne fout','scope'=>'Scopewijziging','other_conditions'=>'Overige voorwaarden'];
            if (!$evaluationRows) echo '<p>Nog geen evaluatie geregistreerd.</p>';
            foreach ($evaluationRows as $evaluationRow) {
                $reasonCodes=json_decode($evaluationRow['reasons_json'],true,512,JSON_THROW_ON_ERROR);
                echo '<div class="contact-row"><strong>'.$h($evaluationRow['outcome']==='lost'?'Verloren':'Gegund').'</strong><p>Hoofdreden: '.$h($evaluationLabels[$evaluationRow['primary_reason']]??$evaluationRow['primary_reason']).'</p>';
                foreach ($reasonCodes as $reasonCode) if ($reasonCode!==$evaluationRow['primary_reason']) echo '<p>Aanvullende reden: '.$h($evaluationLabels[$reasonCode]??$reasonCode).'</p>';
                if ($evaluationRow['explanation']!=='') echo '<p>'.$h($evaluationRow['explanation']).'</p>';
                echo '<p>'.$h($evaluationRow['recorded_at']).' · Account #'.(int)$evaluationRow['recorded_by'].'</p></div>';
            }
        } catch (Throwable $e) { echo '<p role="alert">Evaluatiegegevens niet beschikbaar.</p>'; }
        echo '</div>';
    }

    echo '<div class="panel"><h2>Wijzigingshistorie</h2>';
    if (getenv('OFFICE_CRM_DEAL_MUTATION_HISTORY_SCHEMA_VERIFIED')==='enabled') {
        try {
            $q=$db->prepare('SELECT actor_id,data_version,field_code,old_value,new_value,source,changed_at FROM office_crm_deal_mutation_history WHERE opportunity_id=? ORDER BY id DESC LIMIT 100');
            $q->execute([$id]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            $labels=['title'=>'Dealnaam','description'=>'Omschrijving','expected_value'=>'Verwachte verkoopwaarde','expected_close_date'=>'Verwachte opdrachtdatum','next_action'=>'Volgende actie','next_action_at'=>'Actiedatum','contract_basis'=>'Soort Deal','regie_ceiling'=>'Regieplafond','categories'=>'Categorieën','team'=>'Dealorganisatie'];
            $format=static function(string $json):string {
                $value=json_decode($json,true,512,JSON_THROW_ON_ERROR);
                if ($value===null || $value==='') return '—';
                return is_array($value)?json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR):(string)$value;
            };
            if (!$rows) echo '<p>Nog geen geregistreerde mutaties.</p>';
            foreach ($rows as $row) {
                if($row['field_code']==='deal_contract'){echo '<p>Contractgegevens bijgewerkt · '.$h($row['changed_at']).' · Account #'.(int)$row['actor_id'].'</p>';continue;}
                echo '<div class="office-dossier-history-row"><strong>'.$h($labels[$row['field_code']]??$row['field_code']).'</strong><p><del>'.$h($format($row['old_value'])).'</del> → '.$h($format($row['new_value'])).'</p><small>'.$h($row['changed_at']).' · Account #'.(int)$row['actor_id'].' · Dataversie '.(int)$row['data_version'].' · '.$h($row['source']).'</small></div>';
            }
            if (count($rows)===100) echo '<p>Laatste 100 mutaties weergegeven.</p>';
        } catch (Throwable $e) {echo '<p>Wijzigingshistorie tijdelijk niet beschikbaar.</p>';}
    } else echo '<p>Wijzigingshistorie nog niet geactiveerd.</p>';
    echo '</div>';

    if (getenv('OFFICE_CRM_DEAL_STAGE_HISTORY_SCHEMA_VERIFIED')==='enabled') {
        require_once dirname(__DIR__).'/src/Crm/OfficeCrmStageHistoryView.php';
        require_once dirname(__DIR__).'/src/Crm/OfficeCrmFunnel.php';
        try { echo \Brebo\Office\Crm\OfficeCrmStageHistoryView::render($db,(int)$item['id'],false); }
        catch (Throwable $e) { echo '<p>Fasehistorie tijdelijk niet beschikbaar.</p>'; }
    }
}
if ($tab==='overzicht') {
echo '<div class="workspace-grid"><div class="panel"><h2>Dealgegevens</h2><p>Technische dataversie: '.(int)$item['revision'].'</p>';
if ($operator->canEditCrm && $item['status']==='open' && !in_array($item['stage'],['won','lost'],true)) {
    echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="revision" value="'.(int)$item['revision'].'"><label>Dealnaam<input name="title" required maxlength="255" value="'.$h($item['title']).'"></label><label>Omschrijving en scope<textarea name="description" rows="6">'.$h($item['description']??'').'</textarea></label><button name="action" value="save_deal_details">Dealgegevens opslaan</button></form>';
} else {
    echo '<p>'.$h($item['description']??'').'</p>';
}
echo '</div><div class="panel"><h2>Opdrachtgever en contactpersonen</h2>';
try {
    $q=$db->prepare('SELECT display_name,email,phone,street,postal_code,city FROM office_crm_relations WHERE id=?');
    $q->execute([$item['relation_id']]);$relation=$q->fetch(PDO::FETCH_ASSOC);
    if (!$relation) { echo '<p>Geen relatie beschikbaar.</p>'; }
    else {
        echo '<h3>'.$h($relation['display_name']).'</h3><p>'.$h(trim(($relation['street']??'').' '.($relation['postal_code']??'').' '.($relation['city']??''))).'</p><p>'.$h(implode(' · ',array_filter([$relation['email']??'', $relation['phone']??''],static fn($v)=>trim((string)$v)!==''))).'</p>';
        $q=$db->prepare("SELECT c.id,c.given_name,c.family_name,c.email,c.phone,rc.job_title FROM office_crm_relation_contacts rc JOIN office_crm_contact_people c ON c.id=rc.contact_id WHERE rc.relation_id=? AND c.status='active' ORDER BY rc.is_primary DESC,c.family_name,c.id");
        $q->execute([$item['relation_id']]);$contacts=$q->fetchAll(PDO::FETCH_ASSOC);
        if (!$contacts) echo '<p>Geen actieve contactpersonen gekoppeld.</p>';
        foreach ($contacts as $c) {
            echo '<div class="contact-row"><strong>'.$h(trim($c['given_name'].' '.$c['family_name'])).'</strong>'.((int)$c['id']===(int)$item['contact_id']?' · Dealcontact':'').'<p>'.$h($c['job_title']??'').'</p><p>'.$h(implode(' · ',array_filter([$c['email']??'', $c['phone']??''],static fn($v)=>trim((string)$v)!==''))).'</p></div>';
        }
        echo '<p><a href="/office-test/crm/relaties">Naar relatiebeheer</a></p>';
    }
} catch (Throwable $e) { echo '<p>Relatiegegevens tijdelijk niet beschikbaar.</p>'; }
echo '</div><div class="panel"><h2>Commercieel</h2>';
if (getenv('OFFICE_CRM_DEAL_CONTRACT_BASIS_SCHEMA_VERIFIED')==='enabled') {
    $q=$db->prepare('SELECT contract_basis FROM office_crm_opportunities WHERE id=?');
    $q->execute([$id]);$basis=$q->fetchColumn();
    $labels=['fixed'=>'Aangenomen werk','time_materials'=>'Regiewerk','mixed'=>'Gemengd'];
    if ($operator->canEditCrm && $item['status']==='open' && !in_array($item['stage'],['won','lost'],true)) {
        echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="revision" value="'.(int)$item['revision'].'"><label>Soort Deal<select name="contract_basis" required><option value="">Selecteer soort Deal</option>';
        foreach ($labels as $key=>$label) echo '<option value="'.$h($key).'"'.($basis===$key?' selected':'').'>'.$h($label).'</option>';
        echo '</select></label><button name="action" value="save_contract_basis">Soort Deal opslaan</button></form>';
    } else echo '<p>Soort Deal: '.$h($labels[$basis]??'Niet vastgesteld').'</p>';
    if (getenv('OFFICE_CRM_DEAL_REGIE_CEILING_SCHEMA_VERIFIED')==='enabled' && in_array($basis,['time_materials','mixed'],true)) {
        $q=$db->prepare('SELECT regie_ceiling FROM office_crm_opportunities WHERE id=?');$q->execute([$id]);$ceiling=$q->fetchColumn();
        if (($_SESSION['deal_ceiling_error']??null)===$id) {unset($_SESSION['deal_ceiling_error']);echo '<p role="alert">Plafond niet opgeslagen. Controleer bedrag en revisie.</p>';}
        if ($operator->canEditCrm && $item['status']==='open' && !in_array($item['stage'],['won','lost'],true)) {
            echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="revision" value="'.(int)$item['revision'].'"><label>Regieplafond<select name="ceiling_enabled"><option value="0"'.($ceiling===null?' selected':'').'>Geen plafond</option><option value="1"'.($ceiling!==null?' selected':'').'>Plafond toepassen</option></select></label><label>Plafondbedrag excl. btw ('.$h($item['currency']).')<input name="regie_ceiling" inputmode="decimal" maxlength="15" value="'.$h((string)$ceiling).'"></label><p>Uitsluitend regiegedeelte. Conceptafspraak, geen klantakkoord.</p><button name="action" value="save_regie_ceiling">Regieplafond opslaan</button></form>';
        } else echo '<p>Regieplafond: '.$h($ceiling===null?'Geen plafond':$item['currency'].' '.$ceiling).'</p>';
    }
} else echo '<p>Soort Deal: nog niet geactiveerd.</p>';
if ($operator->canEditCrm && $item['status']==='open' && !in_array($item['stage'],['won','lost'],true)) {
    $values=$item;
    $values['next_action_at']=str_replace(' ','T',substr((string)$item['next_action_at'],0,16));
    $error=$_SESSION['deal_commercial_error']??null;
    if (is_array($error) && $error['id']===$id) {
        unset($_SESSION['deal_commercial_error']);
        echo '<p role="alert" class="office-dossier-error">Commerciële gegevens niet opgeslagen. Controleer de invoer en actuele revisie.</p>';
        if ((int)$error['revision']===(int)$item['revision']) $values=array_replace($values,$error['fields']);
    }
    echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="revision" value="'.(int)$item['revision'].'">';
    foreach (['expected_value'=>['Verwachte opdrachtwaarde ('.$item['currency'].')','text',' inputmode="decimal" maxlength="15"'],'expected_close_date'=>['Verwachte opdrachtdatum','date',''],'next_action'=>['Volgende actie','text',' maxlength="255"'],'next_action_at'=>['Actiedatum en tijd','datetime-local','']] as $key=>$field) {
        echo '<label>'.$h($field[0]).'<input name="'.$h($key).'" type="'.$field[1].'"'.$field[2].' value="'.$h((string)($values[$key]??'')).'"></label>';
    }
    echo '<button name="action" value="save_commercial">Commerciële gegevens opslaan</button></form></div>';
} else {
    echo '<dl class="commercial-fields"><dt>Verwachte opdrachtwaarde</dt><dd>'.($item['expected_value']===null?'Niet ingevuld':$h($item['currency']).' '.number_format((float)$item['expected_value'],2,',','.')).'</dd><dt>Verwachte opdrachtdatum</dt><dd>'.$h($item['expected_close_date']?:'Niet ingevuld').'</dd><dt>Volgende actie</dt><dd>'.$h($item['next_action']?:'Niet ingevuld').'</dd><dt>Actiedatum</dt><dd>'.$h($item['next_action_at']?:'Niet ingevuld').'</dd></dl></div>';
}
echo '<div class="panel"><h2>Categorieën en instrumenten</h2>';
if (getenv('OFFICE_CRM_DEAL_CATEGORIES_SCHEMA_VERIFIED')==='enabled') {
    try {
        $catalog=['montage'=>'Montage','kozijnen'=>'Kozijnen','glas'=>'Glas','inspectie'=>'Inspectie','advies'=>'Advies','onderhoud'=>'Onderhoud','mjop'=>'MJOP','projectmanagement'=>'Projectmanagement'];
        $q=$db->prepare('SELECT category_code FROM office_crm_deal_categories WHERE opportunity_id=?');$q->execute([$id]);$categories=$q->fetchAll(PDO::FETCH_COLUMN);
        $editable=$operator->canEditCrm && $item['status']==='open' && !in_array($item['stage'],['won','lost'],true);
        if (($_SESSION['deal_category_error']??null)===$id) {unset($_SESSION['deal_category_error']);echo '<p role="alert">Categorieën niet opgeslagen. Controleer de actuele Deal en probeer opnieuw.</p>';}
        if ($editable) echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="revision" value="'.(int)$item['revision'].'">';
        foreach ($catalog as $code=>$label) {
            if ($editable) echo '<label class="office-dossier-choice"><input type="checkbox" name="categories[]" value="'.$h($code).'"'.(in_array($code,$categories,true)?' checked':'').'>'.$h($label).'</label>';
            elseif (in_array($code,$categories,true)) echo '<p>'.$h($label).'</p>';
        }
        if ($editable) echo '<button name="action" value="save_deal_categories">Categorieën opslaan</button></form>';
        $instruments=[];
        $mapping=['montage'=>['Calculatie','Opname','Measure'],'kozijnen'=>['Calculatie','Opname','Measure'],'glas'=>['Calculatie','Opname','Measure'],'onderhoud'=>['Calculatie','Opname'],'inspectie'=>['Opname','Inspectieformulier'],'advies'=>['Opname'],'mjop'=>['Opname','Inspectieformulier','MJOP-werkbank'],'projectmanagement'=>['Dienstbegroting']];
        foreach ($categories as $code) $instruments=array_merge($instruments,$mapping[$code]??[]);
        if ($categories) $instruments[]='Offertestudio';
        echo '<h3>Voorgestelde instrumenten</h3><p>'.$h($instruments?implode(' · ',array_unique($instruments)):'Selecteer eerst categorieën.').'</p>';
    } catch (Throwable $e) {echo '<p>Categorieën tijdelijk niet beschikbaar.</p>';}
} else echo '<p>Categorieën nog niet geactiveerd.</p>';
echo '</div>';
echo '<div class="panel"><h2>Dealorganisatie</h2>';
if (getenv('OFFICE_CRM_DEAL_TEAM_SCHEMA_VERIFIED')==='enabled') {
    try {
        $q=$db->prepare('SELECT t.role_code,t.person_id,p.display_name,p.active FROM office_crm_deal_team t JOIN office_inzet_people p ON p.id=t.person_id WHERE t.opportunity_id=?');
        $q->execute([$id]);$team=array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'role_code');
        $people=$db->query('SELECT id,display_name FROM office_inzet_people WHERE active=1 ORDER BY display_name,id')->fetchAll(PDO::FETCH_ASSOC);
        $editable=$operator->canEditCrm && $item['status']==='open' && !in_array($item['stage'],['won','lost'],true);
        $validation=$_SESSION['deal_team_validation']??null;
        if (is_array($validation) && (int)$validation['id']===$id) {
            unset($_SESSION['deal_team_validation']);
            if ($editable && (int)$validation['revision']===(int)$item['revision']) {
                echo '<p role="alert" class="office-dossier-error office-dossier-error-box">Vervanger moet een andere medewerker zijn. Kies een andere medewerker of laat Vervanger voorlopig leeg.</p>';
                $available=array_column($people,null,'id');
                foreach ($validation['team'] as $role=>$person) {
                    if ($person===null) unset($team[$role]);
                    elseif (isset($available[$person])) $team[$role]=['person_id'=>$person,'display_name'=>$available[$person]['display_name'],'active'=>1];
                }
            }
        }
        if ($editable) echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="revision" value="'.(int)$item['revision'].'">';
        foreach (['responsible'=>'Dealverantwoordelijke','backup'=>'Vervanger','calculator'=>'Calculator','reviewer'=>'Controleur'] as $role=>$label) {
            $current=$team[$role]??null;
            if (!$editable) {echo '<p>'.$h($label).': '.$h($current['display_name']??'Niet toegewezen').'</p>';continue;}
            echo '<label>'.$h($label).'<select name="'.$h($role).'"><option value="">Niet toegewezen</option>';
            if ($current && !(int)$current['active']) echo '<option value="'.(int)$current['person_id'].'" selected>'.$h($current['display_name']).' (inactief; opnieuw toewijzen)</option>';
            foreach ($people as $person) echo '<option value="'.(int)$person['id'].'"'.((int)$person['id']===(int)($current['person_id']??0)?' selected':'').'>'.$h($person['display_name']).'</option>';
            echo '</select></label>';
        }
        if ($editable) echo '<button name="action" value="save_deal_team">Dealorganisatie opslaan</button></form>';
    } catch (Throwable $e) {echo '<p>Dealorganisatie tijdelijk niet beschikbaar.</p>';}
} else echo '<p>Dealorganisatie nog niet geactiveerd.</p>';
echo '</div><aside class="panel"><h2>Werkstroom</h2><p>Huidige fase: '.$h(\Brebo\Office\Crm\OfficeCrmFunnel::label((string)$item['stage'])).'</p><p><a href="'.$h($dealUrl.'&tab=gebouwen').'">Gebouwen beheren</a></p>';
foreach (array_unique($instruments??[]) as $instrument) {
    echo '<div class="contact-row"><strong>'.$h($instrument).'</strong>';
    if ($instrument==='Calculatie') echo '<p><a href="'.$h($dealUrl.'&tab=calculaties').'">Naar calculaties</a></p>';
    elseif ($instrument==='Offertestudio') echo '<p><a href="'.$h($dealUrl.'&tab=offertes').'">Offerte maken en bewerken</a></p><p>De offerte wordt vanuit deze Deal opgebouwd met de geselecteerde calculatierevisie. Concept, tekst, prijs en uitgifte staan bij elkaar in het tabblad Offertes.</p>';
    else echo '<p>Werkbankkoppeling nog niet beschikbaar</p>';
    echo '</div>';
}
echo '</aside></div>';
}
if ($tab==='gebouwen' && $buildingReady) {
    echo '<h2>Gekoppelde gebouwen</h2>';
    if ($missing!==[]) echo '<p>Niet alle gekoppelde gebouwen zijn toegankelijk. Wijzigen is geblokkeerd.</p>';
    else {
        echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="revision" value="'.(int)$item['revision'].'"><label>Gebouwen<select name="building_ids[]" multiple size="6">';
        foreach ($choices as $b) echo '<option value="'.(int)$b['id'].'"'.(in_array((int)$b['id'],$linked,true)?' selected':'').'>'.$h($b['building_name']).'</option>';
        echo '</select></label><button name="action" value="replace_buildings">Gebouwkoppelingen opslaan</button></form>';
        if (getenv('OFFICE_BUILDING_CREATE_ENABLED')==='enabled') {
            require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateForm.php';
            echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="revision" value="'.(int)$item['revision'].'"><input type="hidden" name="action" value="create_building">'.\Brebo\Office\Buildings\OfficeBuildingCreateForm::render($pdokForm??[]).'</form>';
        }
    }
}
// Read-only engineering history is scoped to buildings linked to this Deal
// AND explicitly granted to the signed-in operator. No implicit grant.
if ($tab==='engineering') {
    echo '<h2>Engineeringcontrole per gebouw</h2>';
    if (!\Brebo\Office\Intake\OfficeMount::isTest()
        || getenv('OFFICE_TEST_ENGINEERING_ENABLED')!=='enabled'
        || getenv('OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED')!=='enabled'
        || getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED')!=='enabled') {
        echo '<p>Engineeringcontrole is nog niet geactiveerd.</p>';
    } else {
        try {
            require_once dirname(__DIR__).'/src/Engineering/OfficeEngineeringDealPanel.php';
            $engineeringBuildings=$db->prepare(
                "SELECT DISTINCT b.id,b.building_name FROM office_crm_deal_buildings d
                 INNER JOIN office_buildings b ON b.id=d.building_id
                 WHERE d.opportunity_id=:deal_id AND
                   (EXISTS (SELECT 1 FROM office_building_register_grants g
                            WHERE g.building_id=b.id AND g.operator_id=:operator_id)
                    OR EXISTS (SELECT 1 FROM office_project_buildings pb
                               INNER JOIN office_project_memberships m ON m.project_id=pb.project_id
                               WHERE pb.building_id=b.id AND m.operator_id=:member_id
                                 AND m.permission IN ('read','manage')))
                 ORDER BY b.building_name,b.id"
            );
            $engineeringBuildings->execute([':deal_id'=>$id,':operator_id'=>$operator->operatorId,':member_id'=>$operator->operatorId]);
            $allowedBuildings=$engineeringBuildings->fetchAll(PDO::FETCH_ASSOC);
            if ($allowedBuildings===[]) echo '<p>Geen toegankelijke gekoppelde gebouwen.</p>';
            foreach ($allowedBuildings as $building) {
                echo '<h3>'.$h($building['building_name']).'</h3>';
                echo \Brebo\Office\Engineering\OfficeEngineeringDealPanel::forAuthorizedDealBuilding(
                    $db,$id,(int)$building['id'],true,true
                );
            }
        } catch (Throwable $engineeringError) {
            error_log('office_deal_engineering_unavailable: '.$engineeringError::class);
            echo '<p>Engineeringhistorie tijdelijk niet beschikbaar.</p>';
        }
    }
}
// Projectless Deal -> Calc link. The launch endpoint rechecks session, authorization,
// CSRF, revision and the verified test database before any draft is created.
if ($tab==='calculaties' && $item['status']==='open'
    && in_array($item['stage'],['prospect','opportunity','proposal','negotiation'],true)
    && getenv('OFFICE_CALC_CRM_DRAFT_LAUNCH_ENABLED')==='enabled'
    && getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')==='enabled') {
    echo '<p><a href="/office-test/calculatie/start?opportunity_id='.$id.'">Calculatie starten of openen</a> · zonder projectaanmaak</p>';
}


if ($tab==='calculaties' && $calcPreviewAccess) {
    $actor=(string)$operator->operatorId;
    echo '<section><h2>Bestaande .calc controleren</h2><p>Office-test · leesproef van het originele bestand, zonder actieve calculatie of projectaanmaak.</p>';
    $notice=$_SESSION['external_calc_preview_notice']??null;
    if (is_array($notice) && ($notice['actor']??null)===$actor && ($notice['deal']??null)===$id) {
        echo '<p role="status">'.$h($notice['message']).'</p>';
        unset($_SESSION['external_calc_preview_notice']);
    }
    try {
        $store=new \Brebo\Office\Documents\OfficeArchiveUpload(getenv('OFFICE_CALC_PREVIEW_UPLOAD_ROOT')?:'');
        $jobs=$store->listCalcPreviews($actor,$id);
        echo '<form method="post" enctype="multipart/form-data" action="'.$h('/office-test/crm/verkoopkansen/fase?id='.$id.'&tab=calculaties').'">';
        echo '<input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="action" value="preview_external_calc"><input type="hidden" name="deal_revision" value="'.$h($item['revision']).'">';
        echo '<label>Origineel .calc-bestand (max. 8 MiB) <input type="file" name="external_calc" accept=".calc" required></label> <button type="submit">Bestand controleren</button></form>';
        if ($jobs) echo '<p><a href="'.$h('/office-test/crm/verkoopkansen/fase?id='.$id.'&tab=calculaties').'">Status vernieuwen</a></p><ul>';
        foreach ($jobs as $job) {
            $r=$job['inventory'];$state=$r['state'];
            $label=match($state) {
                'awaiting_inventory'=>'Wacht op de importworker',
                'processing'=>'Wordt gecontroleerd',
                'calc_preview_ready'=>'Leesproef geslaagd · '.$r['record_count'].' bronrecords · '.$r['line_count'].' exact gecontroleerde prijsregels',
                'blocked'=>'Geblokkeerd · aanvullende controle nodig ('.($r['reason']??'inventory_blocked').')',
                'not_received'=>'Ontvangst onvolledig',
                default=>'Status tijdelijk niet beschikbaar',
            };
            if ($state==='calc_preview_ready') {
                $label.=' · '.$r['work_budget_line_count'].' financiële begrotingsregels gecontroleerd (niet vastgelegd) · directe kosten € '.$r['direct_total'].' · arbeidsuren '.$r['labor_hours']
                    .' · verkoopwaarde bron excl. btw € '.$r['sale_ex_vat'].' · btw € '.$r['vat_amount']
                    .' · incl. btw € '.$r['sale_incl_vat'].' · privé bronbewijs bewaard; nog niet vrijgegeven';
            }
            $confirmedDraft=null;
            if($calcConfirmAccess&&$state==='calc_preview_ready'){
                $q=$db->prepare("SELECT d.id FROM office_calc_crm_drafts d JOIN calculations c ON c.office_calculation_id=d.calculation_id JOIN calculation_versions v ON v.calculation_id=c.id AND v.status='external_confirmed' JOIN office_calc_external_version_sources s ON s.version_id=v.id AND s.calculation_id=c.id WHERE d.opportunity_id=? AND d.project_id IS NULL AND s.source_sha256=? AND s.confirmed_by=?");
                $q->execute([$id,$r['source_sha256'],(int)$actor]);$confirmedDraft=$q->fetchColumn();
                if($confirmedDraft!==false){$label=str_replace('privé bronbewijs bewaard; nog niet vrijgegeven','financiële bron vastgelegd (alleen lezen)',$label);}
            }
            if ($job['deal_revision']!==(int)$item['revision']) $label.=' · eerdere Deal-revisie';
            echo '<li>'.$h($job['name']).' — '.$h($label);
            if($confirmedDraft)echo ' · <a href="/office-test/calculatie/samenwerken?draft_id='.(int)$confirmedDraft.'">Open calculatiewerkbank</a>';
            if (!$confirmedDraft && $calcConfirmAccess && $state==='calc_preview_ready' && $job['deal_revision']===(int)$item['revision']) {
                echo '<form method="post" class="office-dossier-form"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="action" value="confirm_external_calc"><input type="hidden" name="deal_revision" value="'.$h($item['revision']).'"><input type="hidden" name="job_id" value="'.$h($job['id']).'"><input type="hidden" name="review_sha256" value="'.$h($r['review_sha256']).'">';
                echo '<label>Originele bestandswijzigingsdatum in UTC (alleen als WpCalc geen datum bevat) <input name="source_modified_utc" placeholder="Automatisch uit WpCalc" maxlength="27"></label><label>Bevestig verkoopwaarde excl. btw (€) <input name="source_sale_ex_vat" inputmode="decimal" maxlength="14" required></label>';
                echo '<label><input type="checkbox" name="confirm_source" value="yes" required> Dit originele bestand hoort bij deze Deal; de brongegevens, prijs, datum en privé bewaarde tekst/hiërarchie zijn gecontroleerd. Bevestig alleen de financiële revisie, geen klantakkoord.</label><button type="submit">Financiële bron vastleggen</button></form>';
            }
            echo '</li>';
        }
        if ($jobs) echo '</ul>';
    } catch (Throwable $e) { echo '<p role="status">Private importopslag niet beschikbaar.</p>'; }
    echo '</section>';
}

// A won CRM stage alone is not proof of a created Office project.
// Show only a persisted transfer; never invent a project link.
if ($tab==='overzicht' && $item['stage']==='won') {
    $directNotice=$_SESSION['direct_project_notice']??null;
    $directDocument=''; $directPrice=''; $directManual=false;
    if (is_array($directNotice) && ($directNotice['deal_id']??null)===$id
        && ($directNotice['operator_id']??null)===(int)$operator->operatorId) {
        echo '<p role="alert">'.$h($directNotice['message']).'</p>';
        $directDocument=$directNotice['document']; $directPrice=$directNotice['price']; $directManual=($directNotice['manual']??false)===true;
        unset($_SESSION['direct_project_notice']);
    }
    try {
        require_once dirname(__DIR__).'/src/Crm/OfficeCrmProjectHandoff.php';
        require_once dirname(__DIR__).'/src/Crm/OfficeCrmDirectProjectTransfer.php';
        $linkedProject=(new \Brebo\Office\Crm\OfficeCrmProjectHandoff($db))->projectId($id);
        if ($linkedProject !== null) {
            echo '<p>Office-project gekoppeld: <a href="/office-test/projecten/detail?id='.$linkedProject.'">Open project #'.$linkedProject.'</a></p>';
            $manualRecord=$db->prepare("SELECT accepted_at,accepted_by_operator_id FROM office_commercial_acceptances WHERE opportunity_id=? AND acceptance_kind='direct_order' AND evidence_document_id IS NULL AND evidence_reference=?");
            $manualRecord->execute([$id,\Brebo\Office\Crm\OfficeCrmDirectProjectTransfer::MANUAL_CONFIRMATION]);
            if ($manualProof=$manualRecord->fetch(PDO::FETCH_ASSOC)) {
                echo '<p>Opdracht handmatig bevestigd op '.$h($manualProof['accepted_at']).' door Office-gebruiker #'.$h((string)$manualProof['accepted_by_operator_id']).'. Opdrachtbewijs kan worden toegevoegd aan het projectdossier.</p>';
            }
        } else {
            echo '<p>Deze deal is gegund, maar er is nog geen bevestigde projectoverdracht. Projectaanmaak moet afzonderlijk worden afgerond.</p>';
            if (!$directEnabled) {
                echo '<p role="status">Projectaanmaak is voor deze testomgeving nog niet geactiveerd. Laat de Office-test release- en featureflags controleren.</p>';
            } elseif (!in_array($item['status'], ['won','closed'], true)) {
                echo '<p role="status">Deze Deal heeft nog geen bevestigde akkoordstatus. Controleer de Dealstatus.</p>';
            } else {
                // No silent permission failure: the actor must explicitly have
                // native projects/create, even when the VPS schema preflight passes.
                // Never create a project on GET or grant permissions automatically.
                $check=$db->prepare(
                    'SELECT (SELECT COUNT(*) FROM office_calc_crm_acceptance_transfers WHERE crm_opportunity_id=?) AS calc_count,
                            (SELECT COUNT(*) FROM office_crm_direct_project_transfers WHERE opportunity_id=?) AS direct_count'
                );
                $check->execute([$id,$id]);
                $counts=$check->fetch(PDO::FETCH_ASSOC);
                $permission=$db->prepare(
                    "SELECT 1 FROM office_operator_accounts a
                     JOIN office_module_permissions g ON g.operator_id=a.id
                     WHERE a.id=? AND a.active=1 AND g.module='projects'
                       AND g.permission='create' LIMIT 1"
                );
                $permission->execute([$operator->operatorId]);
                if ((int)($counts['calc_count']??-1)>0 || (int)($counts['direct_count']??-1)>0) {
                    echo '<p role="status">Er bestaat een overdrachtsregistratie die niet als geldig project kan worden geopend. Laat deze eerst controleren; er wordt geen tweede project aangemaakt.</p>';
                } elseif (!$operator->canEditCrm || $permission->fetchColumn()===false) {
                    echo '<p role="status">Projectaanmaak niet toegestaan voor het huidige Office-account. De beheerder moet de bevoegdheid Projecten: aanmaken controleren.</p>';
                } else {
                    echo '<form id="direct-project-form" class="office-dossier-form" method="post" enctype="multipart/form-data" action="'.$h($dealUrl.'&tab=overzicht').'">'
                        .'<input form="direct-project-form" type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input form="direct-project-form" type="hidden" name="action" value="create_direct_project">'
                        .'<label>Overeengekomen opdrachtwaarde in euro exclusief btw<input form="direct-project-form" required inputmode="decimal" name="contract_price" value="'.$h($directPrice).'"></label>'
                        .'<label><input form="direct-project-form" type="checkbox" name="manual_acceptance" value="1"'.($directManual?' checked':'').'> Ik bevestig dat de opdracht is gegund voor de ingevulde waarde. Opdrachtbewijs volgt eventueel later.</label>'
                        .'<details'.($directDocument!==''?' open':'').'><summary>Opdrachtbewijs toevoegen (optioneel, in plaats van handmatige bevestiging)</summary>'
                        .'<label>Opdrachtbewijs (PDF)<input form="direct-project-form" type="file" name="evidence_pdf" accept="application/pdf,.pdf"></label>'
                        .'<label>Of: bestaand documentnummer uit het relatiedossier<input form="direct-project-form" type="text" inputmode="numeric" pattern="[0-9]+" name="evidence_document_id" value="'.$h($directDocument).'"></label></details>'
                        .'<button form="direct-project-form" type="submit">Maak project voor directe opdracht</button></form>';
                }
            }
        }
    } catch (Throwable $e) {
        echo '<p>Projectoverdracht nog niet beschikbaar; de CRM-status is geen bevestiging van projectaanmaak.</p>';
    }
}

if ($tab==='overzicht') {
echo '<div class="panel"><h2>Faseovergang</h2>';
if ($next===[]) echo '<p>Geen volgende fase beschikbaar.</p>';
else {
    echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="phase_revision" value="'.(int)$item['revision'].'"><label>Volgende fase<select name="stage"><option value="">Kies een fase</option>';
    foreach ($next as $stage) echo '<option value="'.$h($stage).'">'.$h(\Brebo\Office\Crm\OfficeCrmFunnel::label($stage)).'</option>';
    echo '</select></label>';
    if (in_array('lost',$next,true) && getenv('OFFICE_CRM_DEAL_EVALUATION_SCHEMA_VERIFIED')==='enabled') {
        $lossLabels=['price'=>'Prijs','technical'=>'Technisch','internal'=>'Interne fout','planning'=>'Planning of capaciteit','commercial'=>'Commercieel','competition'=>'Concurrentie','contract'=>'Contractvoorwaarden','customer_cancelled'=>'Project geannuleerd','own_decision'=>'Eigen beslissing','unknown'=>'Onbekend'];
        echo '<fieldset data-loss-fields><legend>Reden niet-gunning (alleen bij Verloren)</legend><label>Hoofdreden<select name="loss_primary"><option value="">Selecteer hoofdreden</option>';
        foreach ($lossLabels as $code=>$label) echo '<option value="'.$h($code).'">'.$h($label).'</option>';
        echo '</select></label><label>Aanvullende reden (optioneel)<select name="loss_secondary"><option value="">Geen aanvullende reden</option>';
        foreach ($lossLabels as $code=>$label) if ($code!=='unknown') echo '<option value="'.$h($code).'">'.$h($label).'</option>';
        echo '</select></label><label>Toelichting (optioneel)<textarea name="loss_explanation" maxlength="15000"></textarea></label></fieldset>';
    }
    echo '<button type="submit">Fase bevestigen</button></form>';
}
}
if ($tab==='overzicht') echo '</div>';
if ($tab==='offertes') {
    echo '<div class="panel"><h2>Offertestudio</h2>';
    if (getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')!=='enabled') {
        echo '<p>De koppeling met calculaties is op deze Office-testomgeving nog niet beschikbaar. De Deal blijft ongewijzigd.</p><p><a href="'.$h($dealUrl.'&tab=calculaties').'">Naar calculaties</a></p>';
    } elseif (getenv('OFFICE_CALC_QUOTATION_DRAFT_ENABLED')!=='enabled' || getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')!=='enabled') {
        echo '<p>De calculatie kan worden gecontroleerd, maar het opslaan van een offerteconcept is op deze Office-testomgeving nog niet vrijgegeven. Er wordt niets gewijzigd.</p>';
    } else {
        echo '<p>Maak of kies een offerte, werk de klanttekst af en controleer de PDF. Goedkeuring en verzending volgen daarna.</p>';
    }
    echo '</div>';
    // Read-only, revision-specific source selection. A draft is not an issued quotation.
    if ($operator->canEditCrm && getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')==='enabled') {
        echo '<div class="panel"><details'.(isset($_GET['source_draft'])||empty($item['workflow_quotation_id'])?' open':'').'><summary>Calculatie kiezen of wijzigen</summary><h2>Calculaties als offertebron</h2>';
        try {
            $sourceQuery=$db->prepare('SELECT d.id AS draft_id,c.id AS native_calculation_id,v.id AS native_version_id,v.version_no,v.direct_cost,v.status AS version_status FROM office_calc_crm_drafts d JOIN calculations c ON c.office_calculation_id=d.calculation_id JOIN calculation_versions v ON v.calculation_id=c.id WHERE d.opportunity_id=? AND d.project_id IS NULL AND c.office_project_id IS NULL AND v.status<>\'external_history\'
                AND (d.created_by=? OR EXISTS (SELECT 1 FROM office_calc_crm_draft_collaborators k WHERE k.draft_id=d.id AND k.operator_id=?)) ORDER BY d.id DESC,v.version_no DESC LIMIT 100');
            $sourceQuery->execute([$id,$operator->operatorId,$operator->operatorId]);
            $sources=$sourceQuery->fetchAll(PDO::FETCH_ASSOC);
            if ($sources===[]) echo '<p>Geen opgeslagen calculatieversies beschikbaar.</p>';
            else {
                echo '<table><thead><tr><th>Calculatieconcept</th><th>Revisie</th><th>Directe kostprijs excl. btw</th><th>Bron</th></tr></thead><tbody>';
                foreach ($sources as $source) {
                    $draftId=(int)$source['draft_id'];
                    $versionNo=(int)$source['version_no'];
                    $amount=number_format((float)$source['direct_cost'],2,',','.');
                    echo '<tr><td>#'.$draftId.'</td><td>'.str_pad((string)$versionNo,2,'0',STR_PAD_LEFT).'</td><td>€ '.$h($amount).'</td><td>'.($source['version_status']==='external_confirmed'?'<a href="/office-test/calculatie/samenwerken?draft_id='.$draftId.'">Bevestigde .calc (alleen lezen)</a>':'<a href="/office-test/calculatie?draft_id='.$draftId.'">Open calculatie</a>').' · <a href="/office-test/crm/verkoopkansen/fase?id='.(int)$id.'&amp;tab=offertes&amp;source_draft='.$draftId.'&amp;source_version='.$versionNo.'">Controleer offertebron</a></td></tr>';
                }
                echo '</tbody></table>';
            }
            $selectedDraft=filter_var($_GET['source_draft']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $selectedVersion=filter_var($_GET['source_version']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (is_int($selectedDraft) && is_int($selectedVersion)) {
                $detailQuery=$db->prepare('SELECT c.id AS calculation_id,v.id AS version_id,v.direct_cost FROM office_calc_crm_drafts d JOIN calculations c ON c.office_calculation_id=d.calculation_id JOIN calculation_versions v ON v.calculation_id=c.id AND v.version_no=? WHERE d.id=? AND d.opportunity_id=? AND d.project_id IS NULL AND c.office_project_id IS NULL AND v.status<>\'external_history\'
                    AND (d.created_by=? OR EXISTS (SELECT 1 FROM office_calc_crm_draft_collaborators k WHERE k.draft_id=d.id AND k.operator_id=?)) LIMIT 1');
                $detailQuery->execute([$selectedVersion,$selectedDraft,$id,$operator->operatorId,$operator->operatorId]);
                $selected=$detailQuery->fetch(PDO::FETCH_ASSOC);
                if (!$selected) echo '<p role="alert">De geselecteerde calculatierevisie behoort niet tot deze Deal.</p>';
                else {
                    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcLineRules.php';
                    $linesQuery=$db->prepare("SELECT * FROM calculation_lines WHERE version_id=? AND line_type='item' ORDER BY sort_order,id");
                    $linesQuery->execute([(int)$selected['version_id']]);
                    $selectedLines=$linesQuery->fetchAll(PDO::FETCH_ASSOC);
                    $sum='0.00000000';
                    echo '<h3>Broncontrole · concept #'.$selectedDraft.' · revisie '.$selectedVersion.'</h3><table><thead><tr><th>Omschrijving</th><th>Hoeveelheid</th><th>Kostprijs excl. btw</th></tr></thead><tbody>';
                    foreach ($selectedLines as $line) {
                        $projection=\Brebo\Office\Calculation\OfficeCalcLineRules::project($line);
                        $lineCost=$projection['direct_total'];
                        $sum=bcadd($sum,$lineCost,8);
                        $label=$projection['rule_type']==='normal'?'':' · '.$projection['rule_label'];
                        $amount=$projection['rule_type']==='option'?$projection['option_total']:$lineCost;
                        echo '<tr><td>'.$h($line['description'].$label).'</td><td>'.$h($projection['rule_type']==='note'?'—':$projection['effective_quantity']).'</td><td>€ '.$h(number_format((float)$amount,2,',','.')).($projection['rule_type']==='option'?' · buiten basis':'').'</td></tr>';
                    }
                    echo '</tbody></table>';
                    $match=bccomp($sum,(string)$selected['direct_cost'],8)===0&&bccomp($sum,'0',8)>0;
                    echo '<p>'.($match && $selectedLines!==[]?'Kostprijscontrole geslaagd.':'Kostprijscontrole niet geslaagd; offerteoverdracht geblokkeerd.').'</p>';
                }
            }
            if ($operator->canEditCrm && getenv('OFFICE_CALC_QUOTATION_DRAFT_ENABLED')==='enabled'
                && getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')==='enabled') {
                echo '<p>Maak een offerteconcept vanuit een specifieke revisie. Dit geeft nog geen O-nummer uit.</p>';
                foreach ($sources as $source) {
                    echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="action" value="create_quotation_draft"><input type="hidden" name="source_draft" value="'.(int)$source['draft_id'].'"><input type="hidden" name="source_version" value="'.(int)$source['version_no'].'"><button type="submit">Offerteconcept maken · calculatie #'.(int)$source['draft_id'].' revisie '.(int)$source['version_no'].'</button></form>';
                }
            }
            echo '<p>Deze bedragen zijn kostprijzen, geen verkoopprijzen. Een offerteconcept en O-nummer ontstaan pas na afzonderlijke vastlegging en goedkeuring.</p>';
        } catch (Throwable $e) {
            echo '<p>Calculatiebronnen tijdelijk niet beschikbaar.</p>';
        }
        echo '</details></div>';
    }
    echo '<div class="panel"><h2>Offerte</h2>';
    if (isset($_SESSION['quotation_number_notice'])) {
        echo '<p role="status">'.$h($_SESSION['quotation_number_notice']).'</p>';
        unset($_SESSION['quotation_number_notice']);
    }
    $aiNotice=$_SESSION['quotation_ai_notice']??null;
    if (is_array($aiNotice)&&($aiNotice['actor']??null)===(int)$operator->operatorId&&($aiNotice['deal']??null)===$id) {
        echo '<p role="status">'.$h($aiNotice['message']).'</p>';
        unset($_SESSION['quotation_ai_notice']);
    }
    $numbersReady=\Brebo\Office\Intake\OfficeMount::isTest()
        && getenv('OFFICE_CRM_ORDER_QUOTATION_SCHEMA_VERIFIED')==='enabled'
        && getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')==='enabled';
    if (!$numbersReady) {
        echo '<p>De offerte-uitgifteregistratie is nog niet geactiveerd op Office-test.</p>';
    } else {
        try {
            if (getenv('OFFICE_DEAL_ACCEPTED_QUOTATION_BASIS_SCHEMA_VERIFIED')==='enabled') {
                require_once dirname(__DIR__).'/src/Crm/OfficeOrderNumbers.php';
                $searchNumber=is_string($_GET['offer_number']??null)?trim($_GET['offer_number']):'';
                echo '<details'.($searchNumber!==''?' open':'').'><summary>Historisch offertenummer opzoeken</summary><form method="get"><input type="hidden" name="id" value="'.(int)$id.'"><input type="hidden" name="tab" value="offertes">';
                echo '<label>Historisch offertenummer <input name="offer_number" maxlength="30" placeholder="O-000123-02" value="'.$h($searchNumber).'"></label><button type="submit">Zoeken</button></form>';
                if ($searchNumber!=='') {
                    $match=\Brebo\Office\Crm\OfficeOrderNumbers::findQuotation($db,$searchNumber,(int)$id);
                    if ($match===null) echo '<p>Geen overeenkomst binnen deze Deal.</p>';
                    else {
                        echo '<p><strong>'.$h($match['quotation_number']).'</strong> · offerteversie '.(int)$match['quotation_version'].' · calculatie '.$h($match['calculation_number']).'</p>';
                        echo '<p>'.($match['office_project_id']===null?'Geen projectoverdracht geregistreerd.':'Overgedragen naar project #'.(int)$match['office_project_id']).'</p>';
                    }
                }
                echo '</details>';
            }
            // Contract price comes from actual accepted evidence, not from the Deal forecast or latest draft.
            $acceptedPrice=$db->prepare("SELECT a.quotation_id,a.contract_amount_ex_vat_cents,a.accepted_at,a.evidence_reference
                FROM office_commercial_acceptances a
                WHERE a.opportunity_id=? AND a.acceptance_kind='quotation'
                ORDER BY a.accepted_at DESC LIMIT 1");
            $acceptedPrice->execute([$id]);
            $contract=$acceptedPrice->fetch(PDO::FETCH_ASSOC);
            if ($contract) {
                $contractCents=(string)$contract['contract_amount_ex_vat_cents'];
                if (preg_match('/^(?:0|[1-9][0-9]{0,13})$/D',$contractCents)) {
                    echo '<div class="contact-row"><strong>Vastgestelde contractprijs excl. btw: € '.$h(number_format(((float)$contractCents)/100,2,',','.')).'</strong>';
                    echo '<p>Geaccepteerde offerte #'.(int)$contract['quotation_id'].' · acceptatie '. $h((string)$contract['accepted_at']).'</p>';
                    echo '<p>Projectwaarde na meer- en minderwerk: nog niet gekoppeld.</p></div>';
                }
            } else {
                echo '<p>Contractprijs nog niet vastgesteld: geen geregistreerde offerteacceptatie.</p>';
            }
            $offers=$db->prepare("SELECT q.id AS quotation_id,q.title,q.version AS current_version,q.status,
                    q.approved_by,q.approved_at,q.created_by AS quotation_creator,v.created_by AS version_creator,
                    v.version AS quotation_version,v.snapshot_json,v.snapshot_sha256,
                    n.series_id,n.offer_revision
                FROM office_quotations q
                JOIN office_quotation_versions v ON v.quotation_id=q.id
                LEFT JOIN office_order_quotation_numbers n ON n.quotation_id=q.id AND n.quotation_version=v.version
                WHERE q.opportunity_id=?
                ORDER BY q.id DESC,v.version DESC LIMIT 100");
            $offers->execute([$id]);
            $rows=$offers->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) echo '<p>Voor deze Deal zijn nog geen offerteversies aangetroffen.</p>';
            foreach ($rows as $offer) {
                $issued=$offer['series_id']!==null;
                $version=(int)$offer['quotation_version'];
                $isApproved=$offer['status']==='approved'
                    && $version===(int)$offer['current_version']
                    && $offer['approved_by']!==null && $offer['approved_at']!==null;
                $historical=$version!==(int)$offer['current_version'];
                if ($historical) echo '<details class="quotation-studio-history"><summary>'.$h($offer['title']).' · eerdere versie '.$version.'</summary>';
                $statusLabel=match($offer['status']){'draft'=>'Concept','approved'=>'Goedgekeurd','sent'=>'Verzonden','accepted'=>'Geaccepteerd','rejected'=>'Afgewezen','withdrawn'=>'Ingetrokken',default=>$offer['status']};
                echo '<div class="contact-row"><strong>'.$h($offer['title']).' · versie '.$version.'</strong>';
                echo '<p>Status: '.$h($historical?'Eerdere versie':$statusLabel).'</p>';

                // Current drafts contain private calculation and customer text. Authorise the exact
                // bound version before decoding or exposing any of its content in the studio.
                $currentDraft=$offer['status']==='draft' && $version===(int)$offer['current_version'];
                if ($currentDraft) {
                    if ($item['status']!=='open' || !$operator->canEditCrm
                        || getenv('OFFICE_CALC_QUOTATION_DRAFT_ENABLED')!=='enabled'
                        || getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')!=='enabled') {
                        echo '<p>Conceptinhoud niet beschikbaar.</p></div>';
                        continue;
                    }
                    try {
                        require_once dirname(__DIR__).'/src/Quotation/OfficeCalculationQuotationDraft.php';
                        $studio=\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::studioDraftSnapshot($db,$id,(int)$offer['quotation_id'],$version,(int)$operator->operatorId);
                        if (!hash_equals((string)$offer['snapshot_sha256'],$studio['snapshot_sha256'])) {
                            throw new DomainException('De offerteversie is gewijzigd.');
                        }
                        $priceSnapshot=$studio['snapshot'];
                        $snapshotValid=true;
                    } catch (\Throwable $e) {
                        echo '<p>Conceptinhoud niet beschikbaar.</p></div>';
                        continue;
                    }
                } else {
                    // Preserve the established historical/issued commercial price register.
                    $snapshotRaw=(string)$offer['snapshot_json'];
                    $snapshotValid=hash_equals((string)$offer['snapshot_sha256'],hash('sha256',$snapshotRaw));
                    $priceSnapshot=$snapshotValid?json_decode($snapshotRaw,true):null;
                }
                $priceCents=is_array($priceSnapshot)?($priceSnapshot['amount_ex_vat_cents']??null):null;
                $validCents=(is_int($priceCents)||is_string($priceCents))
                    && preg_match('/^(?:0|[1-9][0-9]{0,13})$/D',(string)$priceCents);
                if ($validCents) {
                    $cents=(string)$priceCents;
                    $formatted=number_format(((float)$cents)/100,2,',','.');
                    echo '<p>Verkoopprijs excl. btw: € '.$h($formatted).' · offerteversie '.$version.'</p>';
                } else {
                    echo '<p>Verkoopprijs: '.($snapshotValid?'nog niet vastgesteld':'broncontrole mislukt').'</p>';
                }
                if ($issued||$isApproved) echo '<p>'.($issued?'Definitief offertenummer geregistreerd':'Klaar voor uitgifte').'</p>';

                if ($currentDraft) {
                    $fields='<input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'">'
                        .'<input type="hidden" name="quotation_id" value="'.(int)$offer['quotation_id'].'">'
                        .'<input type="hidden" name="quotation_version" value="'.$version.'">';
                    $termLines = [];
                    foreach (($priceSnapshot['term_schedule'] ?? []) as $term) {
                        $termLines[] = number_format($term['basis_points'] / 100, 2, ',', '').'% '.$term['description'];
                    }
                    require_once dirname(__DIR__).'/src/Quotation/OfficeCalculationQuotationDraft.php';
                    echo '<div class="quotation-studio-grid"><div class="quotation-studio-editor">';
                    echo '<h3>1. Offerte opstellen</h3>';
                    try {
                        $customerQuery=$db->prepare('SELECT display_name,street,postal_code,city FROM office_crm_relations WHERE id=?');
                        $customerQuery->execute([(int)$item['relation_id']]);
                        $customer=$customerQuery->fetch(PDO::FETCH_ASSOC);
                        if ($customer) echo '<p><strong>Opdrachtgever:</strong> '.$h($customer['display_name']).' · '.$h(trim(($customer['street']??'').' '.($customer['postal_code']??'').' '.($customer['city']??''))).'</p>';
                    } catch (Throwable $e) { echo '<p>Opdrachtgever tijdelijk niet beschikbaar.</p>'; }
                    if ($snapshotValid && $validCents && (int)$priceCents>0 && \Brebo\Office\Quotation\OfficeCalculationQuotationDraft::customerAiAvailable()) {
                        try {
                            $source=\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::customerAiContext($db,$id,(int)$offer['quotation_id'],$version,(int)$operator->operatorId);
                            if (!hash_equals($source['snapshot_sha256'],(string)$offer['snapshot_sha256'])) throw new DomainException('De bronversie is gewijzigd.');
                            $aiFields=$fields.'<input type="hidden" name="snapshot_sha256" value="'.$h($source['snapshot_sha256']).'">';
                            $identity=['actor'=>(int)$operator->operatorId,'deal'=>$id,'quote'=>(int)$offer['quotation_id'],'version'=>$version,'hash'=>$source['snapshot_sha256']];
                            $saved=$_SESSION['quotation_ai_proposal']??null;
                            if (is_array($saved)&&($saved['identity']??null)===$identity&&($saved['expires']??0)>=time()&&is_array($saved['text']??null)) {
                                echo '<h3>AI-tekstvoorstel beoordelen</h3><p>Dit voorstel is nog niet opgeslagen. Vergelijk met de huidige tekst en controleer de bron. AI kan fouten maken.</p><form class="office-dossier-form" method="post">'.$aiFields;
                                foreach (array_keys($saved['text']) as $key) {
                                    $label=\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::CUSTOMER_TEXT_LABELS[$key];
                                    echo '<p><strong>'.$h($label).' — huidige tekst:</strong> '.$h($priceSnapshot['customer_text'][$key]??'Nog niet ingevuld').'</p><label>'.$h($label).' — voorstel<textarea name="reviewed_text['.$h($key).']" maxlength="4000" rows="4" required>'.$h($saved['text'][$key]??'').'</textarea></label>';
                                }
                                echo '<label><input type="checkbox" name="confirm_reviewed_text" value="yes" required> Ik heb de tekst op inhoud, scope en juistheid gecontroleerd.</label><button name="action" value="review_quotation_ai" type="submit">Beoordeelde tekst opslaan als nieuwe versie</button><button name="action" value="discard_quotation_ai" type="submit" formnovalidate>Voorstel verwerpen</button></form>';
                            }
                            echo '<details class="quotation-studio-ai"><summary>AI-offertespecialist · voorstel schrijven</summary><p>Maakt een projectspecifieke inleiding en werkbeschrijving; technische uitgangspunten alleen als de bron die bevat. Planning, uitsluitingen en voorwaarden worden niet ingevuld zonder bevestigde gegevens.</p><p>Controleer de bronregels op vertrouwelijke informatie. Alleen deze regels en de technische identificatie worden via de bestaande AI-koppeling verwerkt, geen aparte klant-, prijs-, marge- of voorwaardenvelden.</p><form class="office-dossier-form" method="post">'.$aiFields.'<ul>';
                            foreach ($source['lines'] as $entry) echo '<li>'.$h(\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::displayQuantity($entry['quantity'])).' × '.$h($entry['description']).'</li>';
                            echo '</ul><label><input type="checkbox" name="confirm_ai_context" value="yes" required> Ik heb deze gegevens gecontroleerd en geef toestemming voor deze AI-verwerking.</label><button name="action" value="propose_quotation_ai" type="submit">AI-tekstvoorstel maken</button></form></details>';
                        } catch (Throwable $e) {
                            echo '<p>AI-tekstvoorstel niet beschikbaar voor deze versie of bevoegdheid. Handmatig bewerken blijft mogelijk.</p>';
                        }
                    } else {
                        echo '<p>AI-offertespecialist nog niet beschikbaar voor deze versie. Je kunt de offerte handmatig opstellen.</p>';
                    }
                    $labels=\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::CUSTOMER_TEXT_LABELS;
                    $customerFields='';
                    foreach (['Project en werkzaamheden'=>['introduction','scope','technical'],'Afspraken en voorwaarden'=>['exclusions','planning','validity','warranty','acceptance']] as $group=>$keys) {
                        $customerFields.='<fieldset><legend>'.$h($group).'</legend>';
                        foreach ($keys as $key) {
                            $customerFields.='<label>'.$h($labels[$key]).'<textarea name="customer_text['.$h($key).']" maxlength="4000" rows="3">'.$h($priceSnapshot['customer_text'][$key]??'').'</textarea></label>';
                        }
                        $customerFields.='</fieldset>';
                    }
                    echo '<form class="office-dossier-form quotation-studio-form" method="post">'.$fields.'<input type="hidden" name="action" value="set_quotation_sale_price">'.$customerFields.'<fieldset><legend>Investering en termijnen</legend><label>Verkoopprijs excl. btw (€) <input name="sale_price" inputmode="decimal" pattern="[0-9]+([.][0-9]{1,2})?" required value="'.$h($priceSnapshot['commercial_sale_price_ex_vat']??'').'" placeholder="25000.00"></label><label>Betalingstermijnen (optioneel, samen 100%)<textarea name="term_schedule" placeholder="20% Bij opdracht" maxlength="16000">'.$h(implode("\n",$termLines)).'</textarea></label></fieldset><div class="quotation-studio-actions"><button type="submit">Offerteconcept opslaan als nieuwe versie</button><button type="submit" name="generate_customer_text" value="1">Basisoffertetekst opstellen</button></div></form>';
                    echo '</div><aside class="quotation-studio-preview"><h3>2. Voorbeeld en controle</h3><p>Voorbeeld van de laatst opgeslagen versie. Sla wijzigingen eerst op voor de definitieve PDF-preview.</p>';
                    if ($snapshotValid && is_array($priceSnapshot)) {
                        echo '<article class="quotation-studio-paper"><strong class="quotation-studio-brand">BREBO</strong><h3>Offerteconcept</h3><p>'.$h($offer['title']).' · versie '.$version.'</p>';
                        foreach (['introduction','scope'] as $key) {
                            $value=$priceSnapshot['customer_text'][$key]??'';
                            if (is_string($value)&&trim($value)!=='') echo '<h4>'.$h($labels[$key]).'</h4><p>'.nl2br($h($value)).'</p>';
                        }
                        if (is_array($priceSnapshot['lines']??null)&&$priceSnapshot['lines']) {
                            echo '<h4>Werkzaamheden</h4><ul>';
                            foreach ($priceSnapshot['lines'] as $line) {
                                if (!is_array($line)) continue;
                                $type=(string)($line['rule_type']??'normal');
                                $prefix=match($type){'option'=>'Optie (niet inbegrepen): ','note'=>'Toelichting: ','allowance'=>'Stelpost: ','distributed'=>'Verdisconteerd: ','adjustable'=>'Verrekenbaar: ',default=>''};
                                echo '<li>'.$h($prefix.($type==='note'?'':\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::displayQuantity((string)($line['quantity']??'')).' × ').(string)($line['description']??'')).'</li>';
                            }
                            echo '</ul>';
                        }
                        foreach (['technical','exclusions','planning','validity','warranty','acceptance'] as $key) {
                            $value=$priceSnapshot['customer_text'][$key]??'';
                            if (is_string($value)&&trim($value)!=='') echo '<h4>'.$h($labels[$key]).'</h4><p>'.nl2br($h($value)).'</p>';
                        }
                        if ($validCents) echo '<h4>Investering</h4><p><strong>€ '.$h($formatted).' excl. btw</strong></p>';
                        if ($termLines) echo '<h4>Betalingstermijnen</h4><p>'.nl2br($h(implode("\n",$termLines))).'</p>';
                        echo '</article>';
                    }
                    echo '<form class="office-dossier-form" method="post">'.$fields.'<input type="hidden" name="action" value="preview_quotation_pdf"><button type="submit">PDF-preview bekijken</button></form>';
                    echo '<h3>3. Goedkeuren</h3>';
                    if ($validCents && (int)$priceCents>0 && in_array($item['stage'],['proposal','negotiation'],true)
                        && !in_array((int)$operator->operatorId,[(int)$offer['quotation_creator'],(int)$offer['version_creator']],true)) {
                        echo '<form class="office-dossier-form" method="post">'.$fields.'<button name="action" value="approve_quotation">Offerteversie goedkeuren</button></form>';
                    } else echo '<p>Een andere bevoegde medewerker keurt de opgeslagen versie goed zodra de prijs en fase dit toelaten.</p>';
                    echo '</aside></div>';
                }

                if ($issued) {
                    require_once dirname(__DIR__).'/src/Crm/OfficeOrderNumbers.php';
                    echo '<p>Vastgelegd nummer: <strong>'.$h(\Brebo\Office\Crm\OfficeOrderNumbers::format('O',(int)$offer['series_id'],(int)$offer['offer_revision'])).'</strong></p>';
                    $number=\Brebo\Office\Crm\OfficeOrderNumbers::format('O',(int)$offer['series_id'],(int)$offer['offer_revision']);
                    $mailLink='/office-test/email?quotation_number='.rawurlencode($number);
                    // Prefer the explicitly selected Deal contact; never silently send to another relation.
                    try {
                        $recipientQuery=$db->prepare("SELECT c.email FROM office_crm_relation_contacts rc
                            JOIN office_crm_contact_people c ON c.id=rc.contact_id
                            WHERE rc.relation_id=? AND c.id=? AND c.status='active' LIMIT 1");
                        $recipientQuery->execute([(int)$item['relation_id'],(int)$item['contact_id']]);
                        $recipient=$recipientQuery->fetchColumn();
                        if (is_string($recipient) && filter_var($recipient,FILTER_VALIDATE_EMAIL)) {
                            $mailLink.='&recipient='.rawurlencode($recipient);
                        }
                    } catch (\Throwable $recipientError) {
                        // The composer still opens without a recipient.
                    }
                    echo '<p><a href="'.$h($mailLink).'#mail-compose">Offerte voorbereiden in Office-mail</a></p>';
                    // Read-only chain status. Missing review-only tables must not break Deal access.
                    try {
                        $documentCheck=$db->prepare('SELECT document_sha256 FROM office_issued_quotation_documents WHERE quotation_id=? AND quotation_version=?');
                        $documentCheck->execute([(int)$offer['quotation_id'],$version]);
                        $documentHash=$documentCheck->fetchColumn();
                        if (!is_string($documentHash) || !preg_match('/^[a-f0-9]{64}$/D',$documentHash)) {
                            echo '<p>Document: nog geen definitieve PDF geregistreerd.</p>';
                        } else {
                            echo '<p>Document: definitieve PDF geregistreerd.</p>';
                            $deliveryCheck=$db->prepare('SELECT document_sha256,recipient,transport_reference,confirmed_at FROM office_issued_quotation_deliveries WHERE quotation_id=? AND quotation_version=?');
                            $deliveryCheck->execute([(int)$offer['quotation_id'],$version]);
                            $delivery=$deliveryCheck->fetch(PDO::FETCH_ASSOC);
                            if (!$delivery) echo '<p>Verzending: nog geen bevestigd verzendbewijs.</p>';
                            elseif (!hash_equals($documentHash,(string)$delivery['document_sha256']))
                                echo '<p>Verzending: documentcontrole mislukt; overdracht blokkeren.</p>';
                            else {
                                echo '<p>Verzending: bevestigd voor de geregistreerde PDF.</p>';
                                echo '<p>Ontvanger: '.$h($delivery['recipient']).'</p>';
                                echo '<p>Verzendbewijs: '.$h($delivery['transport_reference']).'</p>';
                                echo '<p>Bevestigd op: '.$h($delivery['confirmed_at']).'</p>';
                            }
                        }
                    } catch (\Throwable $chainError) {
                        echo '<p>Uitgiftecontrole nog niet beschikbaar; controleer de installatie van het offerte-register.</p>';
                    }

                    // Acceptance is only actionable after the exact issued PDF has confirmed delivery.
                    $deliveryReady=false;
                    try {
                        $ready=$db->prepare('SELECT 1 FROM office_issued_quotation_documents d
                            JOIN office_issued_quotation_deliveries l
                              ON l.quotation_id=d.quotation_id AND l.quotation_version=d.quotation_version
                              AND l.document_sha256=d.document_sha256
                            WHERE d.quotation_id=? AND d.quotation_version=? LIMIT 1');
                        $ready->execute([(int)$offer['quotation_id'],$version]);
                        $deliveryReady=$ready->fetchColumn()!==false;
                    } catch (\Throwable $readinessError) {
                        $deliveryReady=false;
                    }
                    if ($operator->canEditCrm && $item['stage']==='won' && $version===(int)$offer['current_version']
                        && in_array($offer['status'],['approved','sent'],true) && $deliveryReady) {
                        echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'">';
                        echo '<input type="hidden" name="quotation_id" value="'.(int)$offer['quotation_id'].'"><input type="hidden" name="quotation_version" value="'.$version.'">';
                        echo '<input type="hidden" name="deal_revision" value="'.(int)$item['revision'].'">';
                        echo '<p>Controleer de Deal-wijzigingen voor deze calculatie voordat je het akkoord verwerkt.</p>';
                        echo '<button name="action" value="review_issued_quotation_revision" formnovalidate>Deal-wijzigingen gecontroleerd</button>';
                        echo '<label>Documentnummer klantakkoord voor deze offerteversie<input name="evidence_document_id" type="number" min="1" required></label>';
                        echo '<button name="action" value="accept_issued_quotation">Akkoord vastleggen en project aanmaken</button></form>';
                    }
                } elseif ($isApproved && $operator->canEditCrm && $item['status']==='open'
                    && in_array($item['stage'],['proposal','negotiation'],true)) {
                    echo '<form class="office-dossier-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'">';
                    echo '<input type="hidden" name="action" value="issue_quotation_number">';
                    echo '<input type="hidden" name="quotation_id" value="'.(int)$offer['quotation_id'].'">';
                    echo '<input type="hidden" name="quotation_version" value="'.$version.'">';
                    echo '<button type="submit">O-nummer vastleggen voor goedgekeurde versie</button></form>';
                } else {
                    echo '<p>Geen O-nummer uitgegeven. Uitgifte vereist een actuele, goedgekeurde versie.</p>';
                }
                echo '</div>';
                if ($historical) echo '</details>';
            }
            echo '<p>De definitieve stappen volgen na goedkeuring: nummer vastleggen, verzenden en klantakkoord verwerken.</p>';
        } catch (\Throwable $e) {
            error_log('Deal quotation list unavailable ('.get_class($e).')');
            echo '<p>Offerteversies tijdelijk niet beschikbaar. Controleer de schemas en featureflags.</p>';
        }
    }
    echo '</div>';
}
if ($tab==='overzicht') {
    echo '<section class="panel" aria-label="Ontbrekende intakegegevens"><h2>Opdrachtgegevens aanvullen</h2>';
    $leadIntake=['data'=>[]];
    if (getenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED')==='enabled'
        && getenv('OFFICE_TEST_FR201_SCHEMA_VERIFIED')==='enabled') {
        try {
            $origin=$db->prepare('SELECT id FROM office_crm_leads WHERE converted_opportunity_id=? LIMIT 1');
            $origin->execute([$id]);
            $leadId=$origin->fetchColumn();
            if ($leadId!==false) {
                require_once dirname(__DIR__).'/src/Process/OfficeFr201Repository.php';
                require_once dirname(__DIR__).'/src/Process/OfficeFr201Intake.php';
                $leadIntake=(new \Brebo\Office\Process\OfficeFr201Repository($db))->load((int)$leadId);
                echo '<h3>Gegevens uit oorspronkelijke Lead</h3>';
                $leadFields=\Brebo\Office\Process\OfficeFr201Intake::fields();
                foreach (['scope','materials','quantities','documents','planning','uncertainties'] as $key) {
                    if (!isset($leadFields[$key])) continue;
                    $value=$leadIntake['data'][$key]??'';
                    echo '<p><strong>'.$h($leadFields[$key]['label']).'</strong>: '.(is_string($value)&&trim($value)!==''?nl2br($h($value),false):'<em>Nog aan te vullen</em>').'</p>';
                }
                echo '<p>De oorspronkelijke Lead blijft ongewijzigd. Aanvullingen horen bij deze Deal.</p>';
            } else {
                echo '<p>Rechtstreeks aangemaakte Deal: geen oorspronkelijke Lead nodig om gegevens aan te vullen.</p>';
            }
        } catch (\Throwable $e) {
            echo '<p>Gegevens uit de oorspronkelijke Lead zijn tijdelijk niet beschikbaar. De Deal-aanvullingen blijven afzonderlijk beschikbaar.</p>';
        }
    }
    if (getenv('OFFICE_CRM_DEAL_INTAKE_SCHEMA_VERIFIED')==='enabled') {
        try {
            require_once dirname(__DIR__).'/src/Crm/OfficeCrmDealIntake.php';
            $service=new \Brebo\Office\Crm\OfficeCrmDealIntake($db);
            $saved=$service->load($id);
            if (isset($_SESSION['deal_intake_notice'])) {
                echo '<p role="status">'.$h($_SESSION['deal_intake_notice']).'</p>';
                unset($_SESSION['deal_intake_notice']);
            }
            $editable=$operator->canEditCrm && $item['status']==='open';
            if ($editable) {
                echo '<h3>Gegevens aanvullen en actualiseren</h3><form method="post" class="office-dossier-form"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_opportunity_csrf']).'"><input type="hidden" name="action" value="save_deal_intake"><input type="hidden" name="intake_revision" value="'.(int)$saved['revision'].'">';
            } else {
                echo '<h3>Opgeslagen Deal-aanvullingen</h3>';
            }
            foreach (\Brebo\Office\Crm\OfficeCrmDealIntake::FIELDS as $key=>$label) {
                $value=$saved['data'][$key]??($leadIntake['data'][$key]??'');
                if ($editable) echo '<label>'.$h($label).'<textarea name="intake['.$h($key).']" maxlength="10000" rows="3">'.$h($value).'</textarea></label>';
                else echo '<p><strong>'.$h($label).'</strong>: '.(is_string($value)&&trim($value)!==''?nl2br($h($value),false):'<em>Niet ingevuld</em>').'</p>';
            }
            if (getenv('OFFICE_CRM_DEAL_CATEGORIES_SCHEMA_VERIFIED')==='enabled') {
                require_once dirname(__DIR__).'/src/Crm/OfficeDealQuestionnaire.php';
                $categoryQuery=$db->prepare('SELECT category_code FROM office_crm_deal_categories WHERE opportunity_id=? ORDER BY category_code');
                $categoryQuery->execute([$id]);
                echo \Brebo\Office\Crm\OfficeDealQuestionnaire::render($categoryQuery->fetchAll(PDO::FETCH_COLUMN),$saved['data'],$editable);
            }
            if ($editable) echo '<label>Waarom worden de gegevens aangepast?<input name="intake_reason" maxlength="500" required></label><button type="submit">Aanvullingen opslaan</button></form>';
        } catch (\Throwable $e) {echo '<p>Deal-aanvullingen tijdelijk niet beschikbaar.</p>';}
    } else {
        echo '<p>Deal-aanvullingen zijn op deze omgeving nog niet geactiveerd.</p>';
    }
    echo '</section>';
}
if ($tab==='communicatie') {
    require_once dirname(__DIR__).'/src/Crm/OfficeDealCustomerIntakePanel.php';
    $notice=$_SESSION['deal_customer_intake_notice']??null;
    if (is_array($notice)&&($notice['id']??null)===$id) {
        echo '<p role="status">'.$h($notice['message']).'</p>';
        unset($_SESSION['deal_customer_intake_notice']);
    }
    if ($operator->canEditCrm) {
        try {
            echo \Brebo\Office\Crm\OfficeDealCustomerIntakePanel::render($db,$item,(int)$operator->operatorId,(string)$_SESSION['crm_opportunity_csrf']);
        } catch (Throwable $e) {echo '<p>Persoonlijke klantintake is tijdelijk niet beschikbaar.</p>';}
    } else echo '<p>Geen schrijfrecht voor uitnodigingen en klantbeoordeling.</p>';
}
if ($tab==='gebouwen' && !$buildingReady) echo '<p>Gebouwbeheer is niet beschikbaar voor deze Deal.</p>';
if (getenv('OFFICE_CRM_DEAL_MUTATION_HISTORY_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_CRM_DEAL_AUTOSAVE_ENABLED')==='enabled') echo '<span hidden data-office-autosave="enabled"></span>';
echo '</section></main><script src="/office-test/crm/verkoopkansen/deal.js" defer></script></body></html>';
