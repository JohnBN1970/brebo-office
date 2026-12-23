<?php
declare(strict_types=1);
namespace Brebo\Office\Intake;
/** Central presentation assets shared by all Office pages. */
final class OfficeTheme {
  public static function styles(): string {
    // Compatibility renderer; the external asset is the sole stylesheet source.
    $css=file_get_contents(__DIR__.'/../../resources/office-theme.css');
    if($css===false)throw new \RuntimeException('Central Office theme unavailable');
    return '<style data-office-theme="brebo-2026">'.$css.'</style>';
  }
  public static function script(): string { return (string)file_get_contents(__DIR__.'/../../resources/office-theme.js'); }
  public static function controls(): string {
    $html='<div class="office-theme-picker" role="group" aria-label="Weergave">';
    foreach (['day'=>['Dag','☀'], 'night'=>['Nacht','☾'], 'system'=>['Systeem','<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="3" y="4" width="18" height="13" rx="2"/><path d="M12 17v4m-5 0h10"/></svg>']] as $key=>[$label,$icon]) {
      $html.='<button type="button" data-office-mode="'.$key.'" aria-label="'.$label.'" title="'.$label.'" aria-pressed="false"><span aria-hidden="true">'.$icon.'</span></button>';
    }
    return $html.'</div>';
  }
  public static function accountControls(bool $developmentOnly=false,bool $notifications=false): string {
    if (getenv('OFFICE_LOGIN_ENABLED') !== 'enabled') return '';
    $operator = null;
    $admin = false;
    $developmentAdmin = false;
    try {
      foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) require_once __DIR__.'/'.$file;
      $dsn = getenv('OFFICE_INTAKE_PDO_DSN');
      if ($dsn && isset($_COOKIE[OfficeMount::cookieName('session')])) {
        $db = new \PDO($dsn,getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
        $operator = (new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
        if ($operator !== null) {
          require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';
          $admin = (new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($db))->isAuthorized((string)$operator->operatorId,true);
          $developmentAdmin = $admin && OfficeMount::isTest() && ($_SERVER['HTTP_HOST']??'')==='office-test.brebobv.nl' && getenv('OFFICE_VPS_TEST_ROUTER_ENABLED')==='enabled' && $db->query('SELECT DATABASE()')->fetchColumn()==='brebo_office_test';
        }
      }
    } catch (\Throwable $e) { $admin = false; $developmentAdmin = false; }
    if ($operator === null) return $developmentOnly?'':'<a href="/office-test/inloggen">Inloggen</a>';
    $gear = $admin ? '<a href="/office-test/instellingen" aria-label="Instellingen" title="Instellingen">⚙</a>' : '';
    $development = $developmentAdmin ? '<a class="office-sandbox-center-link" href="/office-test/instellingen/ontwikkelen">Ontwikkelcentrum</a>' : '';
    $improve='';
    if ($developmentAdmin && ($_SERVER['HTTPS']??'')==='on'
        && getenv('OFFICE_CRM_SESSION_MODE')==='enabled'
        && getenv('OFFICE_TEST_DEVELOPMENT_REQUESTS_ENABLED')==='enabled') {
      try {
        require_once dirname(__DIR__).'/Approval/OfficeDevelopmentContext.php';
        require_once dirname(__DIR__).'/Approval/OfficeSandboxOverview.php';
        $release=\Brebo\Office\Approval\OfficeSandboxOverview::release(dirname(__DIR__,2));
        $path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
        if ($release!==null&&is_string($path)) {
          $improve=\Brebo\Office\Approval\OfficeDevelopmentContext::control($path,$operator->sessionId,$release);
        }
      } catch (\Throwable $e) { /* unavailable context: hide the control */ }
    }
    if ($developmentOnly) return $improve;
    $bell='';
    if($notifications){
      try{
        require_once dirname(__DIR__).'/Inzet/OnSiteProjectReportRuntime.php';
        $runtime=\Brebo\Office\Inzet\OnSiteProjectReportRuntime::class;
        if(getenv('OFFICE_CRM_SESSION_MODE')==='enabled'&&$runtime::enabled()&&$runtime::correctHost()
          &&$db->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql'
          &&$db->query('SELECT DATABASE()')->fetchColumn()==='brebo_office_test')
            $bell=self::notificationControl((string)$operator->operatorId);
      }catch(\Throwable $e){/* Optional source cannot break navigation. */}
    }
    $calendar='';
    if(getenv('OFFICE_BASE_PATH')==='/office-test' && isset($db,$operator)){
      try {
        require_once dirname(__DIR__).'/Dashboard/OfficeAgenda.php';
        if(\Brebo\Office\Dashboard\OfficeAgenda::enabled($db)){
          $today=(new \DateTimeImmutable('today',new \DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
          $calendar='<a class="office-calendar-link" href="/office-test/?agenda='.$today.'&amp;view=mine#agenda" aria-label="Mijn agenda" title="Mijn agenda">'
            .'<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true">'
            .'<rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18M8 14h1m3 0h1m3 0h1M8 17h1m3 0h1"/></svg></a>';
        }
      } catch(\Throwable $error){ /* Optional agenda unavailable. */ }
    }
    return $improve.$development.$gear.$bell.$calendar.'<details class="office-account-menu"><summary aria-label="Profiel" title="Profiel"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="9" r="3"/><path d="M5 19c1-7 13-7 14 0"/></svg></summary><div class="office-account-panel"><a href="/office-test/mijn-account">Mijn account</a><span>Ingelogd</span><form method="post" action="/office-test/uitloggen"><button type="submit">Uitloggen</button></form></div></details>';
  }
  /** Presentation only. Authorization remains in the authenticated feed. */
  public static function notificationControl(string $operator): string {
    if(!preg_match('/^[1-9][0-9]{0,18}$/D',$operator)||(string)(int)$operator!==$operator)return '';
    return '<details class="office-notifications" data-office-notifications="'.$operator.'"><summary aria-label="Meldingen" title="Meldingen">'
      .'<svg class="office-notification-icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>'
      .'<span class="office-notification-badge" data-notification-count hidden aria-hidden="true"></span></summary>'
      .'<div class="office-notification-panel"><h2>Meldingen</h2><p data-notification-status role="status" aria-live="polite">Meldingen ophalen…</p>'
      .'<ul data-notification-items></ul><button type="button" data-notification-sound aria-pressed="false">Geluid uit</button>'
      .'<a href="/office-test/">Naar Mijn werkplek</a><small>OnSite · nog te beoordelen. Openen is geen beoordeling.</small></div></details>';
  }
  /** Preserve unrelated CSP restrictions; allow only the same-origin feed on pages with a bell. */
  public static function policy(string $policy,bool $improvementPanel=false,bool $notifications=false): string {
    // Allow same-origin assets on decorated Office pages without adding unsafe-inline.
    // Preserve explicit restrictions on all unrelated resource types.
    foreach (['style-src','style-src-elem','script-src','script-src-elem','img-src'] as $directive) {
      $pattern='/(?:^|;\s*)'.preg_quote($directive,'/').'\s+([^;]*)/';
      if (preg_match($pattern,$policy)) {
        $policy=preg_replace_callback($pattern,static function($m) {
          if (str_contains($m[1],"'self'")) return $m[0];
          return str_replace("'none'",'', $m[0])." 'self'";
        },$policy);
      } elseif (in_array($directive,['style-src','script-src','img-src'],true)) {
        $policy.='; '.$directive." 'self'";
      }
    }
    if ($improvementPanel) {
      // Only the fixed, same-origin panel endpoint may be framed. Preserve all unrelated CSP sources.
      $source='https://office-test.brebobv.nl/office-test/instellingen/ontwikkelen/opdracht';
      $pattern='/(?:^|;\s*)frame-src\s+([^;]*)/';
      if (preg_match($pattern,$policy)) {
        $policy=preg_replace_callback($pattern,static function($m)use($source){
          if(str_contains($m[1],$source))return $m[0];
          return str_replace("'none'",'', $m[0]).' '.$source;
        },$policy);
      } else {
        $fallback='';
        if(preg_match('/(?:^|;\s*)child-src\s+([^;]*)/',$policy,$match)
          ||preg_match('/(?:^|;\s*)default-src\s+([^;]*)/',$policy,$match))$fallback=trim(str_replace("'none'",'', $match[1]));
        $policy.='; frame-src '.($fallback!==''?$fallback.' ':'').$source;
      }
    }
    if($notifications){
      // Home is a pre-existing authenticated route. No external connection sources.
      $source='https://office-test.brebobv.nl/office-test/';
      $pattern='/(?:^|;\s*)connect-src\s+([^;]*)/';
      if(preg_match($pattern,$policy)){
        $policy=preg_replace_callback($pattern,static function($m)use($source){
          if(str_contains($m[1],"'self'")||str_contains($m[1],$source))return $m[0];
          return str_replace("'none'",'', $m[0]).' '.$source;
        },$policy);
      }else{
        $fallback='';
        if(preg_match('/(?:^|;\s*)default-src\s+([^;]*)/',$policy,$match))$fallback=trim(str_replace("'none'",'', $match[1]));
        $policy.='; connect-src '.($fallback!==''?$fallback.' ':'').$source;
      }
    }
    // Retain the exact shared-script hash for existing inline consumers.
    $hash="'sha256-".base64_encode(hash('sha256',self::script(),true))."'";
    foreach (['script-src','script-src-elem'] as $directive) {
      $pattern='/(?:^|;\s*)'.preg_quote($directive,'/').'\s+([^;]*)/';
      $policy=preg_replace_callback($pattern,static fn($m)=>str_contains($m[1],$hash)?$m[0]:$m[0].' '.$hash,$policy);
    }
    return $policy;
  }
}
