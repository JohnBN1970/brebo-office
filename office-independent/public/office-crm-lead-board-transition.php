<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') { http_response_code(405); exit; }
if (getenv('OFFICE_TEST_CRM_ENABLED')!=='enabled' || getenv('OFFICE_CRM_AUTH_MODE')!=='session_only'
 || getenv('OFFICE_CRM_SESSION_MODE')!=='enabled' || getenv('OFFICE_LOGIN_ENABLED')!=='enabled'
 || getenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED')!=='enabled') { http_response_code(503); echo json_encode(['error'=>'CRM is niet beschikbaar']); exit; }
if (getenv('OFFICE_CRM_LEADS_WRITE_ENABLED')!=='enabled') { http_response_code(403); echo json_encode(['error'=>'Leads wijzigen is niet geactiveerd op de server']); exit; }
$host=$_SERVER['HTTP_HOST']??'';
if (!is_string($host) || !hash_equals((string)getenv('OFFICE_PUBLIC_HOST'),$host)
 || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') { http_response_code(403); exit; }
try {
 foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) require_once dirname(__DIR__).'/src/Intake/'.$file;
 $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
 $provider=new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
 $operator=$provider->currentOperator();

    // CC_CRM_REMAINING_ROUTE_GUARD
    if (getenv('OFFICE_BASE_PATH') === '/office-test'
        && $operator !== null) {
        try {
            require_once dirname(__DIR__)
                .'/src/Crm/OfficeCrmScope.php';

            $routeScope = new
                \Brebo\Office\Crm\OfficeCrmScope($db);

            $routeActor = (int)$operator->operatorId;

            if (!$routeScope->allows(
                $routeActor, 'read_all'
            )) {
                http_response_code(403);
                exit('Geen toegang tot dit CRM-onderdeel.');
            }

            if (!$routeScope->allows(
                $routeActor, 'edit'
            ) || !$operator->canEditCrm) {
                http_response_code(403);
                exit('Geen CRM-bewerkrecht.');
            }

        } catch (\Throwable $e) {
            http_response_code(503);
            exit('CRM-autorisatie niet beschikbaar.');
        }
    }

 if (!$operator) { http_response_code(401); exit; }
 $active=$db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 LIMIT 1');
 $active->execute([$operator->operatorId]); if (!$active->fetchColumn()) { http_response_code(403); exit; }
 if (session_status()!==PHP_SESSION_ACTIVE) {
  session_name('BREBO_CRM_LEAD_BOARD');
  session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/crm','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
  if (!session_start()) { http_response_code(503); echo json_encode(['error'=>'Sessie niet beschikbaar']); exit; }
 }
 $csrf=$_POST['csrf']??null;
 if (!is_string($csrf) || !isset($_SESSION['crm_lead_board_csrf']) || !hash_equals($_SESSION['crm_lead_board_csrf'],$csrf)) { http_response_code(403); echo json_encode(['error'=>'Sessie verlopen; vernieuw de pagina']); exit; }
 $id=filter_var($_POST['lead_id']??null,FILTER_VALIDATE_INT);
 $target=$_POST['stage']??null;
 $next=['new'=>['contacted','onhold','rejected','junk'],'contacted'=>['new','qualified','onhold','rejected','junk'],'onhold'=>['new','contacted','qualified','rejected','junk'],'qualified'=>['contacted','onhold','rejected','junk'],'rejected'=>['contacted'],'junk'=>['new'],'accepted'=>['qualified']];
 if (!$id || !is_string($target) || !in_array($target,array_keys($next),true)) { http_response_code(400); exit; }
 if (getenv('OFFICE_TEST_FR201_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_TEST_FR201_WRITE_ENABLED')==='enabled' && getenv('OFFICE_TEST_FR201_READINESS_ENABLED')==='enabled' && in_array($target,['qualified','onhold','rejected'],true)) { http_response_code(409); echo json_encode(['error'=>'Leg het menselijke besluit vast in de kwalificatietab.']); exit; }
 $db->beginTransaction();

    // CC_LEAD_TRANSACTION_SCOPE
    if (getenv('OFFICE_BASE_PATH') === '/office-test') {
        require_once dirname(__DIR__)
            .'/src/Crm/OfficeCrmScope.php';

        $leadScope = new
            \Brebo\Office\Crm\OfficeCrmScope($db);

        if (!$leadScope->canEditLead(
            (int)$operator->operatorId,
            (int)$id
        )) {
            throw new \RuntimeException(
                'crm_lead_scope_denied'
            );
        }
    }

    $stmt=$db->prepare('SELECT stage,status,converted_opportunity_id FROM office_crm_leads WHERE id=? FOR UPDATE');
 $stmt->execute([$id]); $lead=$stmt->fetch(PDO::FETCH_ASSOC);
 if (!$lead || $lead['status']!=='active' || $lead['converted_opportunity_id']!==null || !in_array($target,$next[$lead['stage']]??[],true)) {
  $db->rollBack(); http_response_code(409); echo json_encode(['error'=>'Faseovergang niet toegestaan']); exit;
 }
 $stmt=$db->prepare('UPDATE office_crm_leads SET stage=? WHERE id=?'); $stmt->execute([$target,$id]);
 $stmt=$db->prepare("INSERT INTO office_crm_lead_events (lead_id,actor_operator_id,event_type,old_stage,new_stage) VALUES (?,?,'stage_changed',?,?)");
 $stmt->execute([$id,(string)$operator->operatorId,$lead['stage'],$target]);
 $db->commit(); echo json_encode(['ok'=>true]);
} catch (Throwable $e) { if (isset($db) && $db->inTransaction()) $db->rollBack(); error_log('CRM lead board transition failed: '.$e->getMessage()); http_response_code(503); echo json_encode(['error'=>'Opslaan mislukt; controleer serverlog']); }

