<?php
declare(strict_types=1);

/** Native read-only CRM requests view for the isolated Office test router. */
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'");
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    header('Allow: GET, POST'); http_response_code(405); exit;
}
$convertAction=($_POST['lead_action']??null)==='convert';
$buildingAction=in_array($_POST['building_action']??null,['replace_links','create','search_pdok'],true);
if ($requestMethod === 'POST' && !$buildingAction && !$convertAction && (
    getenv('OFFICE_TEST_FR201_WRITE_ENABLED') !== 'enabled'
    || getenv('OFFICE_TEST_FR201_SCHEMA_VERIFIED') !== 'enabled'
    || getenv('OFFICE_TEST_FR201_READINESS_ENABLED') !== 'enabled'
)) { http_response_code(403); exit('FR-201 schrijven niet ingeschakeld.'); }
$base = getenv('OFFICE_BASE_PATH') === '/office-test' ? '/office-test' : '/office';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (!in_array($path, [$base.'/crm/aanvragen', $base.'/crm/aanvragen/detail'], true)) {
    http_response_code(404); exit;
}
if (getenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED') !== 'enabled') {
    require __DIR__.'/crm-requests-legacy-view.php';
    exit;
}
if (getenv('OFFICE_TEST_CRM_ENABLED') !== 'enabled'
    || getenv('OFFICE_CRM_AUTH_MODE') !== 'session_only'
    || getenv('OFFICE_CRM_SESSION_MODE') !== 'enabled'
    || getenv('OFFICE_LOGIN_ENABLED') !== 'enabled'
    || getenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED') !== 'enabled') {
    http_response_code(503); exit('Aanvragen niet beschikbaar.');
}
$host = $_SERVER['HTTP_HOST'] ?? '';
$allowed = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowed) || $allowed === '' || !hash_equals($allowed, (string)$host)
    || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403); exit;
}
try {
    foreach (['OfficeMount.php', 'WebsiteCrmOperatorContext.php',
              'WebsiteCrmOperatorSessionProviderInterface.php',
              'WebsiteOfficeCrmSessionRepository.php',
              'WebsiteOfficeCrmCookieSessionProvider.php'] as $file) {
        require_once dirname(__DIR__).'/src/Intake/'.$file;
    }
    require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingAvailability.php';
    $db = new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '',
        getenv('OFFICE_INTAKE_DB_USER') ?: '', getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $provider = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time());
    $operator = $provider->currentOperator();
    if ($operator === null) {
        header('Location: '.\Brebo\Office\Intake\OfficeMount::route('inloggen'), true, 302); exit;
    }
    $active = $db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 LIMIT 1');
    $active->execute([$operator->operatorId]);
    if ($active->fetchColumn() === false) {
        http_response_code(403); exit('Geen CRM-toegang.');
    }
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmScope.php';
    $crmScope = new \Brebo\Office\Crm\OfficeCrmScope($db);
    $crmActor = (int)$operator->operatorId;
    $leadScope = '1=1';

    if ($base === '/office-test') {
        if (!$crmScope->hasCrmRead($crmActor)) {
            http_response_code(403);
            exit('Geen CRM-toegang.');
        }

        $leadScope = $crmScope->leadFilter($crmActor);

        if ($requestMethod === 'POST'
            && !$crmScope->allows($crmActor,'edit')) {
            http_response_code(403);
            exit('Geen CRM-bewerkingsrecht.');
        }
    }

    // Resolve operator IDs to display names without changing stored ownership IDs.
    $operatorNames = [];
    $operatorRows = $db->query('SELECT id,username FROM office_operator_accounts')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($operatorRows as $operatorRow) {
        $operatorNames[(string)$operatorRow['id']] = (string)$operatorRow['username'];
    }
    // Optional FR-201 write: only the authenticated detail endpoint, never board/list.
    if ($requestMethod === 'POST') {
        if ($path !== $base.'/crm/aanvragen/detail' || $base !== '/office-test') {
            http_response_code(405); exit;
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_name('BREBO_CRM_LEAD_BOARD');
            session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/crm','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
            if (!session_start()) { http_response_code(503); exit('Formuliersessie niet beschikbaar.'); }
        }
        $csrf = $_POST['csrf_token'] ?? null;
        if (!is_string($csrf) || !is_string($_SESSION['crm_lead_board_csrf'] ?? null)
            || !hash_equals($_SESSION['crm_lead_board_csrf'], $csrf)) {
            http_response_code(403); exit('Ongeldige formulierbeveiliging.');
        }
        $routeId = $_GET['id'] ?? null;
        $id = filter_var($_POST['lead_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!is_int($id) || (string)$id !== $routeId) {
            http_response_code(400);
            exit('Ongeldig aanvraagnummer.');
        }

        if ($base === '/office-test' && !$crmScope->canEditLead($crmActor,$id)) {
            http_response_code(403);
            exit('Geen schrijfrecht voor deze aanvraag.');
        }

        if ($convertAction) {
            if (!is_int($id) || (string)$id!==$routeId) {http_response_code(400);exit;}
            foreach (['OFFICE_CRM_LEADS_WRITE_ENABLED','OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED','OFFICE_CRM_OPPORTUNITIES_WRITE_ENABLED'] as $flag) {
                if (getenv($flag)!=='enabled') {http_response_code(403);exit('Conversie niet beschikbaar.');}
            }
            try {
                $db->beginTransaction();
                $q=$db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 FOR UPDATE');
                $q->execute([$operator->operatorId]);
                if (!$q->fetchColumn()) throw new DomainException('Geen CRM-schrijfrecht.');
                $q=$db->prepare('SELECT id,title,description,relation_id,stage,status,converted_opportunity_id FROM office_crm_leads WHERE id=? FOR UPDATE');
                $q->execute([$id]); $lead=$q->fetch(PDO::FETCH_ASSOC);
                if (!$lead) throw new DomainException('Lead niet gevonden.');
                if ($lead['converted_opportunity_id']!==null) {
                    $dealId=(int)$lead['converted_opportunity_id'];
                } else {
                    if ($lead['stage']!=='qualified' || $lead['status']!=='active') throw new DomainException('Lead moet gekwalificeerd en actief zijn.');
                    $q=$db->prepare("SELECT id FROM office_crm_relations WHERE id=? AND status='active' FOR UPDATE");
                    $q->execute([$lead['relation_id']]);
                    if (!$q->fetchColumn()) throw new DomainException('Koppel eerst een actieve relatie.');
                    if (getenv('OFFICE_TEST_FR201_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_TEST_FR201_WRITE_ENABLED')==='enabled' && getenv('OFFICE_TEST_FR201_READINESS_ENABLED')==='enabled') {
                        require_once dirname(__DIR__).'/src/Process/OfficeLeadQualificationReview.php';
                        require_once dirname(__DIR__).'/src/Process/OfficeFr201Repository.php';
                        $review=(new \Brebo\Office\Process\OfficeFr201Repository($db))->load((int)$id)['data'];
                        $relation=\Brebo\Office\Process\OfficeLeadQualificationReview::relation($db,(int)$id,true);
                        $owner=$db->prepare('SELECT owner_operator_id FROM office_crm_leads WHERE id=?');$owner->execute([$id]);
                        if ((string)$owner->fetchColumn()!==(string)$operator->operatorId || !\Brebo\Office\Process\OfficeLeadQualificationReview::validDecision($review,$relation,(int)$operator->operatorId,\Brebo\Office\Process\OfficeLeadQualificationReview::leadFingerprint($db,(int)$id))) throw new DomainException('Leg eerst een actueel menselijk kwalificatiebesluit vast.');
                    }
                    $ids=[];
                    if (getenv('OFFICE_CRM_LEAD_BUILDINGS_SCHEMA_VERIFIED')==='enabled') {
                        $q=$db->prepare('SELECT building_id FROM office_crm_lead_buildings WHERE lead_id=? ORDER BY building_id FOR UPDATE');
                        $q->execute([$id]); $ids=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
                    }
                    if ($ids!==[]) {
                        foreach (['OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED','OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED','OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED'] as $flag) {
                            if (getenv($flag)!=='enabled') throw new DomainException('Gebouwkoppeling niet beschikbaar.');
                        }
                        if (count($ids)>1 && getenv('OFFICE_CRM_DEAL_MULTI_BUILDINGS_SCHEMA_VERIFIED')!=='enabled') throw new DomainException('Meerdere gebouwen niet beschikbaar.');
                        $q=$db->prepare("SELECT b.id FROM office_buildings b WHERE b.id=? AND b.active=1 AND (EXISTS (SELECT 1 FROM office_building_register_grants g WHERE g.building_id=b.id AND g.operator_id=?) OR EXISTS (SELECT 1 FROM office_project_buildings pb JOIN office_project_memberships m ON m.project_id=pb.project_id WHERE pb.building_id=b.id AND m.operator_id=? AND m.permission IN ('read','manage'))) FOR UPDATE");
                        foreach ($ids as $bid) {
                            $q->execute([$bid,$operator->operatorId,$operator->operatorId]);
                            if (!$q->fetchColumn()) throw new DomainException('Geen toegang tot gekoppeld gebouw.');
                        }
                    }
                    require_once dirname(__DIR__).'/src/Crm/OfficeCrmOpportunityRepository.php';
                    $dealId=(new \Brebo\Office\Crm\OfficeCrmOpportunityRepository($db))->create((int)$lead['relation_id'],(string)$lead['title']);
                    require_once dirname(__DIR__).'/src/Process/OfficeLeadQualification.php';
                    \Brebo\Office\Process\OfficeLeadQualification::seedDealCategories($db,(int)$id,$dealId,(string)$operator->operatorId);
                    if (isset($review) && getenv('OFFICE_CRM_DEAL_INTAKE_SCHEMA_VERIFIED')==='enabled') {
                        require_once dirname(__DIR__).'/src/Crm/OfficeCrmDealIntake.php';
                        $facts=array_intersect_key($review,\Brebo\Office\Crm\OfficeCrmDealIntake::FIELDS);
                        if ($facts!==[]) (new \Brebo\Office\Crm\OfficeCrmDealIntake($db))->save($dealId,(int)$operator->operatorId,0,$facts,'Overname gecontroleerde leadintake');
                    }
                    $q=$db->prepare('UPDATE office_crm_opportunities SET description=? WHERE id=?');
                    $q->execute([$lead['description'],$dealId]);
                    if ($ids!==[]) {
                        require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingAudit.php';
                        $audit=new \Brebo\Office\Buildings\OfficeBuildingAudit($db);
                        $q=$db->prepare('INSERT INTO office_crm_deal_buildings (opportunity_id,building_id) VALUES (?,?)');
                        foreach ($ids as $bid) {
                            $q->execute([$dealId,$bid]);
                            $audit->record($bid,(int)$operator->operatorId,'linked','deal',$dealId,['linked'=>false],['linked'=>true]);
                        }
                    }
                    $q=$db->prepare("UPDATE office_crm_leads SET converted_opportunity_id=?,converted_at=NOW(),status='converted',stage='converted' WHERE id=? AND status='active' AND converted_opportunity_id IS NULL");
                    $q->execute([$dealId,$id]);
                    if ($q->rowCount()!==1) throw new DomainException('Lead gewijzigd.');
                    $q=$db->prepare("INSERT INTO office_crm_lead_events (lead_id,actor_operator_id,event_type,old_stage,new_stage,note) VALUES (?,?,'converted','qualified','converted',?)");
                    $q->execute([$id,(string)$operator->operatorId,'Omgezet naar deal #'.$dealId]);
                }
                $db->commit();
                header('Location: '.$base.'/crm/verkoopkansen/fase?id='.$dealId,true,303);exit;
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                http_response_code(409);
                exit($e instanceof DomainException ? htmlspecialchars($e->getMessage(),ENT_QUOTES,'UTF-8') : 'Conversie mislukt. Geen gegevens gewijzigd.');
            }
        }
        if ($buildingAction) {
            if (getenv('OFFICE_CRM_LEADS_WRITE_ENABLED')!=='enabled' || getenv('OFFICE_CRM_LEAD_BUILDINGS_SCHEMA_VERIFIED')!=='enabled' || getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED')!=='enabled') {http_response_code(403);exit;}
            if (!is_int($id) || (string)$id!==$routeId || !is_array($_POST['building_ids']??[]) || count($_POST['building_ids']??[])>200) {http_response_code(400);exit;}
            $db->beginTransaction();
            try {
                $q=$db->prepare("SELECT l.id FROM office_crm_leads l JOIN office_operator_accounts a ON a.id=? AND a.active=1 AND a.can_edit_crm=1 WHERE l.id=? AND l.owner_operator_id=? AND l.status='active' AND l.converted_opportunity_id IS NULL FOR UPDATE");
                $q->execute([$operator->operatorId,$id,(string)$operator->operatorId]);
                if (!$q->fetchColumn()) throw new DomainException('Geen schrijfrecht.');
                $q=$db->prepare('SELECT building_id FROM office_crm_lead_buildings WHERE lead_id=? ORDER BY building_id FOR UPDATE');
                $q->execute([$id]);$old=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
                if (!is_string($_POST['building_revision']??null) || !hash_equals(hash('sha256',implode(',',$old)),$_POST['building_revision'])) throw new DomainException('Gebouwkoppelingen gewijzigd.');
                if (($_POST['building_action']??null)==='search_pdok') {
                    if (getenv('OFFICE_BUILDING_CREATE_ENABLED')!=='enabled' || getenv('OFFICE_BUILDING_BAG_SCHEMA_VERIFIED')!=='enabled') throw new DomainException('PDOK niet beschikbaar.');
                    $db->rollBack();
                    $pdokForm=is_array($_POST['new_building']??null)?$_POST['new_building']:[];
                    unset($pdokForm['pdok_results']);
                    try {
                        require_once dirname(__DIR__).'/src/Buildings/OfficePdokAddressLookup.php';
                        require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateForm.php';
                        $query=\Brebo\Office\Buildings\OfficeBuildingCreateForm::searchQuery($pdokForm);
                        if (!is_string($query)) throw new DomainException('Invalid query');
                        $pdokForm['pdok_results']=(new \Brebo\Office\Buildings\OfficePdokAddressLookup())->search($query);
                        $pdokNotice=$pdokForm['pdok_results']===[]?'Geen BAG-adressen gevonden.':'';
                    } catch (Throwable $e) {$pdokNotice='PDOK zoeken mislukt.';}
                } else {
                $ids=[];
                if (($_POST['building_action']??null)==='create') {
                    if (getenv('OFFICE_BUILDING_CREATE_ENABLED')!=='enabled' || !is_array($_POST['new_building']??null)) throw new DomainException('Registratie niet beschikbaar.');
                    require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateService.php';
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
                    $ids=array_merge($old,[(int)$bid]);
                }
                $q=$db->prepare("SELECT b.id FROM office_buildings b WHERE b.id=? AND b.active=1 AND (EXISTS (SELECT 1 FROM office_building_register_grants g WHERE g.building_id=b.id AND g.operator_id=?) OR EXISTS (SELECT 1 FROM office_project_buildings pb JOIN office_project_memberships m ON m.project_id=pb.project_id WHERE pb.building_id=b.id AND m.operator_id=? AND m.permission IN ('read','manage')))");
                foreach (($_POST['building_action']??null)==='create'?[]:($_POST['building_ids']??[]) as $v) {
                    $bid=is_scalar($v)?filter_var($v,FILTER_VALIDATE_INT):false;
                    if (!$bid || $bid<1) throw new DomainException('Ongeldig gebouw.');
                    $q->execute([$bid,$operator->operatorId,$operator->operatorId]);
                    if (!$q->fetchColumn()) throw new DomainException('Geen gebouwtoegang.');
                    $ids[]=$bid;
                }
                foreach ($old as $existingId) {
                    $q->execute([$existingId,$operator->operatorId,$operator->operatorId]);
                    if (!$q->fetchColumn()) throw new DomainException('Geen toegang tot bestaande koppeling.');
                }
                if (getenv('OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED')!=='enabled') throw new DomainException('building_audit_unavailable');
                require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingAudit.php';
                $audit=new \Brebo\Office\Buildings\OfficeBuildingAudit($db);
                $ids=array_values(array_unique($ids));sort($ids,SORT_NUMERIC);
                $del=$db->prepare('DELETE FROM office_crm_lead_buildings WHERE lead_id=? AND building_id=?');
                foreach (array_diff($old,$ids) as $bid) $del->execute([$id,$bid]);
                $ins=$db->prepare('INSERT INTO office_crm_lead_buildings (lead_id,building_id) VALUES (?,?)');
                foreach (array_diff($ids,$old) as $bid) $ins->execute([$id,$bid]);
                foreach (array_diff($old,$ids) as $bid) $audit->record($bid,(int)$operator->operatorId,'unlinked','lead',$id,['linked'=>true],['linked'=>false]);
                foreach (array_diff($ids,$old) as $bid) $audit->record($bid,(int)$operator->operatorId,'linked','lead',$id,['linked'=>false],['linked'=>true]);
                $db->commit();
                }
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                http_response_code(409);exit('Gebouwkoppelingen niet opgeslagen. Ververs de pagina.');
            }
            if (($_POST['building_action']??null)!=='search_pdok') {
                $_SESSION['crm_lead_board_csrf']=bin2hex(random_bytes(32));
                header('Location: '.$base.'/crm/aanvragen/detail?id='.$id.(($_GET['tab']??null)==='gebouwen'?'&tab=gebouwen':''),true,303);exit;
            }
        } else {
        $revision = filter_var($_POST['expected_revision'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
        $reason = $_POST['change_reason'] ?? null;
        $values = $_POST['fr201'] ?? null;
        if (($_POST['fr201_action'] ?? null) !== 'save_supplement'
            || !is_int($id) || !is_int($revision) || !is_string($reason)
            || !is_string($routeId) || !ctype_digit($routeId) || (string)$id !== $routeId
            || !is_array($values) || count($values) > 65
            || !is_string($_POST['fr201_decision']??'')) {
            http_response_code(400); exit('Ongeldige formuliergegevens.');
        }
        if (!$operator->canEditCrm || getenv('OFFICE_CRM_LEADS_WRITE_ENABLED')!=='enabled') {http_response_code(403);exit('Geen CRM-schrijfrecht.');}
        // A lead supplement is editable only for its assigned owner while the
        // lead remains active and has not been converted to a deal.
        $exists = $db->prepare("SELECT owner_operator_id FROM office_crm_leads WHERE id=? AND status='active' AND converted_opportunity_id IS NULL");
        $exists->execute([$id]);
        $leadOwner = $exists->fetchColumn();
        if ($leadOwner === false) { http_response_code(404); exit('Lead niet beschikbaar.'); }
        if (!is_scalar($leadOwner) || (string)$leadOwner === '' || !hash_equals((string)$leadOwner, (string)$operator->operatorId)) {
            http_response_code(403); exit('Alleen de toegewezen leadverantwoordelijke mag FR-201 aanvullen.');
        }
        require_once dirname(__DIR__).'/src/Process/OfficeFr201Repository.php';
        try {
            (new \Brebo\Office\Process\OfficeFr201Repository($db))->save(
                (int)$id, (string)$operator->operatorId, (int)$revision, $values, $reason, $_POST['fr201_decision']??''
            );
        } catch (\InvalidArgumentException $e) {
            http_response_code(400); exit('Ongeldige aanvulling of wijzigingsreden.');
        } catch (\RuntimeException $e) {
            http_response_code(409); exit('De intake is gewijzigd. Ververs de pagina.');
        }
        $_SESSION['crm_lead_board_csrf'] = bin2hex(random_bytes(32));
        header('Location: '.$base.'/crm/aanvragen/detail?id='.(int)$id.(($_GET['tab']??null)==='kwalificatie'?'&tab=kwalificatie':''), true, 303);
        exit;
        }
    }
    if ($path === $base.'/crm/aanvragen/detail') {
        $rawId = $_GET['id'] ?? null;
        if (!is_string($rawId) || !ctype_digit($rawId) || strlen($rawId) > 18 || (int)$rawId < 1) {
            http_response_code(400); exit('Ongeldig aanvraagnummer.');
        }
        $stmt = $db->prepare("SELECT l.id,l.title,l.stage,l.status,l.description,l.source_detail,l.campaign,l.received_at,l.owner_operator_id,l.relation_id,l.contact_name,l.contact_email,l.converted_at,l.converted_opportunity_id,
            COALESCE(s.label,'Onbekende bron') AS source_name,s.code AS source_code,r.display_name AS relation_name
            FROM office_crm_leads l LEFT JOIN office_crm_lead_sources s ON s.id=l.source_id
            LEFT JOIN office_crm_relations r ON r.id=l.relation_id WHERE l.id=? AND (".$leadScope.") LIMIT 1");
        $stmt->execute([(int)$rawId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$item) { http_response_code(404); exit('Aanvraag niet gevonden.'); }
    } else {
        $stageFilter = $_GET['fase'] ?? '';
        if (!is_string($stageFilter) || strlen($stageFilter) > 32 || ($stageFilter !== '' && !preg_match('/^[a-z0-9_-]+$/D', $stageFilter))) { http_response_code(400); exit('Ongeldige fase.'); }
        $sourceFilter = $_GET['bron'] ?? '';
        if (!is_string($sourceFilter) || strlen($sourceFilter) > 64 || ($sourceFilter !== '' && !preg_match('/^[a-z0-9_-]+$/D', $sourceFilter))) { http_response_code(400); exit('Ongeldige bron.'); }
        $campaignFilter = $_GET['campagne'] ?? '';
        if (!is_string($campaignFilter) || !mb_check_encoding($campaignFilter, 'UTF-8')
            || mb_strlen($campaignFilter, 'UTF-8') > 255 || preg_match('/[\x00-\x1F\x7F]/', $campaignFilter)) {
            http_response_code(400); exit('Ongeldige campagne.');
        }
        $yearFilter = $_GET['jaar'] ?? '';
        if (!is_string($yearFilter) || ($yearFilter !== '' && (!preg_match('/^[0-9]{4}$/D', $yearFilter)
            || (int)$yearFilter < 1900 || (int)$yearFilter > 9998))) {
            http_response_code(400); exit('Ongeldig ontvangen jaar.');
        }
        $view = $_GET['weergave'] ?? 'lijst';
        if (!is_string($view) || !in_array($view, ['lijst', 'kanban'], true)) { http_response_code(400); exit('Ongeldige weergave.'); }
        $resultScope = $_GET['resultaten'] ?? 'werkvoorraad';
        if (!is_string($resultScope) || !in_array($resultScope,['werkvoorraad','alle'],true)) {
            http_response_code(400); exit('Ongeldige resultaatweergave.');
        }
        if ($resultScope === 'alle') $view = 'lijst';
        $ownerFilter = $_GET['eigenaar'] ?? '';
        $ownerFilterActive = array_key_exists('eigenaar', $_GET) && $ownerFilter !== 'alle';
        if (!is_string($ownerFilter) || strlen($ownerFilter) > 128 || ($ownerFilter !== '' && !preg_match('/^[a-zA-Z0-9_.@-]+$/D', $ownerFilter))) { http_response_code(400); exit('Ongeldige eigenaar.'); }
        $ownerQuery = $db->prepare("SELECT COALESCE(NULLIF(owner_operator_id,''),'') AS owner, COUNT(*) AS total FROM office_crm_leads WHERE (?='alle' OR (status='active' AND converted_opportunity_id IS NULL)) AND (".$leadScope.") GROUP BY owner ORDER BY total DESC");
        $ownerQuery->execute([$resultScope]);
        $ownerStats = $ownerQuery->fetchAll(PDO::FETCH_ASSOC);
        $sourceStats = $db->query("SELECT s.code,s.label,s.active AS source_active,COUNT(l.id) AS total,
            COALESCE(SUM(CASE WHEN l.converted_opportunity_id IS NOT NULL THEN 1 ELSE 0 END),0) AS converted
            FROM office_crm_lead_sources s LEFT JOIN office_crm_leads l ON l.source_id=s.id AND l.stage<>'junk' AND (".$leadScope.")
            GROUP BY s.id,s.code,s.label,s.active ORDER BY total DESC,s.label ASC")->fetchAll(PDO::FETCH_ASSOC);
        $stageQuery = $db->prepare("SELECT stage,COUNT(*) AS total FROM office_crm_leads WHERE (?='alle' OR (status='active' AND converted_opportunity_id IS NULL)) AND (".$leadScope.") GROUP BY stage");
        $stageQuery->execute([$resultScope]);
        $counts = $stageQuery->fetchAll(PDO::FETCH_KEY_PAIR);
        $convertedCount = (int)$db->query("SELECT COUNT(*) FROM office_crm_leads WHERE converted_opportunity_id IS NOT NULL AND stage<>'junk' AND (".$leadScope.")")->fetchColumn();
        require_once dirname(__DIR__).'/src/Crm/OfficeCrmLeadConversionReport.php';
        $conversionYear=(int)gmdate('Y');
        $conversion=\Brebo\Office\Crm\OfficeCrmLeadConversionReport::forReceivedYear(
            $db,$conversionYear,
            $base === '/office-test' ? $crmActor : null
        );
        $exactCampaign = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'CAST(l.campaign AS BINARY) = CAST(? AS BINARY)'
            : 'CAST(l.campaign AS BLOB) = CAST(? AS BLOB)';
        $stmt = $db->prepare("SELECT l.id,l.title,l.stage,l.status,l.converted_opportunity_id,l.received_at,l.source_detail,l.campaign,l.owner_operator_id,
            COALESCE(s.label,'Onbekende bron') AS source_name,s.code AS source_code,r.display_name AS relation_name
            FROM office_crm_leads l LEFT JOIN office_crm_lead_sources s ON s.id=l.source_id
            LEFT JOIN office_crm_relations r ON r.id=l.relation_id
            WHERE (? = 'alle' OR (l.status='active' AND l.converted_opportunity_id IS NULL))
            AND (".$leadScope.")
            AND (? = '' OR l.stage = ?)
            AND (? = '' OR s.code = ?)
            AND (? = 'all' OR ".$exactCampaign.")
            AND (? = '' OR (l.received_at >= ? AND l.received_at < ?))
            AND (? = '' OR COALESCE(l.owner_operator_id,'') = ?)
            ORDER BY l.received_at DESC,l.id DESC LIMIT 500");
        $stmt->execute([$resultScope,$stageFilter,$stageFilter,$sourceFilter,$sourceFilter,$campaignFilter === '' ? 'all' : 'filtered',$campaignFilter,
            $yearFilter,$yearFilter === '' ? '' : $yearFilter.'-01-01',
            $yearFilter === '' ? '' : sprintf('%04d-01-01',(int)$yearFilter+1),$ownerFilterActive ? '1' : '',$ownerFilter]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    http_response_code(503); exit('Aanvragen tijdelijk niet beschikbaar.');
}
if (session_status()!==PHP_SESSION_ACTIVE) {
    session_name('BREBO_CRM_LEAD_BOARD');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/crm','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    session_start();
}
if (!isset($_SESSION['crm_lead_board_csrf'])) $_SESSION['crm_lead_board_csrf']=bin2hex(random_bytes(32));
$h = static fn(mixed $value): string => htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
header('Content-Type: text/html; charset=utf-8');
$leadDetail=isset($item);
$leadDocumentsRequested=$leadDetail && $base==='/office-test' && ($_GET['tab']??null)==='documenten';
$leadSourceCss='';
if ($leadDetail && $base==='/office-test') {
    require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingLayout.php';
    $leadSourceCss='<link rel="stylesheet" href="'.$h($base.\Brebo\Office\Marketing\OfficeMarketingLayout::assetPath('office-marketing.css')).'">';
}
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Aanvragen · BREBO Office</title>'.($leadDetail?'<link rel="stylesheet" href="'.$h($base).'/assets/office-forms.css">':'<link rel="stylesheet" href="'.$h($base).'/crm/aanvragen/stijl.css"><link rel="stylesheet" href="'.$h($base).'/crm/board.css">').$leadSourceCss.'</head><body'.($leadDetail?' class="office-lead-detail"':'').'><main>'.($leadDetail?'<header class="office-dossier-head"><a href="'.$h($base).'/crm/aanvragen">← Leads</a>':'').'<p><a href="'.$h($base).'/crm/verkoopkansen">Deals</a> · <a href="'.$h($base).'/crm/relaties">Relaties</a></p>';
if (\Brebo\Office\Marketing\OfficeMarketingAvailability::enabled()) {
    $marketingFilters = [];
    if (isset($item)) {
        if (is_string($item['source_code']) && $item['source_code'] !== '') $marketingFilters['bron'] = $item['source_code'];
        if (($item['campaign'] ?? '') !== '') $marketingFilters['campagne'] = $item['campaign'];
        $receivedYear = substr((string)$item['received_at'],0,4);
        if (ctype_digit($receivedYear) && (int)$receivedYear >= 1900 && (int)$receivedYear <= 9998) $marketingFilters['jaar'] = $receivedYear;
    } else {
        if ($sourceFilter !== '') $marketingFilters['bron'] = $sourceFilter;
        if ($campaignFilter !== '') $marketingFilters['campagne'] = $campaignFilter;
        if ($yearFilter !== '') $marketingFilters['jaar'] = $yearFilter;
    }
    $marketingUrl = $base.'/marketing'.($marketingFilters === [] ? '' : '?'.http_build_query($marketingFilters,'','&',PHP_QUERY_RFC3986));
    echo '<p><a href="'.$h($marketingUrl).'">← Marketingresultaten</a></p>';
}
if (isset($item)) {
    require_once dirname(__DIR__).'/src/Intake/OfficePhaseChevronView.php';
    $leadStage=(string)$item['stage'];
    $leadSteps=\Brebo\Office\Intake\OfficePhaseChevronView::leadSteps($leadStage);
    $leadStatus=['active'=>'Actief','archived'=>'Gearchiveerd','converted'=>'Omgezet'][$item['status']]??$item['status'];
    echo '<h1>'.$h($item['title']).'</h1><p class="office-dossier-meta">Lead #'.(int)$item['id'].' · '.$h($leadStatus).'</p>';
    echo \Brebo\Office\Intake\OfficePhaseChevronView::render($leadSteps,$leadStage,'Leadfasen');
    echo '<div class="office-dossier-actions">';
    {
        require_once dirname(__DIR__).'/src/Crm/OfficeCrmStageHistoryView.php';
        require_once dirname(__DIR__).'/src/Crm/OfficeCrmFunnel.php';
        try { echo \Brebo\Office\Crm\OfficeCrmStageHistoryView::render($db,(int)$item['id'],true); }
        catch (Throwable $e) { echo '<p>Fasehistorie tijdelijk niet beschikbaar.</p>'; }
    }
    if (getenv('OFFICE_CRM_LEADS_WRITE_ENABLED')==='enabled' && $item['status']==='active' && $item['converted_opportunity_id']===null) echo '<p><a href="'.$h($base).'/crm/aanvragen/bewerken?id='.(int)$item['id'].'">Bewerken</a></p>';
    if (getenv('OFFICE_CRM_LEADS_WRITE_ENABLED')==='enabled' && $item['converted_opportunity_id']===null && in_array($item['status'],['active','archived'],true)) {
        $statusAction=$item['status']==='active'?'archive':'restore';
        echo '<p><a href="'.$h($base).'/crm/aanvragen/status?id='.(int)$item['id'].'&amp;action='.$statusAction.'">'.($statusAction==='archive'?'Archiveren':'Herstellen').'</a></p>';
    }
    $qualificationReady=true;
    if ($base==='/office-test' && getenv('OFFICE_TEST_FR201_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_TEST_FR201_WRITE_ENABLED')==='enabled' && getenv('OFFICE_TEST_FR201_READINESS_ENABLED')==='enabled') {
        $qualificationReady=false;
        if ($operator->canEditCrm && (string)$item['owner_operator_id']===(string)$operator->operatorId && $item['status']==='active') {
            try {
                require_once dirname(__DIR__).'/src/Process/OfficeLeadQualificationReview.php';
                require_once dirname(__DIR__).'/src/Process/OfficeFr201Repository.php';
                $qualificationReady=\Brebo\Office\Process\OfficeLeadQualificationReview::validDecision((new \Brebo\Office\Process\OfficeFr201Repository($db))->load((int)$item['id'])['data'],\Brebo\Office\Process\OfficeLeadQualificationReview::relation($db,(int)$item['id']),(int)$operator->operatorId,\Brebo\Office\Process\OfficeLeadQualificationReview::leadFingerprint($db,(int)$item['id']));
            } catch (Throwable $e) { $qualificationReady=false; }
        }
    }
    if ($item['converted_opportunity_id']) echo '<p>Omgezet naar <a href="'.$h($base).'/crm/verkoopkansen/fase?id='.(int)$item['converted_opportunity_id'].'">deal #'.(int)$item['converted_opportunity_id'].'</a></p>';
    elseif ($item['stage']==='qualified' && $item['status']==='active' && !empty($item['relation_name']) && $qualificationReady) echo '<form method="post" action="'.$h($base).'/crm/aanvragen/detail?id='.(int)$item['id'].'"><input type="hidden" name="csrf_token" value="'.$h($_SESSION['crm_lead_board_csrf']).'"><input type="hidden" name="lead_id" value="'.(int)$item['id'].'"><button type="submit" name="lead_action" value="convert">Omzetten naar Deal</button></form>';
    elseif ($item['stage']==='qualified' && !$qualificationReady) echo '<p><a href="'.$h($base).'/crm/aanvragen/detail?id='.(int)$item['id'].'&amp;tab=kwalificatie">Leg eerst het actuele kwalificatiebesluit vast</a></p>';
    elseif ($item['stage']==='qualified') echo '<p>Koppel eerst een bestaande CRM-relatie voordat deze lead naar een deal kan.</p>';
    echo '</div>';
    $leadPanels=[];
    ob_start();
    if ($base==='/office-test' && getenv('OFFICE_CRM_LEAD_BUILDINGS_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_CRM_LEADS_WRITE_ENABLED')==='enabled' && (string)$item['owner_operator_id']===(string)$operator->operatorId && $item['status']==='active' && $item['converted_opportunity_id']===null) {
        $p=$db->prepare('SELECT can_edit_crm FROM office_operator_accounts WHERE id=? AND active=1');
        $p->execute([$operator->operatorId]);
        if ((int)$p->fetchColumn()===1) {
            $q=$db->prepare('SELECT building_id FROM office_crm_lead_buildings WHERE lead_id=? ORDER BY building_id');
            $q->execute([$item['id']]);$linked=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
            $q=$db->prepare("SELECT b.id,b.building_name FROM office_buildings b WHERE b.active=1 AND (EXISTS (SELECT 1 FROM office_building_register_grants g WHERE g.building_id=b.id AND g.operator_id=?) OR EXISTS (SELECT 1 FROM office_project_buildings pb JOIN office_project_memberships m ON m.project_id=pb.project_id WHERE pb.building_id=b.id AND m.operator_id=? AND m.permission IN ('read','manage'))) ORDER BY b.building_name,b.id");
            $q->execute([$operator->operatorId,$operator->operatorId]);$choices=$q->fetchAll(PDO::FETCH_ASSOC);
            $missing=array_diff($linked,array_map('intval',array_column($choices,'id')));
            echo '<section class="office-dossier-panel"><h2>Gebouwen</h2>';
            if ($missing!==[]) echo '<p>Niet alle gekoppelde gebouwen zijn toegankelijk. Wijzigen is geblokkeerd.</p>';
            else {
                echo '<form class="office-dossier-form" method="post" action="'.$h($base).'/crm/aanvragen/detail?id='.(int)$item['id'].'&amp;tab=gebouwen"><input type="hidden" name="csrf_token" value="'.$h($_SESSION['crm_lead_board_csrf']).'"><input type="hidden" name="lead_id" value="'.(int)$item['id'].'"><input type="hidden" name="building_revision" value="'.hash('sha256',implode(',',$linked)).'"><fieldset class="office-building-choices"><legend>Bestaande gebouwen</legend><p>Kies de gebouwen die bij deze aanvraag horen.</p><div class="office-building-choice-list">';
                foreach ($choices as $b) echo '<label><input type="checkbox" name="building_ids[]" value="'.(int)$b['id'].'"'.(in_array((int)$b['id'],$linked,true)?' checked':'').'>'.$h($b['building_name']).'</label>';
                if ($choices===[]) echo '<p>Geen toegankelijke gebouwen gevonden.</p>';
                echo '</div></fieldset><button type="submit" name="building_action" value="replace_links">Gebouwkoppelingen opslaan</button></form>';
                if (getenv('OFFICE_BUILDING_CREATE_ENABLED')==='enabled') {
                    echo '<details class="office-dossier-optional"'.(isset($pdokForm)||!empty($pdokNotice)?' open':'').'><summary>Nieuw gebouw toevoegen</summary>';
                    if (!empty($pdokNotice)) echo '<p role="status">'.$h($pdokNotice).'</p>';
                    require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateForm.php';
                    echo '<form class="office-dossier-form" method="post" action="'.$h($base).'/crm/aanvragen/detail?id='.(int)$item['id'].'&amp;tab=gebouwen"><input type="hidden" name="csrf_token" value="'.$h($_SESSION['crm_lead_board_csrf']).'"><input type="hidden" name="lead_id" value="'.(int)$item['id'].'"><input type="hidden" name="building_revision" value="'.hash('sha256',implode(',',$linked)).'">'.\Brebo\Office\Buildings\OfficeBuildingCreateForm::render($pdokForm??[]).'</form></details>';
                }
            }
            echo '</section>';
        }
    }
    $leadPanels['gebouwen']=ob_get_clean();
    ob_start();
    echo '<div class="office-dossier-grid"><section class="office-dossier-panel"><h2>Klantgegevens</h2><dl class="office-dossier-facts"><dt>Relatie</dt><dd>'.$h($item['relation_name']).'</dd><dt>Contactpersoon</dt><dd>'.$h($item['contact_name']).'</dd><dt>E-mail</dt><dd>'.$h($item['contact_email']).'</dd><dt>Leadverantwoordelijke</dt><dd>'.($item['owner_operator_id']?$h($operatorNames[(string)$item['owner_operator_id']]??'Gebruiker #'.$item['owner_operator_id']):'Niet toegewezen').'</dd></dl></section>';
    echo '<section class="office-dossier-panel"><h2>Herkomst en status</h2><dl class="office-dossier-facts"><dt>Bron</dt><dd>'.$h($item['source_name']).' '.$h($item['source_detail']).'</dd><dt>Campagne</dt><dd>'.$h($item['campaign']).'</dd><dt>Fase</dt><dd>'.$h($leadSteps[$leadStage]??$leadStage).'</dd><dt>Status</dt><dd>'.$h($leadStatus).'</dd><dt>Ontvangen</dt><dd>'.$h($item['received_at']).'</dd></dl></section>';
    echo '<section class="office-dossier-panel office-dossier-wide"><h2>Klantvraag</h2><p class="office-dossier-description">'.$h($item['description']).'</p></section></div>';
    if (\Brebo\Office\Marketing\OfficeMarketingAvailability::intakeAttributionReady()) {
        echo '<section class="office-dossier-panel" aria-label="Gecontroleerde intakeherkomst"><h2>Gecontroleerde intakeherkomst</h2>';
        try {
            require_once dirname(__DIR__).'/src/Crm/OfficeIntakeLeadAttribution.php';
            $intakeOrigins = (new \Brebo\Office\Crm\OfficeIntakeLeadAttribution($db))->forLead((int)$item['id']);
            if ($intakeOrigins === []) echo '<p>Nog geen gecontroleerde bronaanvraag gekoppeld.</p>';
            foreach ($intakeOrigins as $origin) {
                echo '<article><h3>Intake #'.$origin['intake_id'].'</h3><dl><dt>Bron</dt><dd>'.$h($origin['source']).' · '.$h($origin['source_request_id']).'</dd>';
                if ($origin['campaign_id'] !== null) echo '<dt>Campagnenummer</dt><dd>'.$origin['campaign_id'].'</dd>';
                if ($origin['campaign_source_code'] !== null) echo '<dt>Campagnebroncode</dt><dd>'.$h($origin['campaign_source_code']).'</dd>';
                if ($origin['first_touch_channel'] !== null) echo '<dt>Eerste contactkanaal</dt><dd>'.$h($origin['first_touch_channel']).'</dd>';
                echo '<dt>Koppeling gecontroleerd op</dt><dd>'.$h($origin['verified_at']).'</dd></dl>';
                if ($origin['campaign_id'] === null && $origin['campaign_source_code'] === null && $origin['first_touch_channel'] === null) echo '<p>Bij deze bronaanvraag zijn geen campagnegegevens ontvangen.</p>';
                echo '</article>';
            }
        } catch (Throwable $e) {
            echo '<p>Intakeherkomst tijdelijk niet beschikbaar.</p>';
        }
        if (\Brebo\Office\Marketing\OfficeMarketingAvailability::intakeLinkReady() && $operator->canEditCrm
            && $item['status'] === 'active' && $item['converted_opportunity_id'] === null) {
            echo '<p><a href="'.$h($base).'/crm/aanvragen/intake-koppelen?lead_id='.(int)$item['id'].'">Bronaanvraag koppelen</a></p>';
        }
        echo '</section>';
    }
    $leadPanels['overzicht']=ob_get_clean();
    ob_start();
    // FR-201 qualification readiness: read-only, feature-gated, no duplicate CRM writes.
    if ($base === '/office-test' && getenv('OFFICE_TEST_FR201_READINESS_ENABLED') === 'enabled') {
        try {
            require_once dirname(__DIR__).'/src/Process/OfficeFr201LeadReadiness.php';
            $fr201Supplement = [];
            if (getenv('OFFICE_TEST_FR201_SCHEMA_VERIFIED') === 'enabled') {
                require_once dirname(__DIR__).'/src/Process/OfficeFr201Repository.php';
                $fr201Supplement = (new \Brebo\Office\Process\OfficeFr201Repository($db))->load((int)$item['id'])['data'];
            }
            $readiness = \Brebo\Office\Process\OfficeFr201LeadReadiness::assess([
                'source_label' => $item['source_name'] ?? '',
                'source_detail' => $item['source_detail'] ?? '',
                'contact_name' => $item['contact_name'] ?? '',
                'contact_email' => $item['contact_email'] ?? '',
                'description' => $item['description'] ?? '',
                'relation_id' => $item['relation_id'] ?? '',
                'owner_user_id' => $item['owner_operator_id'] ?? '',
                'received_at' => $item['received_at'] ?? '',
            ], $fr201Supplement);
            echo '<section class="office-dossier-panel" aria-label="FR-201 intakecontrole"><h2>FR-201 · Intakecontrole (v1.0)</h2>';
            if ($readiness['complete']) echo '<p>Alle verplichte intakevelden zijn geregistreerd.</p>';
            else {
                echo '<details class="office-dossier-optional"><summary>'.count($readiness['missing']).' ontbrekende intakegegevens</summary><p>Technische uitwerking mag in de Deal plaatsvinden; dit overzicht is geen kwalificatieblokkade.</p><ul>';
                require_once dirname(__DIR__).'/src/Process/OfficeFr201Intake.php';
                $fields = \Brebo\Office\Process\OfficeFr201Intake::fields();
                foreach ($readiness['missing'] as $field) {
                    echo '<li>'.$h($fields[$field]['label'] ?? $field).'</li>';
                }
                echo '</ul><p>Aanvullen en vrijgeven voor overdracht gebeurt pas na bevoegde controle.</p></details>';
            }
            echo '</section>';
        } catch (Throwable $ignored) {
            // Missing optional component never exposes internal errors or bypasses access.
        }
    }
    if ($base === '/office-test' && getenv('OFFICE_TEST_FR201_SCHEMA_VERIFIED') === 'enabled') {
        try {
            require_once dirname(__DIR__).'/src/Process/OfficeFr201Repository.php';
            require_once dirname(__DIR__).'/src/Process/OfficeFr201FormView.php';
            $fr201 = (new \Brebo\Office\Process\OfficeFr201Repository($db))->load((int)$item['id']);
            $fr201CanEdit = $operator->canEditCrm && getenv('OFFICE_CRM_LEADS_WRITE_ENABLED')==='enabled' && getenv('OFFICE_TEST_FR201_WRITE_ENABLED') === 'enabled'
                && getenv('OFFICE_TEST_FR201_READINESS_ENABLED') === 'enabled'
                && $item['status'] === 'active' && !$item['converted_opportunity_id']
                && is_scalar($item['owner_operator_id']) && (string)$item['owner_operator_id'] !== ''
                && hash_equals((string)$item['owner_operator_id'], (string)$operator->operatorId);
            require_once dirname(__DIR__).'/src/Process/OfficeLeadQualificationReview.php';
            $context=[];
            if (($_GET['tab']??null)==='kwalificatie') {
                $context=['lead'=>$item,'relation'=>\Brebo\Office\Process\OfficeLeadQualificationReview::relation($db,(int)$item['id'])];
                try {$context['estimate']=\Brebo\Office\Process\OfficeLeadQualificationReview::estimate($db,$fr201['data'],(int)$operator->operatorId);}
                catch (Throwable $e) {$context['estimate']=['count'=>0,'reason'=>'Historische bronnen tijdelijk niet beschikbaar.'];}
                $q=$db->prepare('SELECT revision,actor_operator_id,reason,data_json FROM office_crm_lead_fr201_events WHERE lead_id=? ORDER BY revision DESC LIMIT 20');
                $q->execute([(int)$item['id']]);$context['history']=$q->fetchAll(PDO::FETCH_ASSOC);
            }
            echo \Brebo\Office\Process\OfficeFr201FormView::render(
                (int)$item['id'], $fr201['data'], $fr201['revision'],
                $base.'/crm/aanvragen/detail?id='.(int)$item['id'].'&tab=kwalificatie',
                (string)$_SESSION['crm_lead_board_csrf'], $fr201CanEdit, $context
            );
        } catch (Throwable $ignored) {
            echo '<p>Kwalificatie tijdelijk niet beschikbaar.</p>';
        }
    }
    $leadPanels['kwalificatie']=ob_get_clean();
    ob_start();
    // Read-only linked messages: require both lead and message ACL checks.
    if ($base === '/office-test' && getenv('OFFICE_TEST_MAIL_CONTEXT_LINKS_ENABLED') === 'enabled') {
        try {
            require_once dirname(__DIR__) . '/src/Mail/OfficeMailContextLinksRepository.php';
            require_once dirname(__DIR__) . '/src/Mail/OfficeMailContextAccess.php';
            $mailAccess = new \Brebo\Office\Mail\OfficeMailContextAccess($db);
            $mailLinks = new \Brebo\Office\Mail\OfficeMailContextLinksRepository($db);
            $ids = $mailLinks->forEntity('leads', (int)$item['id'], (string)$operator->operatorId,
                [$mailAccess, 'canAccessEntity'], [$mailAccess, 'canReadMessage']);
            $mailRows = [];
            if ($ids) {
                $sql = 'SELECT id,subject,sender,received_at FROM office_mail_messages WHERE id IN ('
                    . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY received_at DESC LIMIT 100';
                $stmt = $db->prepare($sql);
                $stmt->execute($ids);
                $mailRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
            echo '<section class="office-dossier-panel" aria-label="Gerelateerde e-mails"><h2>Gerelateerde e-mails</h2>';
            if (!$mailRows) echo '<p>Geen toegankelijke gekoppelde e-mails.</p>';
            else {
                echo '<ul>';
                foreach ($mailRows as $mailRow) echo '<li><strong>'.$h($mailRow['subject'] ?? '').'</strong> — '.$h($mailRow['sender'] ?? '').' ('.$h($mailRow['received_at'] ?? '').')</li>';
                echo '</ul>';
            }
            echo '</section>';
        } catch (Throwable $ignored) {
            // Fail closed: unavailable mail data must never break lead details.
        }
    }
    $leadPanels['communicatie']=ob_get_clean();
    // The document tab is available in every native test lead, even when
    // no verified 12Build association exists. It reads documents only when selected.
    if ($base==='/office-test') {
        $leadPanels['documenten']='<section class="office-dossier-panel"><h2>Documenten</h2></section>';
        if ($leadDocumentsRequested) {
            require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingAccess.php';
            require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingTwelveBuildSyncProjection.php';
            require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingTwelveBuildDetails.php';
            require_once dirname(__DIR__).'/src/Crm/OfficeCrmLeadSourceDocuments.php';
            $sourceDocuments=new \Brebo\Office\Crm\OfficeCrmLeadSourceDocuments($db);
            $leadPanels['documenten']=\Brebo\Office\Crm\OfficeCrmLeadSourceDocuments::render(
                $sourceDocuments->snapshot((int)$item['id'],(string)$operator->operatorId));
        }
    }
    $leadTabs=['overzicht'=>'Overzicht','gebouwen'=>'Gebouwen','kwalificatie'=>'Kwalificatie','documenten'=>'Documenten','communicatie'=>'Communicatie'];
    $leadTabs=array_filter($leadTabs,static fn(string $label,string $key):bool=>trim($leadPanels[$key]??'')!=='',ARRAY_FILTER_USE_BOTH);
    $requestedTab=$_GET['tab']??'overzicht';
    $leadTab=is_string($requestedTab)&&isset($leadTabs[$requestedTab])?$requestedTab:'overzicht';
    if ($base==='/office-test' && $leadTab==='overzicht') {
        require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingAccess.php';
        require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingTwelveBuildSyncProjection.php';
        require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingTwelveBuildDetails.php';
        require_once dirname(__DIR__).'/src/Crm/OfficeCrmLeadSourceDocuments.php';
        $sourceContext=new \Brebo\Office\Crm\OfficeCrmLeadSourceDocuments($db);
        $leadPanels['overzicht'].=\Brebo\Office\Crm\OfficeCrmLeadSourceDocuments::renderOverview(
            $sourceContext->snapshot((int)$item['id'],(string)$operator->operatorId),
            strcasecmp((string)$item['source_detail'],'12Build')===0);
    }
    echo '<nav class="tabs office-dossier-tabs" aria-label="Leadwerkruimte">';
    foreach ($leadTabs as $key=>$label) echo '<a href="'.$h($base.'/crm/aanvragen/detail?id='.(int)$item['id'].'&tab='.$key).'"'.($key===$leadTab?' aria-current="page" class="active"':'').'>'.$h($label).'</a>';
    echo '</nav></header><div class="office-dossier-workspace">'.$leadPanels[$leadTab].'</div>';
} else {
    $prefill = [];
    foreach ($sourceStats as $source) {
        if ($sourceFilter === $source['code'] && (int)$source['source_active'] === 1) $prefill['bron'] = $sourceFilter;
    }
    if ($campaignFilter !== '') $prefill['campagne'] = $campaignFilter;
    $newLeadUrl = $base.'/crm/aanvragen/nieuw'.($prefill === [] ? '' : '?'.http_build_query($prefill,'','&',PHP_QUERY_RFC3986));
    echo '<h1>Aanvragen · Leads</h1><p>'.($resultScope === 'alle' ? 'Alle ontvangen leads en hun huidige resultaat, inclusief omgezette en gearchiveerde leads.' : 'Alleen actieve, nog niet omgezette leads. Bestaande klanten horen bij Deals.').'</p>';
    if ($resultScope !== 'alle') echo '<p><a href="'.$h($newLeadUrl).'">+ Nieuwe lead</a></p>';
    echo '<div class="lead-worklist">';
    $stages = ['new'=>'Nieuw','contacted'=>'In behandeling','onhold'=>'Onhold','qualified'=>'Gekwalificeerd','rejected'=>'Afgewezen','junk'=>'Junk','accepted'=>'Geaccepteerd (historisch)'];
    if ($resultScope === 'alle') $stages['converted'] = 'Omgezet naar deal';
    foreach (array_keys($counts) as $stageCode) {
        if (!isset($stages[$stageCode])) $stages[$stageCode] = ucfirst(str_replace('_',' ',(string)$stageCode));
    }
    $filters = [];
    if ($stageFilter !== '') $filters['fase'] = $stageFilter;
    if ($sourceFilter !== '') $filters['bron'] = $sourceFilter;
    if ($campaignFilter !== '') $filters['campagne'] = $campaignFilter;
    if ($yearFilter !== '') $filters['jaar'] = $yearFilter;
    if ($ownerFilterActive) $filters['eigenaar'] = $ownerFilter;
    if ($resultScope === 'alle') $filters['resultaten'] = 'alle';
    $listUrl = $base.'/crm/aanvragen?'.http_build_query(array_merge($filters,['weergave'=>'lijst']));
    $boardUrl = $base.'/crm/aanvragen?'.http_build_query(array_merge($filters,['weergave'=>'kanban']));
    $clearListUrl = $base.'/crm/aanvragen?'.http_build_query(['weergave'=>$view]+($resultScope === 'alle' ? ['resultaten'=>'alle'] : []));
    echo '<form method="get" class="crm-board-toolbar" aria-label="Leadfilters"><label>Resultaten <select name="resultaten"><option value="werkvoorraad"'.($resultScope === 'werkvoorraad' ? ' selected' : '').'>Werkvoorraad</option><option value="alle"'.($resultScope === 'alle' ? ' selected' : '').'>Alle resultaten, inclusief deals en archief</option></select></label><label>Fase <select name="fase"><option value="">Alle fasen</option>'; foreach ($stages as $code=>$label) echo '<option value="'.$h($code).'"'.($stageFilter===$code?' selected':'').'>'.$h($label).'</option>'; echo '</select></label><label>Bron <select name="bron"><option value="">Alle bronnen</option>'; foreach ($sourceStats as $source) echo '<option value="'.$h($source['code']).'"'.($sourceFilter===$source['code']?' selected':'').'>'.$h($source['label']).'</option>'; echo '</select></label><label>Campagne <input name="campagne" maxlength="255" value="'.$h($campaignFilter).'" placeholder="Exacte campagnenaam"></label><label>Ontvangen jaar <input type="number" name="jaar" min="1900" max="9998" value="'.$h($yearFilter).'" placeholder="Alle jaren"></label><label>Eigenaar <select name="eigenaar"><option value="alle"'.(!$ownerFilterActive?' selected':'').'>Alle eigenaren</option>'; foreach ($ownerStats as $owner) { $oid=(string)$owner['owner']; echo '<option value="'.$h($oid).'"'.($ownerFilterActive&&$ownerFilter===$oid?' selected':'').'>'.$h($oid===''?'Niet toegewezen':($operatorNames[$oid]??$oid)).'</option>'; } echo '</select></label><input type="hidden" name="weergave" value="'.$h($view).'"><button type="submit">Filter toepassen</button><a href="'.$h($clearListUrl).'">Wis filters</a></form>';
    echo '<nav aria-label="Weergave"><a href="'.$h($listUrl).'"'.($view==='lijst'?' aria-current="page"':'').'>Lijst</a>';
    if ($resultScope !== 'alle') echo ' · <a href="'.$h($boardUrl).'"'.($view==='kanban'?' aria-current="page"':'').'>Kanban</a>';
    echo '</nav>';
    if ($items === []) {
        echo '<p>'.($resultScope === 'alle' ? 'Geen leads of resultaten gevonden.' : 'Geen actieve leads gevonden.').'</p>';
    } elseif ($view === 'kanban') {
        echo '<div class="lead-kanban crm-board-columns" id="lead-board" data-csrf="'.$h($_SESSION['crm_lead_board_csrf']).'">';
        foreach ($stages as $stageCode => $stageLabel) {
            echo '<section data-stage="'.$h($stageCode).'"><h3>'.$h($stageLabel).' · '.count(array_filter($items,static fn(array $row): bool => $row['stage'] === $stageCode)).'</h3>';
            foreach ($items as $row) {
                if ($row['stage'] !== $stageCode) continue;
                echo '<article class="lead-kanban-card" draggable="true" data-lead-id="'.(int)$row['id'].'" data-stage="'.$h($row['stage']).'"><a href="'.$h($base).'/crm/aanvragen/detail?id='.(int)$row['id'].'"><strong>'.$h($row['title']).'</strong></a><p>'.$h($row['relation_name']).'</p><small>'.$h($row['source_name']).' · '.($row['owner_operator_id'] ? $h($row['owner_operator_id']) : 'Niet toegewezen').'</small><div class="lead-move-actions"><label>Verplaats naar <select class="lead-move-select" aria-label="Verplaats lead naar fase">'; foreach (['new'=>'Nieuw','contacted'=>'In behandeling','onhold'=>'Onhold','qualified'=>'Gekwalificeerd','rejected'=>'Afgewezen','junk'=>'Junk','accepted'=>'Geaccepteerd (historisch)'] as $moveCode=>$moveLabel) { if (in_array($moveCode, ['new'=>['contacted','onhold','rejected','junk'],'contacted'=>['new','qualified','onhold','rejected','junk'],'onhold'=>['new','contacted','qualified','rejected','junk'],'qualified'=>['contacted','onhold','rejected','junk'],'rejected'=>['contacted'],'junk'=>['new'],'accepted'=>['qualified']][$stageCode] ?? [], true)) echo '<option value="'.$h($moveCode).'">'.$h($moveLabel).'</option>'; } echo '</select></label><button type="button" class="lead-move-button">Verplaatsen</button></div></article>';
            }
            echo '</section>';
        }
        echo '</div>';
    } else {
        echo '<table><thead><tr><th>Aanvraag</th><th>Relatie</th><th>Bron</th><th>Campagne</th><th>Eigenaar</th><th>Fase</th><th>Ontvangen</th>'.($resultScope === 'alle' ? '<th>Resultaat</th>' : '').'</tr></thead><tbody>';
        foreach ($items as $row) {
            echo '<tr><td><a href="'.$h($base).'/crm/aanvragen/detail?id='.(int)$row['id'].'">'.$h($row['title']).'</a></td><td>'.$h($row['relation_name']).'</td><td>'.$h($row['source_name']).' '.$h($row['source_detail']).'</td><td>'.$h($row['campaign']).'</td><td>'.($row['owner_operator_id'] ? $h($row['owner_operator_id']) : 'Niet toegewezen').'</td><td>'.$h($stages[$row['stage']]??$row['stage']).'</td><td>'.$h($row['received_at']).'</td>';
            if ($resultScope === 'alle') {
                echo '<td>';
                if ($row['converted_opportunity_id'] !== null) echo '<a href="'.$h($base).'/crm/verkoopkansen/fase?id='.(int)$row['converted_opportunity_id'].'">Deal #'.(int)$row['converted_opportunity_id'].'</a>';
                else echo $h(['active'=>'Actief','archived'=>'Gearchiveerd','converted'=>'Omgezet'][$row['status']] ?? $row['status']);
                echo '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
    }
    echo '</div>';
}
if (isset($item) || $resultScope !== 'alle') echo '<p id="crm-board-feedback" role="status" aria-live="polite"></p><script src="'.$h($base).'/crm/aanvragen/board.js" defer></script>';
echo '</main></body></html>';

