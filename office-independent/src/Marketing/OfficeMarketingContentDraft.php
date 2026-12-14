<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Content validation only; persistence, resource access and release are separate. */
final class OfficeMarketingContentDraft
{
    public const TYPES = [
        'website' => 'Webtekst en SEO',
        'website_project' => 'Websiteproject',
        'google_ads' => 'Google Ads',
        'social' => 'Social media',
        'annual_plan' => 'Intern marketingjaarplan',
    ];

    public const SOCIAL_PLATFORMS = [
        'linkedin' => 'LinkedIn',
        'facebook' => 'Facebook',
        'instagram' => 'Instagram',
    ];

    private const TEXT_FIELDS = [
        'title' => [160, 'Titel'],
        'campaign' => [255, 'Campagne'],
        'audience' => [1000, 'Doelgroep'],
        'goal' => [1000, 'Doel'],
        'source_facts' => [12000, 'Bronfeiten'],
        'source_reference' => [500, 'Bronverwijzing'],
        'instruction' => [2000, 'Redactieopdracht'],
        'body' => [20000, 'Concepttekst'],
        'seo_title' => [200, 'SEO-titel'],
        'meta_description' => [500, 'Metaomschrijving'],
        'page_slug' => [150, 'Paginapad'],
        'landing_url' => [2000, 'Landingspagina'],
        'cta' => [120, 'Oproep tot actie'],
        'keywords' => [3000, 'Zoekwoorden'],
        'negative_keywords' => [3000, 'Uitsluitingszoekwoorden'],
        'region' => [255, 'Regio'],
        'media_reference' => [500, 'Mediareferentie'],
        'alt_text' => [500, 'Alternatieve tekst'],
    ];

    private const SINGLE_LINE = [
        'title', 'campaign', 'seo_title', 'meta_description', 'page_slug',
        'landing_url', 'cta', 'region', 'media_reference', 'alt_text',
    ];

    /** Editor-only retention after invalid input; never use these values for persistence. */
    public static function formValues(array $input): array
    {
        $scalar = static fn(mixed $value, string $default = ''): string => is_scalar($value) ? (string)$value : $default;
        $values = ['content_type' => $scalar($input['content_type'] ?? 'website', 'website')];
        foreach (self::TEXT_FIELDS as $key => $_) $values[$key] = $scalar($input[$key] ?? '');
        $values['project_id'] = $scalar($input['project_id'] ?? '');
        foreach (['headlines', 'descriptions'] as $key) {
            $raw = $input[$key] ?? [];
            if (is_string($raw)) $raw = preg_split('/\r\n|\r|\n/', $raw);
            if (!is_array($raw)) $raw = [$raw];
            $values[$key] = array_values(array_map($scalar, $raw));
        }
        foreach (['budget_daily_eur', 'budget_cap_eur', 'start_date', 'end_date', 'scheduled_at'] as $key) {
            $values[$key] = $scalar($input[$key] ?? '');
        }
        $values['social_platform'] = $scalar($input['social_platform'] ?? 'linkedin', 'linkedin');
        if ($values['content_type'] === 'annual_plan') {
            require_once __DIR__.'/OfficeMarketingAnnualPlan.php';
            foreach (OfficeMarketingAnnualPlan::FIELDS as $key => $_) $values[$key] = $scalar($input[$key] ?? '');
        }
        return $values;
    }

    /** Return the complete content whitelist. Unknown form/control keys never enter a draft. */
    public static function validate(array $input): array
    {
        $type = $input['content_type'] ?? 'website';
        if (!is_string($type) || !isset(self::TYPES[$type])) {
            throw new InvalidArgumentException('Kies een geldig inhoudstype.');
        }
        $draft = ['content_type' => $type];
        foreach (self::TEXT_FIELDS as $key => [$limit, $label]) {
            $value = $input[$key] ?? '';
            if (!is_string($value)) {
                throw new InvalidArgumentException($label.' moet tekst zijn.');
            }
            self::validText($value, $label);
            if (in_array($key, self::SINGLE_LINE, true) && preg_match('/[\r\n\t]/', $value)) {
                throw new InvalidArgumentException($label.' moet op één regel staan.');
            }
            if (self::length($value) > $limit) {
                throw new InvalidArgumentException($label.' mag maximaal '.$limit.' tekens bevatten.');
            }
            // In particular, campaign is an exact CRM key: retain "0" and edge spaces.
            $draft[$key] = $value;
        }
        $draft['project_id'] = self::projectId($input['project_id'] ?? null);
        $draft['headlines'] = self::lines($input['headlines'] ?? [], 15, 30, 'Advertentiekoppen');
        $draft['descriptions'] = self::lines($input['descriptions'] ?? [], 4, 90, 'Advertentieomschrijvingen');

        $url = $draft['landing_url'];
        if ($url !== '') {
            $parts = parse_url($url);
            if ($parts === false || filter_var($url, FILTER_VALIDATE_URL) === false
                || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
                || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
                throw new InvalidArgumentException('Gebruik een volledige HTTPS-landingspagina zonder gebruikersnaam of wachtwoord.');
            }
        }

        foreach (['budget_daily_eur' => 'Gepland dagbudget', 'budget_cap_eur' => 'Gepland maximumbudget'] as $key => $label) {
            $draft[$key] = self::money($input[$key] ?? '', $label);
        }
        foreach (['start_date' => 'Begindatum', 'end_date' => 'Einddatum'] as $key => $label) {
            $draft[$key] = self::date($input[$key] ?? '', $label);
        }
        if ($draft['start_date'] !== '' && $draft['end_date'] !== ''
            && strcmp($draft['start_date'], $draft['end_date']) > 0) {
            throw new InvalidArgumentException('De einddatum mag niet vóór de begindatum liggen.');
        }

        $platform = $input['social_platform'] ?? 'linkedin';
        if (!is_string($platform) || !isset(self::SOCIAL_PLATFORMS[$platform])) {
            throw new InvalidArgumentException('Kies een geldig socialmediakanaal.');
        }
        $draft['social_platform'] = $platform;
        $scheduled = $input['scheduled_at'] ?? '';
        if (!is_string($scheduled)) {
            throw new InvalidArgumentException('Het geplande redactiemoment moet een lokale datum en tijd zijn.');
        }
        if ($scheduled !== '') {
            if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D', $scheduled)) {
                throw new InvalidArgumentException('Gebruik voor het redactiemoment JJJJ-MM-DDThh:mm.');
            }
            $moment = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $scheduled, new DateTimeZone('Europe/Amsterdam'));
            $errors = DateTimeImmutable::getLastErrors();
            if (!$moment || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
                || $moment->format('Y-m-d\TH:i') !== $scheduled || substr($scheduled, 0, 4) === '0000') {
                throw new InvalidArgumentException('Het redactiemoment bestaat niet in de tijdzone Europe/Amsterdam.');
            }
        }
        $draft['scheduled_at'] = $scheduled;
        if ($type === 'annual_plan') {
            require_once __DIR__.'/OfficeMarketingAnnualPlan.php';
            if ($draft['project_id'] !== null) throw new InvalidArgumentException('Een intern merkjaarplan heeft geen projectkoppeling.');
            $draft += OfficeMarketingAnnualPlan::normalize($input);
        }
        return $draft;
    }

    /** Missing editorial evidence/content prevents approval, not saving a partial draft. */
    public static function reviewErrors(array $input): array
    {
        try {
            $draft = self::validate($input);
        } catch (InvalidArgumentException $error) {
            return [$error->getMessage()];
        }
        $errors = [];
        foreach (['title' => 'Vul een titel in.', 'source_facts' => 'Leg de controleerbare bronfeiten vast.',
            'source_reference' => 'Voeg een herleidbare bronverwijzing toe.'] as $key => $message) {
            if (trim($draft[$key]) === '') $errors[] = $message;
        }
        if ($draft['content_type'] === 'annual_plan') {
            return array_merge($errors, OfficeMarketingAnnualPlan::reviewErrors($draft));
        }
        if ($draft['content_type'] === 'website_project' && $draft['project_id'] === null) {
            $errors[] = 'Koppel het websiteproject aan een bestaand Office-project.';
        }
        if ($draft['content_type'] === 'google_ads') {
            if (count($draft['headlines']) < 3) $errors[] = 'Voeg minimaal drie advertentiekoppen toe.';
            if (count($draft['descriptions']) < 2) $errors[] = 'Voeg minimaal twee advertentieomschrijvingen toe.';
            foreach (['landing_url' => 'Voeg een HTTPS-landingspagina toe.', 'goal' => 'Beschrijf het campagnedoel.',
                'region' => 'Vul het beoogde geografische bereik in.'] as $key => $message) {
                if (trim($draft[$key]) === '') $errors[] = $message;
            }
            if ($draft['budget_daily_eur'] === '' || $draft['budget_daily_eur'] === '0.00') {
                $errors[] = 'Vul een positief gepland dagbudget in.';
            }
            if ($draft['budget_cap_eur'] !== '' && ($draft['budget_cap_eur'] === '0.00'
                || ($draft['budget_daily_eur'] !== '' && self::compareMoney($draft['budget_daily_eur'], $draft['budget_cap_eur']) > 0))) {
                $errors[] = 'Het geplande maximumbudget moet positief zijn en minimaal het dagbudget dekken.';
            }
        } elseif (trim($draft['body']) === '') {
            $errors[] = 'Voeg de te beoordelen publicatietekst toe.';
        }
        if (trim($draft['media_reference']) !== '' && trim($draft['alt_text']) === '') {
            $errors[] = 'Beschrijf de geselecteerde media met alternatieve tekst.';
        }
        return $errors;
    }

    public static function length(string $value): int
    {
        return mb_strlen($value, 'UTF-8');
    }

    private static function validText(string $value, string $label): void
    {
        if (preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException($label.' bevat ongeldige tekst of besturingstekens.');
        }
    }

    private static function projectId(mixed $value): ?int
    {
        if ($value === null || $value === '') return null;
        if (is_int($value)) {
            if ($value > 0) return $value;
        } elseif (is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value)) {
            $maximum = (string)PHP_INT_MAX;
            if (strlen($value) < strlen($maximum) || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) <= 0)) {
                return (int)$value;
            }
        }
        throw new InvalidArgumentException('Gebruik een canoniek positief projectnummer.');
    }

    private static function lines(mixed $value, int $maximum, int $length, string $label): array
    {
        if (is_string($value)) {
            self::validText($value, $label);
            $value = preg_split('/\r\n|\r|\n/', $value);
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException($label.' moeten tekstregels zijn.');
        }
        $lines = [];
        foreach ($value as $line) {
            if (!is_string($line)) throw new InvalidArgumentException($label.' bevatten een ongeldige tekstregel.');
            self::validText($line, $label);
            if (preg_match('/[\r\n\t]/', $line)) throw new InvalidArgumentException($label.' moeten afzonderlijke regels zijn.');
            $line = trim($line);
            if ($line === '') continue;
            if (self::length($line) > $length) {
                throw new InvalidArgumentException($label.': iedere regel mag maximaal '.$length.' tekens bevatten.');
            }
            $lines[] = $line;
        }
        if (count($lines) > $maximum) throw new InvalidArgumentException($label.' mogen maximaal '.$maximum.' regels bevatten.');
        return $lines;
    }

    private static function money(mixed $value, string $label): string
    {
        if (!is_string($value)) throw new InvalidArgumentException($label.' moet als decimaal bedrag worden ingevoerd.');
        if ($value === '') return '';
        if (!preg_match('/^[0-9]{1,12}(?:[.,][0-9]{1,2})?$/D', $value)) {
            throw new InvalidArgumentException($label.': gebruik een niet-negatief bedrag met maximaal twaalf cijfers vóór en twee cijfers na het decimaalteken.');
        }
        $parts = explode('.', str_replace(',', '.', $value), 2);
        $whole = ltrim($parts[0], '0');
        return ($whole === '' ? '0' : $whole).'.'.str_pad($parts[1] ?? '', 2, '0');
    }

    private static function compareMoney(string $left, string $right): int
    {
        $left = ltrim(str_replace('.', '', $left), '0');
        $right = ltrim(str_replace('.', '', $right), '0');
        return strlen($left) === strlen($right) ? strcmp($left, $right) : strlen($left) <=> strlen($right);
    }

    private static function date(mixed $value, string $label): string
    {
        if (!is_string($value)) throw new InvalidArgumentException($label.' moet een datum zijn.');
        if ($value === '') return '';
        if (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            throw new InvalidArgumentException($label.': gebruik een geldige datum in de vorm JJJJ-MM-DD.');
        }
        return $value;
    }
}
