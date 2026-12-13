<?php
declare(strict_types=1);

namespace Brebo\Office\Intake;

/** Shared presentation of the approved CompanyControl artwork on Office-test. */
final class OfficeBrand
{
    public static function image(): string
    {
        return '<span class="office-companycontrol-logo"><img src="/office-test/assets/companycontrol-logo.png" alt="CompanyControl" width="2172" height="724" decoding="sync"></span>';
    }

    public static function homeLink(): string
    {
        return '<a class="office-brand office-companycontrol-brand" href="/office-test/" aria-label="CompanyControl Sandbox — Mijn werkplek">' . self::image() . '<span class="office-sandbox-wordmark">Sandbox</span></a>';
    }

    public static function icon(): string
    {
        return '<link rel="icon" type="image/svg+xml" href="/office-test/assets/companycontrol-mark.svg">';
    }
}
