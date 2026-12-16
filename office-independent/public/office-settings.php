<?php
declare(strict_types=1);
// Office-test settings: site-administrator-only, read-only configuration overview.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
$scriptNonce=base64_encode(random_bytes(24));
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$scriptNonce'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
$method=$_SERVER['REQUEST_METHOD']??'';
$isEmail=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)==='/office-test/instellingen/email';
$enabled=$isEmail && getenv('OFFICE_TEST_MAIL_PROVISIONING_ENABLED')==='enabled';
$activationEnabled=$isEmail && getenv('OFFICE_TEST_MAIL_ACTIVATION_ENABLED')==='enabled';
$passwordEnabled=$enabled && getenv('OFFICE_TEST_MAIL_PASSWORD_ENABLED')==='enabled';
if ($method!=='GET' && !($method==='POST' && ($enabled || $activationEnabled))) { header('Allow: GET'); http_response_code(405); exit; }
require_once dirname(__DIR__).'/src/Intake/OfficeMount.php';
if (!\Brebo\Office\Intake\OfficeMount::isTest()) { http_response_code(404); exit; }
foreach (['WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
  'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) {
  require_once dirname(__DIR__).'/src/Intake/'.$file;
}
require_once dirname(__DIR__).'/src/Approval/OfficeTestSiteAdministratorAccess.php';
$h=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
try {
  $dsn=getenv('OFFICE_INTAKE_PDO_DSN');
  if (!is_string($dsn)||$dsn==='') throw new RuntimeException('Database unavailable');
  $db=new PDO($dsn,getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
  if ($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test') throw new RuntimeException('Wrong database');
  $sessions=new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
    new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
  $operator=$sessions->currentOperator();
  if ($operator===null) {http_response_code(401);exit('Aanmelden vereist.');}
  if (!(new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($db))
    ->isAuthorized((string)$operator->operatorId,true)) {http_response_code(403);exit('Alleen sitebeheerder.');}
  $result=null;
  $csrf='';
  if ($enabled || $activationEnabled) {
    if (!session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>true])) throw new RuntimeException('Session unavailable');
    if (($_SESSION['mail_provision_operator']??null)!==(string)$operator->operatorId) {
      $_SESSION['mail_provision_operator']=(string)$operator->operatorId;
      unset($_SESSION['mail_provision_csrf']);
    }
    $csrf=$_SESSION['mail_provision_csrf']??=bin2hex(random_bytes(32));
    if ($method==='POST') {
      if (!is_string($_POST['csrf']??null) || !hash_equals($csrf,$_POST['csrf'])) {http_response_code(403);exit('Ongeldig formulier.');}
      try {
        $core=dirname(__DIR__).'/packages/brebo-mail-core/src/';
        if (!is_dir($core)) $core=dirname(__DIR__,2).'/packages/brebo-mail-core/src/';
        foreach (['Contract/GatewayHttpClientInterface.php','Contract/MailGatewayInterface.php','Domain/GatewayRequestSignature.php','Infrastructure/HttpMailGateway.php'] as $file) require_once $core.$file;
        require_once dirname(__DIR__).'/src/Mail/OfficeGatewayHttpClient.php';
        require_once dirname(__DIR__).'/src/Mail/OfficeTestMailboxProvisioning.php';
        $client=new \Brebo\Office\Mail\OfficeGatewayHttpClient();
        $gateway=new \Brebo\Mail\Infrastructure\HttpMailGateway($client);
        require_once dirname(__DIR__).'/src/Mail/OfficeTestMailboxRegistration.php';
        $provisioning=new \Brebo\Office\Mail\OfficeTestMailboxProvisioning($gateway);
        $registration=new \Brebo\Office\Mail\OfficeTestMailboxRegistration($db,$provisioning);
        $address=is_string($_POST['address']??null)?$_POST['address']:'';
        $action=$_POST['action']??'';
        if ($action==='grant_read' || $action==='revoke_read') {
          if (!$activationEnabled) throw new RuntimeException('Access management disabled');
          $target=$_POST['operator_id']??null;
          if (!is_string($target) || !preg_match('/^[1-9][0-9]{0,18}$/D',$target)) throw new RuntimeException('Invalid operator');
          $stmt=$db->prepare("SELECT b.id FROM office_mail_mailboxes b JOIN office_operator_accounts a ON a.id=? AND a.active=1 WHERE b.address=? AND b.mailbox_type='functional' AND b.gateway_ref IS NOT NULL");
          if (!filter_var($address,FILTER_VALIDATE_EMAIL) || !str_ends_with($address,'@testmail.brebobv.nl')) throw new RuntimeException('Invalid mailbox');
          $stmt->execute([$target,$address]);
          $id=$stmt->fetchColumn();
          if ($id===false) throw new RuntimeException('Mailbox or operator unavailable');
          if ($action==='grant_read') {
            $stmt=$db->prepare('INSERT INTO office_mail_mailbox_access (mailbox_id,operator_id,can_read) VALUES (?,?,1) ON DUPLICATE KEY UPDATE can_read=1');
          } else {
            $stmt=$db->prepare('UPDATE office_mail_mailbox_access SET can_read=0 WHERE mailbox_id=? AND operator_id=?');
          }
          $stmt->execute([$id,$target]);
          $result=['status'=>'access_updated'];
        } elseif ($action==='activate' || $action==='deactivate') {
          if (!$activationEnabled) throw new RuntimeException('Activation disabled');
          $address=strtolower(trim($address));
          if (!filter_var($address,FILTER_VALIDATE_EMAIL) || !str_ends_with($address,'@testmail.brebobv.nl')) throw new RuntimeException('Invalid address');
          $stmt=$db->prepare('SELECT gateway_ref FROM office_mail_mailboxes WHERE address=? AND gateway_ref IS NOT NULL');
          $stmt->execute([$address]);
          $reference=$stmt->fetchColumn();
          if (!is_string($reference)||$reference==='') throw new RuntimeException('Mailbox unavailable');
          $desired=$action==='activate';
          $reply=$client->post('/v1/mailboxes/activation',['address'=>$address,'reference'=>$reference,'active'=>$desired]);
          if (($reply['address']??null)!==$address || ($reply['reference']??null)!==$reference || ($reply['desired_active']??null)!==$desired || ($reply['status']??null)!=='pending') throw new RuntimeException('Activation unconfirmed');
          $result=['status'=>'activation_pending'];
        } elseif (!$enabled) {
          throw new RuntimeException('Provisioning disabled');
        } elseif ($action==='password') {
          if (!$passwordEnabled) throw new RuntimeException('Password management disabled');
          $address=strtolower(trim($address));
          $password=$_POST['password']??null;
          $confirm=$_POST['password_confirm']??null;

          if (!filter_var($address,FILTER_VALIDATE_EMAIL)
              || !str_ends_with($address,'@testmail.brebobv.nl')
              || !is_string($password)
              || !is_string($confirm)
              || strlen($password)<6
              || strlen($password)>1024
              || !hash_equals($password,$confirm)) {
            throw new RuntimeException('Invalid password request');
          }

          $stmt=$db->prepare(
            'SELECT gateway_ref FROM office_mail_mailboxes
             WHERE address=? AND active=0
             AND gateway_ref IS NOT NULL'
          );
          $stmt->execute([$address]);
          $reference=$stmt->fetchColumn();

          if (!is_string($reference)||$reference==='') {
            throw new RuntimeException('Mailbox unavailable');
          }

          $reply=$client->post('/v1/mailboxes/password',[
            'address'=>$address,
            'reference'=>$reference,
            'password'=>$password,
          ]);

          if (($reply['password_stored']??false)!==true
              || ($reply['reference']??null)!==$reference
              || ($reply['address']??null)!==$address
              || ($reply['activation_changed']??null)!==false) {
            throw new RuntimeException('Password update unconfirmed');
          }

          $result=['status'=>'password_stored'];
          unset($password,$confirm);
        } elseif ($action==='reconcile') {
          $result=$registration->reconcile($address,$client);
        } elseif ($action==='register') {
          $result=$registration->register($address);
        } else {
          throw new RuntimeException('Unknown action');
        }
      } catch (Throwable $e) {
        error_log('Office mailbox staging failed: '.$e::class);
        $result=['status'=>'failed'];
      }
      $_SESSION['mail_provision_csrf']=bin2hex(random_bytes(32));
      $csrf=$_SESSION['mail_provision_csrf'];
    }
    session_write_close();
  }
  $mailboxes=[];
  $mailCounts=[];
  $passwordStatuses=[];
  $activationStatuses=[];
  $mailOperators=[];
  if ($activationEnabled) $mailOperators=$db->query('SELECT id,username FROM office_operator_accounts WHERE active=1 ORDER BY username')->fetchAll(PDO::FETCH_ASSOC);
  if (parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)==='/office-test/instellingen/email') {
    $mailboxes=$db->query("SELECT id,address,label,mailbox_type,active,credential_ref
      FROM office_mail_mailboxes ORDER BY id LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    if ($enabled || $activationEnabled) {
      $mailboxes=$db->query("SELECT id,address,label,mailbox_type,active,credential_ref,gateway_ref
        FROM office_mail_mailboxes ORDER BY id LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($activationEnabled) {
      try {
        $core=dirname(__DIR__).'/packages/brebo-mail-core/src/';
        if (!is_dir($core)) $core=dirname(__DIR__,2).'/packages/brebo-mail-core/src/';
        foreach (['Contract/GatewayHttpClientInterface.php','Domain/GatewayRequestSignature.php'] as $file) require_once $core.$file;
        require_once dirname(__DIR__).'/src/Mail/OfficeGatewayHttpClient.php';
        $activationClient=new \Brebo\Office\Mail\OfficeGatewayHttpClient();
        foreach ($mailboxes as &$box) {
          if (empty($box['gateway_ref']) || !str_ends_with($box['address'],'@testmail.brebobv.nl')) continue;
          try {
            $status=$activationClient->post('/v1/mailboxes/activation-status',['address'=>$box['address'],'reference'=>$box['gateway_ref']]);
            if (($status['address']??null)!==$box['address'] || ($status['reference']??null)!==$box['gateway_ref']) continue;
            $activationStatuses[$box['address']]=$status;
            $access=$db->prepare('SELECT COUNT(*) FROM office_mail_mailbox_access WHERE mailbox_id=? AND operator_id=? AND can_read=1');
            $access->execute([$box['id'],(string)$operator->operatorId]);
            $activationStatuses[$box['address']]['operator_can_read']=(int)$access->fetchColumn()>0;
          } catch (Throwable $e) {
            error_log('Mailbox activation status unavailable: '.$e::class);
            break;
          }
        }
        unset($box);
      } catch (Throwable $e) {
        error_log('Mailbox activation unavailable: '.$e::class);
      }
    }
    if ($passwordEnabled) {
      try {
        $core=dirname(__DIR__).'/packages/brebo-mail-core/src/';
        if (!is_dir($core)) $core=dirname(__DIR__,2).'/packages/brebo-mail-core/src/';
        foreach (['Contract/GatewayHttpClientInterface.php','Domain/GatewayRequestSignature.php'] as $file) require_once $core.$file;
        require_once dirname(__DIR__).'/src/Mail/OfficeGatewayHttpClient.php';
        $statusClient=new \Brebo\Office\Mail\OfficeGatewayHttpClient();

        foreach ($mailboxes as $box) {
          if (empty($box['gateway_ref'])
              || !str_ends_with($box['address'],'@testmail.brebobv.nl')) continue;

          try {
            $status=$statusClient->post('/v1/mailboxes/password-status',[
              'address'=>$box['address'],
              'reference'=>$box['gateway_ref'],
            ]);

            if (($status['address']??null)===$box['address']
                && ($status['reference']??null)===$box['gateway_ref']
                && is_bool($status['password_set']??null)) {
              $passwordStatuses[$box['address']]=$status;
            }
          } catch (Throwable $e) {
            break;
          }
        }
      } catch (Throwable $e) {
        error_log('Mailbox password status unavailable: '.$e::class);
      }
    }
    $mailCounts=$db->query('SELECT mailbox_id,COUNT(*) AS total FROM office_mail_messages GROUP BY mailbox_id')->fetchAll(PDO::FETCH_KEY_PAIR);
  }
} catch (Throwable $e) {
  error_log('Office settings unavailable: '.$e::class);
  http_response_code(503);exit('Instellingen tijdelijk niet beschikbaar.');
}
$isEmail=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)==='/office-test/instellingen/email';
?><!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $isEmail?'E-mailinstellingen':'Instellingen' ?> · BREBO Office</title>
<style>
:root{font-family:system-ui,-apple-system,Segoe UI,sans-serif;color:#18334c;background:#f1f4fa}
*{box-sizing:border-box}body{margin:0}main{max-width:1200px;margin:36px auto;padding:0 24px}
a{color:#195c92;text-decoration:none}a:hover{text-decoration:underline}header{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:25px}
h1{font-size:27px;margin:0}h2{font-size:18px;margin:0 0 15px}h3{font-size:15px;margin:0 0 8px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(245px,1fr));gap:16px}
.card{background:white;border:1px solid #e0e6ee;border-radius:12px;padding:23px;min-height:150px}
.card a{display:block;padding:7px 0}.muted{color:#66798c;font-size:14px}
table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:13px;border-bottom:1px solid #e7ebf0}
th{font-size:13px;color:#60748a}.tag{display:inline-block;border-radius:20px;background:#f1f3f7;padding:5px 10px;font-size:12px}
.notice{background:#fff7e8;border:1px solid #f1dcae;border-radius:9px;padding:15px;margin-top:18px}
@media(max-width:650px){main{margin:20px auto;padding:0 14px}table{font-size:13px}th,td{padding:8px}}
.strength-track{height:9px;background:#e5e7eb;border-radius:6px;overflow:hidden;max-width:360px}
#password_strength{height:100%;width:0;transition:width .15s}
</style></head><body><main>
<header><div><p class="muted"><a href="/office-test/">Office</a> / <a href="/office-test/instellingen">Instellingen</a><?= $isEmail?' / E-mail':'' ?></p>
<h1><?= $isEmail?'E-mailinstellingen':'Instellingen' ?></h1></div>
<a href="/office-test/email">Naar E-mail</a></header>
<?php if (!$isEmail): ?>
<div class="grid">
<section class="card"><h2>Algemeen</h2><p class="muted">Organisatie en gebruikers</p><a href="/office-test/instellingen/organisatie/projectrechten">Organisatie en projectrechten ›</a></section>
<?php if (getenv('OFFICE_CRM_RELATION_TYPES_SCHEMA_VERIFIED')==='enabled'): ?><section class="card"><h2>Relatietypen</h2><p class="muted">Centrale CRM-relatietypen</p><a href="/office-test/instellingen/organisatie/relatietypen">Relatietypen beheren ›</a></section><?php endif; ?>
<?php if (getenv('OFFICE_TEST_STOCK_ENABLED')==='enabled' && getenv('OFFICE_TEST_STOCK_SCHEMA_VERIFIED')==='enabled'): ?><section class="card"><h2>Voorraad</h2><p class="muted">Magazijnen, artikelen, voorraadbeleid en rechten</p><a href="/office-test/instellingen/voorraad">Voorraad beheren ›</a></section><?php endif; ?>
<section class="card"><h2>Financieel</h2><p class="muted">Standaardvaluta en bedragnotatie</p><a href="/office-test/instellingen/organisatie/financieel">Financiële instellingen ›</a></section>
<section class="card"><h2>Beveiliging</h2><p class="muted">Rollen, rechten en goedkeuring</p><a href="/office-test/instellingen/organisatie/projectrechten">Projectrechten ›</a></section>
<section class="card"><h2>Kanalen</h2><p class="muted">E-mail en communicatie</p><a href="/office-test/instellingen/email">E-mailinstellingen ›</a></section>
<section class="card"><h2>Ontwikkelcentrum</h2><p class="muted">CompanyControl Sandbox · beoordelen en releasevoorbereiding</p><a href="/office-test/instellingen/ontwikkelen">Ontwikkelcentrum openen ›</a></section>
<section class="card"><h2>Test- en acceptatiecentrum</h2><p class="muted">Functionele tests per module</p><a href="/office-test/instellingen/acceptatie">Acceptatiecentrum openen ›</a></section>
<section class="card"><h2>Systeemdiagnostiek</h2><p class="muted">Projectmodules en technische controles</p><a href="/office-test/instellingen/systeemdiagnostiek">Systeemdiagnostiek openen ›</a></section>
<section class="card"><h2>Procesbeheer</h2><p class="muted">Blauwdrukken en goedkeuringsflows</p><a href="/office-test/instellingen/blauwdrukken">Blauwdrukinstellingen ›</a></section>
<section class="card"><h2>API &amp; Integraties</h2><p class="muted">Centrale archiefimport en externe koppelingen</p><a href="/office-test/instellingen/integraties">Integratiebeheer openen ›</a><?php if(getenv('OFFICE_TEST_FTD_IMPORT_ENABLED')==='enabled'): ?><a href="/office-test/instellingen/integraties/ftd">FTD-projectoverdracht ›</a><?php endif; ?></section>
<section class="card"><h2>Nummerreeksen</h2><p class="muted">Project-, offerte- en factuurnummers</p><span class="tag">Nog niet aangesloten</span></section>
<section class="card"><h2>Veldenbeheer</h2><p class="muted">Eigen velden, keuzelijsten en formulieren</p><span class="tag">Nog niet aangesloten</span></section>
</div>
<?php else: ?>
<?php if ($enabled): ?>
<section class="card"><h2>Testmailbox aanvragen</h2>
<p class="muted">Alleen testmail.brebobv.nl. Aanvragen activeren geen mailbox.</p>
<?php if ($result!==null): ?><p role="status"><?= $result['status']==='access_updated'?'Leesrecht bijgewerkt.':($result['status']==='activation_pending'?'Activeringswijziging aangevraagd.':($result['status']==='staged'?'Mailbox geregistreerd in Office en Gateway; nog inactief.':($result['status']==='password_stored'?'Wachtwoord veilig opgeslagen; mailbox blijft inactief.':'Aanvraag niet bevestigd; controleer Office en Gateway voordat opnieuw wordt geprobeerd.'))) ?></p><?php endif; ?>
<form method="post" action="/office-test/instellingen/email">
<input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
<label for="address">E-mailadres</label>
<input id="address" name="address" type="email" required maxlength="100" placeholder="naam@testmail.brebobv.nl">
<button type="submit" name="action" value="register">Testmailbox aanvragen</button>
<button type="submit" name="action" value="reconcile">Bestaande reservering herstellen</button>
</form></section>
<?php endif; ?>
<?php if ($passwordEnabled): ?>
<section class="card" style="margin-top:16px">
<h2 id="password_editor">Mailboxwachtwoord instellen of wijzigen</h2>
<p class="muted">Alleen geregistreerde, inactieve testmailboxen. Minimaal 6 tekens.</p>
<form method="post" action="/office-test/instellingen/email" autocomplete="off">
<input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
<input type="hidden" name="action" value="password">
<p><label for="password_address">Mailbox</label>
<select id="password_address" name="address" required>
<option value="">Selecteer mailbox</option>
<?php foreach ($mailboxes as $box): ?>
<?php if ((int)$box['active']===0 && !empty($box['gateway_ref']) && str_ends_with($box['address'],'@testmail.brebobv.nl')): ?>
<option value="<?= $h($box['address']) ?>"><?= $h($box['address']) ?></option>
<?php endif; ?>
<?php endforeach; ?>
</select></p>
<p><label for="mail_password">Nieuw wachtwoord</label>
<input id="mail_password" name="password" type="password" minlength="6" maxlength="1024" autocomplete="new-password" required>
<button type="button" id="toggle_password">Tonen</button>
<button type="button" id="generate_password">Genereren</button></p>
<div class="strength-track">
<div id="password_strength"></div>
</div>
<p id="strength_label" role="status">Voer een wachtwoord in.</p>
<p><label for="mail_password_confirm">Herhaal wachtwoord</label>
<input id="mail_password_confirm" name="password_confirm" type="password" minlength="6" maxlength="1024" autocomplete="new-password" required></p>
<button type="submit">Wachtwoord opslaan</button>
</form>
</section>
<?php endif; ?>
<section class="card"><h2>Geregistreerde mailboxen</h2>
<?php if ($activationEnabled && ($result['status']??null)==='access_updated'): ?><p role="status">Leesrecht bijgewerkt.</p><?php endif; ?>
<?php if ($activationEnabled && $result!==null && $result['status']==='activation_pending'): ?><p role="status">Activeringswijziging aangevraagd. Gateway verwerkt de aanvraag op de achtergrond.</p><?php endif; ?>
<?php if ($activationEnabled && ($result['status']??null)==='failed'): ?><p role="alert">Aanvraag niet bevestigd.</p><?php endif; ?>
<p class="muted">Actuele Office-test-databasegegevens. Inloggegevens worden nooit getoond.</p>
<table><thead><tr><th>Mailbox</th><th>Type</th><th>Status</th><th>Configuratiereferentie</th><th>Wachtwoord</th><th>Berichten</th></tr></thead><tbody>
<?php foreach($mailboxes as $box): ?><tr><td><?= $h($box['address']) ?><br><span class="muted"><?= $h($box['label']) ?></span></td>
<td><?= $h($box['mailbox_type']) ?></td><td><span class="tag"><?= (int)$box['active']===1?'Actief':($enabled && str_ends_with($box['address'],'@testmail.brebobv.nl') ? (empty($box['gateway_ref'])?'Controle vereist':'Geregistreerd, inactief'):'Inactief') ?></span></td>
<td><?= $enabled && !empty($box['gateway_ref'])?'Gateway geregistreerd':($box['credential_ref']!==''?'Credential ingesteld':'Niet ingesteld') ?></td><td>
<?php $ps=$passwordStatuses[$box['address']]??null; ?>
<?php if ($ps===null): ?>
<span class="muted">Onbekend</span>
<?php elseif ($ps['password_set']): ?>
<span style="color:#15803d">Ingesteld</span>
<br><small><?= $h((new DateTimeImmutable('@'.(int)$ps['changed_at']))->setTimezone(new DateTimeZone('Europe/Amsterdam'))->format('d-m-Y H:i')) ?></small>
<?php else: ?>
<span style="color:#b91c1c">Niet ingesteld</span>
<?php endif; ?>
<?php if ($passwordEnabled && (int)$box['active']===0 && !empty($box['gateway_ref']) && str_ends_with($box['address'],'@testmail.brebobv.nl')): ?>
<br><button type="button" class="edit-password" data-address="<?= $h($box['address']) ?>"><?= ($ps['password_set']??false)?'Wijzigen':'Instellen' ?></button>
<?php endif; ?>
</td><td><?= (int)($mailCounts[$box['id']]??0) ?>
<?php if ($activationEnabled && !empty($box['gateway_ref']) && str_ends_with($box['address'],'@testmail.brebobv.nl')): ?>
<form method="post" action="/office-test/instellingen/email">
<input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
<input type="hidden" name="address" value="<?= $h($box['address']) ?>">
<label>Leesrecht <select name="operator_id" required><option value="">Selecteer gebruiker</option>
<?php foreach ($mailOperators as $account): ?><option value="<?= $h($account['id']) ?>"><?= $h($account['username']) ?></option><?php endforeach; ?>
</select></label>
<button name="action" value="grant_read">Toekennen</button>
<button name="action" value="revoke_read">Intrekken</button>
</form>
<?php $as=$activationStatuses[$box['address']]??null; ?>
<br><small>Gateway: <?= $h($as['status']??'Onbekend') ?></small>
<?php if ($as!==null && !($as['operator_can_read']??false)): ?><br><small>Geen leesrecht voor huidig account; mailbox niet zichtbaar in BREBO Mail.</small><?php endif; ?>
<?php if ($as!==null && !in_array($as['status']??'', ['pending','applying'],true)): ?>
<form method="post" action="/office-test/instellingen/email">
<input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
<input type="hidden" name="address" value="<?= $h($box['address']) ?>">
<button type="submit" name="action" value="<?= ($as['applied_active']??false)?'deactivate':'activate' ?>"><?= ($as['applied_active']??false)?'Deactiveren':'Activeren' ?></button>
</form>
<?php endif; ?>
<?php endif; ?>
</td></tr><?php endforeach; ?>
<?php if (!$mailboxes): ?><tr><td colspan="6">Geen mailboxen geregistreerd.</td></tr><?php endif; ?>
</tbody></table></section>
<div class="grid" style="margin-top:16px">
<section class="card"><h2>IMAP-verbinding</h2><p class="muted">PHP IMAP: <?= extension_loaded("imap")?"beschikbaar":"ontbreekt" ?>. De daadwerkelijke verbinding is nog niet getest.</p><span class="tag">Controle vereist</span></section>
<section class="card"><h2>Synchronisatie</h2><p class="muted">Automatische verwerking wordt pas na verbindingscontrole vrijgegeven.</p><span class="tag">Geen bediening beschikbaar</span></section>
<section class="card"><h2>Toegangsrechten</h2><p class="muted">Mailboxrechten worden via de bestaande Office-autorisatie afgedwongen.</p></section>
</div>
<p class="notice"><?= $activationEnabled?'Gateway-activering beschikbaar; bevestigde status wordt door de achtergrondworker gesynchroniseerd.':'Mailboxactivering en synchronisatie starten zijn nog niet beschikbaar.' ?></p>
<?php endif; ?>
<?php if ($passwordEnabled): ?>
<script nonce="<?= $h($scriptNonce) ?>">
(() => {
  const pw=document.getElementById('mail_password');
  const confirm=document.getElementById('mail_password_confirm');
  const bar=document.getElementById('password_strength');
  const label=document.getElementById('strength_label');
  const address=document.getElementById('password_address');

  function updateStrength(){
    const value=pw.value;
    const lower=value.toLowerCase();
    const local=address.value.split('@')[0].toLowerCase();
    const weak=/123456|password|wachtwoord|qwerty|welkom|abcdef|brebo|tester/.test(lower)
      || /^(.)\1+$/.test(value)
      || (local.length>=3 && lower.includes(local));

    let score=0;
    if(value.length) {
      score=value.length<8 || weak ? 1 : value.length<15 ? 2 : 3;
    }

    bar.style.width=[0,33,66,100][score]+'%';
    bar.style.background=['transparent','#dc2626','#eab308','#16a34a'][score];
    label.textContent=[
      'Voer een wachtwoord in.',
      'Zwak wachtwoord',
      'Redelijk wachtwoord',
      'Sterker wachtwoord'
    ][score];
    label.style.color=['#66798c','#b91c1c','#854d0e','#15803d'][score];
  }

  pw.addEventListener('input',updateStrength);
  address.addEventListener('change',updateStrength);

  document.getElementById('toggle_password').addEventListener('click',function(){
    const visible=pw.type==='password';
    pw.type=visible?'text':'password';
    confirm.type=visible?'text':'password';
    this.textContent=visible?'Verbergen':'Tonen';
  });

  document.getElementById('generate_password').addEventListener('click',()=>{
    const alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
    const bytes=crypto.getRandomValues(new Uint8Array(20));
    pw.value=Array.from(bytes,b=>alphabet[b%64]).join('');
    confirm.value=pw.value;
    updateStrength();
  });

  document.querySelectorAll('.edit-password').forEach(button=>{
    button.addEventListener('click',()=>{
      address.value=button.dataset.address;
      pw.value='';
      confirm.value='';
      updateStrength();
      pw.focus();
    });
  });

  updateStrength();
})();
</script>
<?php endif; ?>
</main></body></html>
