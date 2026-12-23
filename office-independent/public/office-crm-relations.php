<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { header('Allow: GET'); http_response_code(405); exit; }
if (getenv('OFFICE_TEST_CRM_ENABLED') !== 'enabled'
    || getenv('OFFICE_CRM_AUTH_MODE') !== 'session_only'
    || getenv('OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED') !== 'enabled') {
    http_response_code(503); exit('Relatiebeheer is nog niet beschikbaar.');
}
$host = $_SERVER['HTTP_HOST'] ?? '';
$allowed = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowed) || $allowed === '' || !hash_equals($allowed, (string)$host)
    || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') { http_response_code(403); exit; }
try {
    foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file)
        require_once dirname(__DIR__) . '/src/Intake/' . $file;
    $db = new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '', getenv('OFFICE_INTAKE_DB_USER') ?: '', getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $provider = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time());
    $operator = $provider->currentOperator();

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

        } catch (\Throwable $e) {
            http_response_code(503);
            exit('CRM-autorisatie niet beschikbaar.');
        }
    }

    if ($operator === null) { header('Location: ' . \Brebo\Office\Intake\OfficeMount::route('inloggen'), true, 302); exit; }
    $active = $db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 LIMIT 1');
    $active->execute([$operator->operatorId]);
    if ($active->fetchColumn() === false) { http_response_code(403); exit('Geen CRM-toegang.'); }
    $search = trim((string)($_GET['q'] ?? ''));
    if (strlen($search) > 100) { http_response_code(400); exit('Zoekterm te lang.'); }
    $role = (string)($_GET['role'] ?? '');
    if (!in_array($role, ['', 'customer','prospect','supplier'], true)) { http_response_code(400); exit('Ongeldige rol.'); }
    $status=(string)($_GET['status']??'active');
    if (!in_array($status,['active','inactive','archived','all'],true)) { http_response_code(400); exit('Ongeldige status.'); }
    $typesReady=getenv('OFFICE_CRM_RELATION_TYPES_SCHEMA_VERIFIED')==='enabled';
    $typeColumn=$typesReady?'(SELECT t.label FROM office_crm_relation_type_links tl JOIN office_crm_relation_types t ON t.code=tl.type_code WHERE tl.relation_id=r.id)':'NULL';
    $sql = "SELECT $typeColumn AS relation_type,r.id,r.display_name,r.relation_kind,r.city,r.email,r.status,
            GROUP_CONCAT(DISTINCT rr.role_code ORDER BY rr.role_code SEPARATOR ', ') AS roles,
            CASE WHEN (EXISTS (SELECT 1 FROM office_crm_leads l WHERE l.relation_id=r.id) OR EXISTS (SELECT 1 FROM office_crm_opportunities o WHERE o.relation_id=r.id)) THEN 1 ELSE 0 END AS has_commercial_history,
            GROUP_CONCAT(DISTINCT manager.display_name ORDER BY manager.display_name SEPARATOR ', ') AS managers,
            COUNT(DISTINCT rc.contact_id) AS contact_count
            FROM office_crm_relations r
            LEFT JOIN office_crm_relation_roles rr ON rr.relation_id=r.id
            LEFT JOIN office_crm_relation_contacts rc ON rc.relation_id=r.id
            LEFT JOIN office_crm_relation_representations rep ON rep.principal_relation_id=r.id
              AND rep.representation_type='property_management'
              AND (rep.valid_from IS NULL OR rep.valid_from<=CURRENT_DATE())
              AND (rep.valid_until IS NULL OR rep.valid_until>=CURRENT_DATE())
            LEFT JOIN office_crm_relations manager ON manager.id=rep.representative_relation_id
            WHERE 1=1";
    $params = [];
    if ($status!=='all') { $sql.=' AND r.status=?'; $params[]=$status; }
    if ($search !== '') { $sql .= ' AND (r.display_name LIKE ? OR r.city LIKE ?)'; $params[]='%'.$search.'%'; $params[]='%'.$search.'%'; }
    if ($role === 'prospect') { $sql .= " AND (EXISTS (SELECT 1 FROM office_crm_leads l WHERE l.relation_id=r.id) OR EXISTS (SELECT 1 FROM office_crm_opportunities o WHERE o.relation_id=r.id)) AND NOT EXISTS (SELECT 1 FROM office_crm_relation_roles c WHERE c.relation_id=r.id AND c.role_code='customer')"; }
    else if ($role !== '') { $sql .= ' AND EXISTS (SELECT 1 FROM office_crm_relation_roles filter_role WHERE filter_role.relation_id=r.id AND filter_role.role_code=?)'; $params[]=$role; }
    $sql .= ' GROUP BY r.id,r.display_name,r.relation_kind,r.city,r.email,r.status ORDER BY r.display_name,r.id LIMIT 250';
    $stmt=$db->prepare($sql); $stmt->execute($params); $relations=$stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { http_response_code(503); exit('Relatiebeheer tijdelijk niet beschikbaar.'); }
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Relaties · BREBO Office</title><link rel="stylesheet" href="/office-test/crm/board.css"></head><body class="crm-worklist-page"><main><h1>Relaties</h1><p>Klanten, geïnteresseerden, leveranciers en vertegenwoordiging door vastgoedbeheerders.</p><section class="crm-worklist-content"><form method="get" class="crm-board-toolbar"><label>Zoeken <input name="q" value="'.$h($search).'"></label><label>Classificatie <select name="role">';
foreach ([''=>'Alle relaties','customer'=>'Klanten','prospect'=>'Geïnteresseerden','supplier'=>'Leveranciers'] as $key=>$label)
    echo '<option value="'.$h($key).'"'.($role===$key?' selected':'').'>'.$h($label).'</option>';
echo '</select></label><label>Status <select name="status">';
foreach (['active'=>'Actief','inactive'=>'Inactief','archived'=>'Archief','all'=>'Alles'] as $key=>$label) echo '<option value="'.$key.'"'.($status===$key?' selected':'').'>'.$label.'</option>';
echo '</select></label><button type="submit">Filter</button></form>';
if (getenv('OFFICE_CRM_RELATIONS_WRITE_ENABLED')==='enabled') {
    require_once dirname(__DIR__).'/src/Intake/OfficeRecordActions.php';

    echo \Brebo\Office\Intake\OfficeRecordActions::render(
        [
            'new'=>'/office-test/crm/relaties/nieuw',
            'edit'=>'/office-test/crm/relaties/beheren?action=edit',
            'archive'=>'/office-test/crm/relaties/beheren?action=archive',
            'delete'=>'/office-test/crm/relaties/beheren?action=delete',
        ],
        [
            'new'=>true,
            'edit'=>true,
            'archive'=>true,
            'delete'=>true,
        ]
    );
}
if ($relations === []) echo '<p>Geen relaties gevonden.</p>';
else { echo '<table><thead><tr><th>Selectie</th><th>Relatie</th><th>Registratievorm</th>'.($typesReady?'<th>Relatietype</th>':'').'<th>Classificatie</th><th>Vestigingsplaats</th><th>Contactpersonen</th><th>Vastgoedbeheerder</th></tr></thead><tbody>';
require_once dirname(__DIR__).'/src/Crm/OfficeCrmRelationPolicy.php';
foreach ($relations as $item) {
    $roleCodes=($item['roles']??'')!==''?explode(', ',(string)$item['roles']):[];
    $customer=in_array('customer',$roleCodes,true);
    $supplier=in_array('supplier',$roleCodes,true);
    $interested=(int)$item['has_commercial_history']===1;
    $displayRoles=$customer?'Klant':($interested?'Geïnteresseerde':($supplier?'Leverancier':''));
    if ($supplier && ($customer || $interested)) $displayRoles.=' · ✓ Tevens leverancier';
    $url='/office-test/crm/relaties/detail?id='.(int)$item['id'];
    echo '<tr><td><input type="radio" name="selected_relation" value="'.(int)$item['id'].'" aria-label="Selecteer '.$h($item['display_name']).'"></td><td><a href="'.$h($url).'">'.$h($item['display_name']).'</a></td><td>'.$h(\Brebo\Office\Crm\OfficeCrmRelationPolicy::kindLabel((string)$item['relation_kind'])).'</td>'.($typesReady?'<td>'.$h($item['relation_type']??'Niet ingevuld').'</td>':'').'<td>'.$h($displayRoles).'</td><td>'.$h($item['city']??'').'</td><td>'.$h($item['contact_count']).'</td><td>'.$h($item['managers']??'').'</td></tr>';
}
echo '</tbody></table>'; }
echo '</section><script>document.addEventListener("click",function(e){const link=e.target.closest(".office-record-action-edit,.office-record-action-archive,.office-record-action-delete");if(!link)return;e.preventDefault();const chosen=document.querySelector("input[name=selected_relation]:checked");if(!chosen){alert("Selecteer eerst een relatie.");return;}const action=link.classList.contains("office-record-action-edit")?"edit":link.classList.contains("office-record-action-archive")?"archive":"delete";window.location.href="/office-test/crm/relaties/beheren?id="+encodeURIComponent(chosen.value)+(action==="edit"?"":"&action="+action);});</script></main></body></html>';
