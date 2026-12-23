<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

final class OfficePersonnelActivationForm
{
    public static function render(
        string $token,
        string $csrf,
        string $message = ''
    ): string {
        $e = static fn(string $value): string =>
            htmlspecialchars(
                $value,
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );

        $html = '<!doctype html>'
            .'<html lang="nl">'
            .'<head>'
            .'<meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="referrer" content="no-referrer">'
            .'<title>CompanyControl - Account activeren</title>'
            .'</head><body><main>'
            .'<h1>CompanyControl</h1>'
            .'<h2>Gebruikersaccount activeren</h2>'
            .'<p>Stel uw persoonlijke wachtwoord in.</p>';

        if ($message !== '') {
            $html .= '<p role="alert">'.$e($message).'</p>';
        }

        if (!preg_match('/\A[a-f0-9]{64}\z/D',$token)) {
            return $html
                .'<p>Deze uitnodiging is ongeldig.</p>'
                .'</main></body></html>';
        }

        return $html
            .'<form method="post" action="/office-test/account-activeren">'
            .'<input type="hidden" name="token" value="'.$e($token).'">'
            .'<input type="hidden" name="csrf_token" value="'.$e($csrf).'">'
            .'<p><label for="password">Nieuw wachtwoord</label></p>'
            .'<input id="password" name="password" type="password" '
            .'autocomplete="new-password" minlength="12" maxlength="72" required>'
            .'<p><label for="confirmation">Herhaal wachtwoord</label></p>'
            .'<input id="confirmation" name="confirmation" type="password" '
            .'autocomplete="new-password" minlength="12" maxlength="72" required>'
            .'<p>Gebruik minimaal 12 tekens. Deel uw wachtwoord met niemand.</p>'
            .'<button type="submit">Account activeren</button>'
            .'</form></main></body></html>';
    }
}
