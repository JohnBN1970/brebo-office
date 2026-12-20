<?php
declare(strict_types=1);
namespace Brebo\Office\Intake;
final class WebsiteOfficeLoginFormRenderer {
  public function render(string $csrf,bool $error): string {
    $action=htmlspecialchars(OfficeMount::route('inloggen'),ENT_QUOTES,'UTF-8');
    $token=htmlspecialchars($csrf,ENT_QUOTES,'UTF-8');
    $message=$error?'<p role="alert">Ongeldige aanmeldgegevens.</p>':'';
    $form='<form method="post" action="'.$action.'"><input type="hidden" name="csrf_token" value="'.$token.'"><label>Gebruikersnaam <input name="username" autocomplete="username" required></label><label>Wachtwoord <input name="password" type="password" autocomplete="current-password" required></label><button type="submit">Aanmelden</button></form>';
    if (!OfficeMount::isTest()) {
      if (getenv('OFFICE_PRODUCTION_PASSWORD_RESET_ENABLED') === 'enabled'
          && getenv('OFFICE_PRODUCTION_RUNTIME_ENABLED') === 'enabled'
          && getenv('OFFICE_PRODUCTION_RECOVERY_QUEUE_VERIFIED') === 'enabled') {
        $form .= '<p><a href="/office/wachtwoord-vergeten">Wachtwoord vergeten?</a></p>';
      }
      return '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>BREBO Office - aanmelden</title></head><body><main><h1>BREBO Office</h1>'.$message.$form.'</main></body></html>';
    }
    require_once __DIR__.'/OfficeBrand.php';
    return '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>CompanyControl Sandbox — aanmelden</title>'.OfficeBrand::icon().'<link rel="stylesheet" href="/office-test/assets/office-navigation.css"></head><body class="office-login-page"><main class="office-login-card"><header>'.OfficeBrand::image().'<p class="office-login-environment">CompanyControl Sandbox · TESTOMGEVING</p><p class="office-login-tagline">Alles verbonden.<br>Alles onder controle.</p></header><h1>Aanmelden</h1>'.$message.$form.'<label class="office-login-motion-control"><input id="office-login-motion-paused" type="checkbox"> Animatie stilzetten</label></main></body></html>';
  }
}
