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
                header('Location: '.$base.'/crm/verkoopkansen?created='.$dealId,true,303);exit;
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
                header('Location: '.$base.'/crm/aanvragen/detail?id='.$id,true,303);exit;
            }
        } else {
        $revision = filter_var($_POST['expected_revision'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
        $reason = $_POST['change_reason'] ?? null;
        $values = $_POST['fr201'] ?? null;
        if (($_POST['fr201_action'] ?? null) !== 'save_supplement'
            || !is_int($id) || !is_int($revision) || !is_string($reason)
            || !is_string($routeId) || !ctype_digit($routeId) || (string)$id !== $routeId
            || !is_array($values) || count($values) > 40) {
            http_response_code(400); exit('Ongeldige formuliergegevens.');
        }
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
                (int)$id, (string)$operator->operatorId, (int)$revision, $values, $reason
            );
        } catch (\InvalidArgumentException $e) {
            http_response_code(400); exit('Ongeldige aanvulling of wijzigingsreden.');
        } catch (\RuntimeException $e) {
            http_response_code(409); exit('De intake is gewijzigd. Ververs de pagina.');
        }
        $_SESSION['crm_lead_board_csrf'] = bin2hex(random_bytes(32));
        header('Location: '.$base.'/crm/aanvragen/detail?id='.(int)$id, true, 303);
        exit;
        }
    }
    if ($path === $base.'/crm/aanvragen/detail') {
        $rawId = $_GET['id'] ?? null;
        if (!is_string($rawId) || !ctype_digit($rawId) || strlen($rawId) > 18 || (int)$rawId < 1) {
            http_response_code(400); exit('Ongeldig aanvraagnummer.');
        }
        $stmt = $db->prepare("SELECT l.id,l.title,l.stage,l.status,l.description,l.source_detail,l.campaign,l.received_at,l.owner_operator_id,l.relation_id,l.contact_name,l.contact_email,l.converted_at,l.converted_opportunity_id,
            s.label AS source_name,r.display_name AS relation_name
            FROM office_crm_leads l JOIN office_crm_lead_sources s ON s.id=l.source_id
            LEFT JOIN office_crm_relations r ON r.id=l.relation_id WHERE l.id=? LIMIT 1");
        $stmt->execute([(int)$rawId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$item) { http_response_code(404); exit('Aanvraag niet gevonden.'); }
    } else {
        $stageFilter = $_GET['fase'] ?? '';
        if (!is_string($stageFilter) || strlen($stageFilter) > 32 || ($stageFilter !== '' && !preg_match('/^[a-z0-9_-]+$/D', $stageFilter))) { http_response_code(400); exit('Ongeldige fase.'); }
        $sourceFilter = $_GET['bron'] ?? '';
        if (!is_string($sourceFilter) || strlen($sourceFilter) > 64 || ($sourceFilter !== '' && !preg_match('/^[a-z0-9_-]+$/D', $sourceFilter))) { http_response_code(400); exit('Ongeldige bron.'); }
        $view = $_GET['weergave'] ?? 'lijst';
        if (!is_string($view) || !in_array($view, ['lijst', 'kanban'], true)) { http_response_code(400); exit('Ongeldige weergave.'); }
        $ownerFilter = $_GET['eigenaar'] ?? '';
        $ownerFilterActive = array_key_exists('eigenaar', $_GET);
        if (!is_string($ownerFilter) || strlen($ownerFilter) > 128 || ($ownerFilter !== '' && !preg_match('/^[a-zA-Z0-9_.@-]+$/D', $ownerFilter))) { http_response_code(400); exit('Ongeldige eigenaar.'); }
        $ownerStats = $db->query("SELECT COALESCE(NULLIF(owner_operator_id,''),'') AS owner, COUNT(*) AS total FROM office_crm_leads WHERE status='active' AND converted_opportunity_id IS NULL GROUP BY owner ORDER BY total DESC")->fetchAll(PDO::FETCH_ASSOC);
        $sourceStats = $db->query("SELECT s.code,s.label,COUNT(l.id) AS total,
            COALESCE(SUM(CASE WHEN l.converted_opportunity_id IS NOT NULL THEN 1 ELSE 0 END),0) AS converted
            FROM office_crm_lead_sources s LEFT JOIN office_crm_leads l ON l.source_id=s.id AND l.stage<>'junk'
            GROUP BY s.id,s.code,s.label ORDER BY total DESC,s.label ASC")->fetchAll(PDO::FETCH_ASSOC);
        $counts = $db->query("SELECT stage,COUNT(*) AS total FROM office_crm_leads WHERE status='active' AND converted_opportunity_id IS NULL GROUP BY stage")->fetchAll(PDO::FETCH_KEY_PAIR);
        $convertedCount = (int)$db->query("SELECT COUNT(*) FROM office_crm_leads WHERE converted_opportunity_id IS NOT NULL AND stage<>'junk'")->fetchColumn();
        require_once dirname(__DIR__).'/src/Crm/OfficeCrmLeadConversionReport.php';
        $conversionYear=(int)gmdate('Y');
        $conversion=\Brebo\Office\Crm\OfficeCrmLeadConversionReport::forReceivedYear($db,$conversionYear);
        $stmt = $db->prepare("SELECT l.id,l.title,l.stage,l.received_at,l.source_detail,l.campaign,l.owner_operator_id,
            s.label AS source_name,s.code AS source_code,r.display_name AS relation_name
            FROM office_crm_leads l JOIN office_crm_lead_sources s ON s.id=l.source_id
            LEFT JOIN office_crm_relations r ON r.id=l.relation_id
            WHERE l.status='active' AND l.converted_opportunity_id IS NULL
            AND (? = '' OR l.stage = ?)
            AND (? = '' OR s.code = ?)
            AND (? = 0 OR COALESCE(l.owner_operator_id,'') = ?)
            ORDER BY l.received_at DESC,l.id DESC LIMIT 500");
        $stmt->execute([$stageFilter,$stageFilter,$sourceFilter,$sourceFilter,$ownerFilterActive ? 1 : 0,$ownerFilter]);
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
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Aanvragen · BREBO Office</title><link rel="stylesheet" href="'.$h($base).'/crm/aanvragen/stijl.css"><link rel="stylesheet" href="'.$h($base).'/crm/board.css"></head><body><main><p><a href="'.$h($base).'/crm/verkoopkansen">Deals</a> · <a href="'.$h($base).'/crm/relaties">Relaties</a></p>';
if (isset($item)) {
    echo '<h1>'.$h($item['title']).'</h1>';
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
    if ($item['converted_opportunity_id']) echo '<p>Omgezet naar deal #'.(int)$item['converted_opportunity_id'].'</p>';
    elseif ($item['stage']==='qualified' && $item['status']==='active' && !empty($item['relation_name'])) echo '<form method="post" action="'.$h($base).'/crm/aanvragen/detail?id='.(int)$item['id'].'"><input type="hidden" name="csrf_token" value="'.$h($_SESSION['crm_lead_board_csrf']).'"><input type="hidden" name="lead_id" value="'.(int)$item['id'].'"><button type="submit" name="lead_action" value="convert">Omzetten naar Deal</button></form>';
    elseif ($item['stage']==='qualified') echo '<p>Koppel eerst een bestaande CRM-relatie voordat deze lead naar een deal kan.</p>';
    if ($base==='/office-test' && getenv('OFFICE_CRM_LEAD_BUILDINGS_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_CRM_LEADS_WRITE_ENABLED')==='enabled' && (string)$item['owner_operator_id']===(string)$operator->operatorId && $item['status']==='active' && $item['converted_opportunity_id']===null) {
        $p=$db->prepare('SELECT can_edit_crm FROM office_operator_accounts WHERE id=? AND active=1');
        $p->execute([$operator->operatorId]);
        if ((int)$p->fetchColumn()===1) {
            $q=$db->prepare('SELECT building_id FROM office_crm_lead_buildings WHERE lead_id=? ORDER BY building_id');
            $q->execute([$item['id']]);$linked=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
            $q=$db->prepare("SELECT b.id,b.building_name FROM office_buildings b WHERE b.active=1 AND (EXISTS (SELECT 1 FROM office_building_register_grants g WHERE g.building_id=b.id AND g.operator_id=?) OR EXISTS (SELECT 1 FROM office_project_buildings pb JOIN office_project_memberships m ON m.project_id=pb.project_id WHERE pb.building_id=b.id AND m.operator_id=? AND m.permission IN ('read','manage'))) ORDER BY b.building_name,b.id");
            $q->execute([$operator->operatorId,$operator->operatorId]);$choices=$q->fetchAll(PDO::FETCH_ASSOC);
            $missing=array_diff($linked,array_map('intval',array_column($choices,'id')));
            echo '<section><h2>Gebouwen</h2>';
            if ($missing!==[]) echo '<p>Niet alle gekoppelde gebouwen zijn toegankelijk. Wijzigen is geblokkeerd.</p>';
            else {
                echo '<form method="post" action="'.$h($base).'/crm/aanvragen/detail?id='.(int)$item['id'].'"><input type="hidden" name="csrf_token" value="'.$h($_SESSION['crm_lead_board_csrf']).'"><input type="hidden" name="lead_id" value="'.(int)$item['id'].'"><input type="hidden" name="building_revision" value="'.hash('sha256',implode(',',$linked)).'"><label>Gebouwen<select name="building_ids[]" multiple size="6">';
                foreach ($choices as $b) echo '<option value="'.(int)$b['id'].'"'.(in_array((int)$b['id'],$linked,true)?' selected':'').'>'.$h($b['building_name']).'</option>';
                echo '</select></label><button name="building_action" value="replace_links">Gebouwkoppelingen opslaan</button></form>';
                if (getenv('OFFICE_BUILDING_CREATE_ENABLED')==='enabled') {
                    if (!empty($pdokNotice)) echo '<p role="status">'.$h($pdokNotice).'</p>';
                    require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateForm.php';
                    echo '<form method="post" action="'.$h($base).'/crm/aanvragen/detail?id='.(int)$item['id'].'"><input type="hidden" name="csrf_token" value="'.$h($_SESSION['crm_lead_board_csrf']).'"><input type="hidden" name="lead_id" value="'.(int)$item['id'].'"><input type="hidden" name="building_revision" value="'.hash('sha256',implode(',',$linked)).'">'.\Brebo\Office\Buildings\OfficeBuildingCreateForm::render($pdokForm??[]).'</form>';
                }
            }
            echo '</section>';
        }
    }
    echo '<section><p><strong>Bron:</strong> '.$h($item['source_name']).' '.$h($item['source_detail']).'</p><p><strong>Campagne:</strong> '.$h($item['campaign']).'</p><p><strong>Relatie:</strong> '.$h($item['relation_name']).'</p><p><strong>Leadverantwoordelijke:</strong> '.($item['owner_operator_id'] ? $h($operatorNames[(string)$item['owner_operator_id']] ?? 'Gebruiker #'.$item['owner_operator_id']) : 'Niet toegewezen').'</p><p><strong>Contactpersoon:</strong> '.$h($item['contact_name']).'</p><p><strong>E-mail:</strong> '.$h($item['contact_email']).'</p><p><strong>Fase:</strong> '.$h($item['stage']).'</p><p><strong>Status:</strong> '.$h($item['status']).'</p><p><strong>Omschrijving:</strong> '.$h($item['description']).'</p><p><strong>Ontvangen:</strong> '.$h($item['received_at']).'</p></section>';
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
            echo '<section aria-label="FR-201 intakecontrole"><h2>FR-201 · Intakecontrole (v1.0)</h2>';
            if ($readiness['complete']) echo '<p>Alle verplichte intakevelden zijn geregistreerd.</p>';
            else {
                echo '<p>Deze lead is nog geen volledige intake. Ontbrekende onderdelen:</p><ul>';
                require_once dirname(__DIR__).'/src/Process/OfficeFr201Intake.php';
                $fields = \Brebo\Office\Process\OfficeFr201Intake::fields();
                foreach ($readiness['missing'] as $field) {
                    echo '<li>'.$h($fields[$field]['label'] ?? $field).'</li>';
                }
                echo '</ul><p>Aanvullen en vrijgeven voor overdracht gebeurt pas na bevoegde controle.</p>';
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
            $fr201CanEdit = getenv('OFFICE_TEST_FR201_WRITE_ENABLED') === 'enabled'
                && getenv('OFFICE_TEST_FR201_READINESS_ENABLED') === 'enabled'
                && $item['status'] === 'active' && !$item['converted_opportunity_id']
                && is_scalar($item['owner_operator_id']) && (string)$item['owner_operator_id'] !== ''
                && hash_equals((string)$item['owner_operator_id'], (string)$operator->operatorId);
            echo \Brebo\Office\Process\OfficeFr201FormView::render(
                (int)$item['id'], $fr201['data'], $fr201['revision'],
                $base.'/crm/aanvragen/detail?id='.(int)$item['id'],
                (string)$_SESSION['crm_lead_board_csrf'], $fr201CanEdit
            );
        } catch (Throwable $ignored) {
            // Fail closed when optional schema or view is unavailable.
        }
    }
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
            echo '<section aria-label="Gerelateerde e-mails"><h2>Gerelateerde e-mails</h2>';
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
} else {
    echo '<h1>Aanvragen · Leads</h1><p>Alleen actieve, nog niet omgezette leads. Bestaande klanten horen bij Deals.</p><p><a href="'.$h($base).'/crm/aanvragen/nieuw">+ Nieuwe lead</a></p><div class="leads-dashboard">';
    $stages = ['new'=>'Nieuw','contacted'=>'In behandeling','onhold'=>'Onhold','qualified'=>'Gekwalificeerd','rejected'=>'Afgewezen','junk'=>'Junk','accepted'=>'Geaccepteerd (historisch)'];
    foreach (array_keys($counts) as $stageCode) {
        if (!isset($stages[$stageCode])) $stages[$stageCode] = ucfirst(str_replace('_',' ',(string)$stageCode));
    }
    echo '<section aria-label="Leads trechter"><h2>Leadtrechter</h2><p>Fasen van breed naar smal; klik op een segment om leads in die fase te tonen.</p><div class="lead-funnel">';
    $funnelStages = array_intersect_key($stages, array_flip(['new','contacted','qualified']));
    $funnelWidths = [100, 86, 72, 58, 44];
    $previousCount = null;
    $stageIndex = 0;
    foreach ($funnelStages as $stageCode => $stageLabel) {
        $amount = (int)($counts[$stageCode] ?? 0);
        $topWidth = $funnelWidths[$stageIndex];
        $bottomWidth = $funnelWidths[$stageIndex + 1];
        $retention = 'Actuele fasevoorraad';
        $url = $base.'/crm/aanvragen?fase='.rawurlencode((string)$stageCode);
        $clip = 'polygon('.((100-$topWidth)/2).'% 0, '.((100+$topWidth)/2).'% 0, '.((100+$bottomWidth)/2).'% 100%, '.((100-$bottomWidth)/2).'% 100%)';
        echo '<a class="lead-funnel__step" href="'.$h($url).'"'.($stageFilter===$stageCode?' aria-current="true"':'').'><span><strong>'.$h($stageLabel).' · '.$amount.'</strong><small>'.$h($retention).'</small></span></a>';
        $previousCount = $amount;
        ++$stageIndex;
    }
    $convertedClip = 'polygon(28% 0,72% 0,65% 100%,35% 100%)';
    echo '<div class="lead-funnel__step lead-funnel__step--converted"><span><strong>Omgezet naar deal · '.$convertedCount.'</strong><small>Afgeronde conversies</small></span></div></div><p><a href="'.$h($base).'/crm/aanvragen">Alle open leads</a></p></section>';
    echo '<section aria-label="Leadconversie"><h2>Conversie · '.$conversionYear.'</h2><p>Ontvangen leads: '.$conversion['leads'].' · Omgezet: '.$conversion['converted'].' · Afgewezen: '.$conversion['rejected'].' · Conversie: '.($conversion['conversion_percent']===null?'—':number_format($conversion['conversion_percent'],2,',','.').'%').'</p><p>Ontvangstjaar, inclusief historische leads, exclusief Junk.</p></section>';
    $sourceTotal = array_sum(array_map(static fn(array $row): int => (int)$row['total'], $sourceStats));
    echo '<section aria-label="Leads per bron"><h2>KPI · Herkomstbronnen</h2><p>Totaal '.$sourceTotal.' geregistreerde leads, inclusief reeds omgezette en afgewezen leads, exclusief Junk. De grafiek toont het aandeel per bron; klik op een bron in de legenda om open leads te filteren.</p>';
    $sourceColors = ['#5b8def','#21b6a8','#f2b84b','#a78bfa','#f17e75','#57c5e5','#92bb64','#df86bf','#ed9955','#8395ab'];
    $pieStops = [];
    $pieOffset = 0.0;
    foreach ($sourceStats as $sourceIndex => $source) {
        $total = (int)$source['total'];
        if ($total < 1 || $sourceTotal < 1) continue;
        $nextOffset = $pieOffset + (100.0 * $total / $sourceTotal);
        $color = $sourceColors[$sourceIndex % count($sourceColors)];
        $pieStops[] = $color.' '.number_format($pieOffset, 4, '.', '').'% '.number_format($nextOffset, 4, '.', '').'%';
        $pieOffset = $nextOffset;
    }
    $pieBackground = $pieStops === [] ? '#47617c' : 'conic-gradient('.implode(', ', $pieStops).')';
    echo '<div class="lead-source-summary"><div class="lead-source-pie" role="img" aria-label="Verdeling van '.$sourceTotal.' leads over de herkomstbronnen" style="background:'.$h($pieBackground).'"><div class="lead-source-pie__center"><strong>'.$sourceTotal.'</strong><small>Leads totaal</small></div></div><div class="lead-source-legend">';
    foreach ($sourceStats as $sourceIndex => $source) {
        $total = (int)$source['total'];
        $converted = (int)$source['converted'];
        $share = $sourceTotal > 0 ? round(100 * $total / $sourceTotal, 1) : 0;
        $rate = $total > 0 ? round(100 * $converted / $total, 1) : 0;
        $url = $base.'/crm/aanvragen?bron='.rawurlencode((string)$source['code']);
        $color = $sourceColors[$sourceIndex % count($sourceColors)];
        echo '<a href="'.$h($url).'" class="lead-source-legend__item"'.($sourceFilter===$source['code']?' aria-current="true"':'').'><span class="lead-source-legend__swatch" style="background:'.$h($color).'"></span><span class="lead-source-legend__name">'.$h($source['label']).'</span><strong>'.$total.'</strong><small>'.$share.'% · '.$rate.'% conversie</small></a>';
    }
    echo '</div></div><p><a href="'.$h($base).'/crm/aanvragen">Alle bronnen tonen</a></p></section>';
    $filters = [];
    if ($stageFilter !== '') $filters['fase'] = $stageFilter;
    if ($sourceFilter !== '') $filters['bron'] = $sourceFilter;
    if ($ownerFilterActive) $filters['eigenaar'] = $ownerFilter;
    echo '<section aria-label="Leads per eigenaar"><h2>KPI · Leadverantwoordelijke</h2><div class="lead-owner-grid">';
    foreach ($ownerStats as $ownerRow) {
        $ownerId = (string)$ownerRow['owner'];
        $ownerName = $ownerId === '' ? 'Niet toegewezen' : ($operatorNames[$ownerId] ?? 'Gebruiker #'.$ownerId);
        $ownerUrl = $base.'/crm/aanvragen?'.http_build_query(array_merge($filters,['eigenaar'=>$ownerId,'weergave'=>$view]));
        echo '<a class="lead-owner-link" href="'.$h($ownerUrl).'">'.$h($ownerName).' · '.(int)$ownerRow['total'].'</a>';
    }
    echo '</div></section>';
    $listUrl = $base.'/crm/aanvragen?'.http_build_query(array_merge($filters,['weergave'=>'lijst']));
    $boardUrl = $base.'/crm/aanvragen?'.http_build_query(array_merge($filters,['weergave'=>'kanban']));
    echo '<form method="get" class="crm-board-toolbar" aria-label="Leadfilters"><label>Fase <select name="fase"><option value="">Alle fasen</option>'; foreach ($stages as $code=>$label) echo '<option value="'.$h($code).'"'.($stageFilter===$code?' selected':'').'>'.$h($label).'</option>'; echo '</select></label><label>Bron <select name="bron"><option value="">Alle bronnen</option>'; foreach ($sourceStats as $source) echo '<option value="'.$h($source['code']).'"'.($sourceFilter===$source['code']?' selected':'').'>'.$h($source['label']).'</option>'; echo '</select></label><label>Eigenaar <select name="eigenaar"><option value="">Alle eigenaren</option>'; foreach ($ownerStats as $owner) { $oid=(string)$owner['owner']; echo '<option value="'.$h($oid).'"'.($ownerFilterActive&&$ownerFilter===$oid?' selected':'').'>'.$h($oid===''?'Niet toegewezen':$oid).'</option>'; } echo '</select></label><input type="hidden" name="weergave" value="'.$h($view).'"><button type="submit">Filter toepassen</button><a href="'.$h($base).'/crm/aanvragen?weergave='.$h($view).'">Wis filters</a></form>';
    echo '<nav aria-label="Weergave"><a href="'.$h($listUrl).'"'.($view==='lijst'?' aria-current="page"':'').'>Lijst</a> · <a href="'.$h($boardUrl).'"'.($view==='kanban'?' aria-current="page"':'').'>Kanban</a></nav>';
    if ($items === []) {
        echo '<p>Geen actieve leads gevonden.</p>';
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
        echo '<table><thead><tr><th>Aanvraag</th><th>Relatie</th><th>Bron</th><th>Campagne</th><th>Eigenaar</th><th>Fase</th><th>Ontvangen</th></tr></thead><tbody>';
        foreach ($items as $row) {
            echo '<tr><td><a href="'.$h($base).'/crm/aanvragen/detail?id='.(int)$row['id'].'">'.$h($row['title']).'</a></td><td>'.$h($row['relation_name']).'</td><td>'.$h($row['source_name']).' '.$h($row['source_detail']).'</td><td>'.$h($row['campaign']).'</td><td>'.($row['owner_operator_id'] ? $h($row['owner_operator_id']) : 'Niet toegewezen').'</td><td>'.$h($row['stage']).'</td><td>'.$h($row['received_at']).'</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</div>';
}
echo '<p id="crm-board-feedback" role="status" aria-live="polite"></p><script src="'.$h($base).'/crm/aanvragen/board.js" defer></script>';
echo '</main></body></html>';
