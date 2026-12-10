<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

/** Inner page content. The shared Marketing layout supplies main, heading and navigation. */
final class OfficeMarketingMonitoringView
{
    private static function h(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function status(array $check): string
    {
        return match ($check['state'] ?? '') {
            'ok' => 'Reageert', 'redirect' => 'Doorverwijzing', 'http_error' => 'HTTP-fout',
            default => 'Niet vastgesteld',
        };
    }

    private static function note(array $check): string
    {
        $error = match ($check['error_code'] ?? '') {
            'dns_failed' => 'Het websiteadres kon niet worden vastgesteld. Probeer de controle later opnieuw.',
            'blocked_address' => 'Het websiteadres kon niet veilig worden gecontroleerd. Laat technisch beheer de domeinverwijzing nakijken.',
            'timeout' => 'De website gaf binnen de ingestelde wachttijd geen volledige reactie.',
            'body_limit', 'header_limit' => 'De reactie overschrijdt de leeslimiet. De inhoud is niet beoordeeld.',
            'transport_unavailable' => 'De websitecontrole is op dit moment niet beschikbaar.',
            'transport_failed' => 'De reactie kon niet volledig worden opgehaald. De toestand van de website is niet vastgesteld.',
            default => null,
        };
        if ($error !== null) return $error;
        return match ($check['state'] ?? '') {
            'ok' => 'Dit adres gaf tijdens deze controle een succesvolle HTTP-reactie.',
            'redirect' => 'Dit adres verwijst door. De controle heeft de doorverwijzing niet gevolgd.',
            'http_error' => 'De webserver gaf een foutcode terug. Controleer dit adres met technisch beheer.',
            default => 'Er is geen bruikbare reactie beschikbaar.',
        };
    }

    private static function contentNote(array $check): string
    {
        return match ($check['content_state'] ?? '') {
            'unexpected_content' => 'De ontvangen inhoud heeft niet het verwachte documenttype.',
            'invalid_xml' => 'Er is geen bruikbare sitemap of sitemapindex ontvangen.',
            'limited' => 'De inhoud is te groot om binnen deze controle te beoordelen.',
            default => 'De inhoud kon bij deze controle niet worden beoordeeld.',
        };
    }

    private static function date(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return 'Tijd niet beschikbaar';
        }
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('Europe/Amsterdam'))->format('d-m-Y H:i:s T');
        } catch (\Throwable) {
            return 'Tijd niet beschikbaar';
        }
    }

    private static function metric(string $key, string $label, string $value, string $note, bool $available): string
    {
        return '<article class="mk-kpi" data-metric="'.self::h($key).'" data-data-state="'.($available ? 'available' : 'unavailable').'">'
            .'<span class="mk-kpi-label">'.self::h($label).'</span><strong class="mk-kpi-value">'.self::h($value).'</strong>'
            .'<p class="mk-kpi-note">'.self::h($note).'</p></article>';
    }

    private static function field(string $label, string $value, ?string $note = null): string
    {
        return '<li class="mk-breakdown-row"><div class="mk-row-heading"><strong>'.self::h($label).'</strong></div>'
            .'<p>'.self::h($value).'</p>'.($note === null ? '' : '<p class="mk-note">'.self::h($note).'</p>').'</li>';
    }

    /** All observations are escaped; only the fixed site and literal internal routes become links. */
    public static function render(?array $result, array $options = []): string
    {
        $url = $options['url'] ?? static fn(string $path): string => '/office-test/'.ltrim($path, '/');
        if (!is_callable($url)) throw new \InvalidArgumentException('Marketing route formatter is required.');
        $html = '';
        if (is_string($options['error'] ?? null) && $options['error'] !== '') {
            $html .= '<div class="mk-notice" role="alert">'.self::h($options['error']).'</div>';
        }
        $html .= '<section class="mk-panel" aria-labelledby="mk-monitor-action"><h2 id="mk-monitor-action">Handmatige websitecontrole</h2>'
            .'<p>Controleer de startpagina van <a href="https://brebobv.nl/" target="_blank" rel="noopener noreferrer">brebobv.nl</a>, robots.txt en sitemap.xml. '
            .'Bekijk de reactie van de website en de belangrijkste paginavelden voor zoekmachines.</p>'
            .'<form class="mk-actions" method="post" action="'.self::h($url('marketing/monitoring')).'">'
            .'<input type="hidden" name="csrf" value="'.self::h($options['csrf'] ?? '').'">'
            .'<button type="submit" name="action" value="check">Website nu controleren</button></form>'
            .'<p class="mk-note">De controle is een momentopname. Automatische monitoring en historie zijn nog niet actief.</p></section>';
        if ($result === null) {
            return $html.'<section class="mk-notice" role="status" data-monitor-state="not_checked">'
                .'<h2>Nog niet gecontroleerd in deze sessie</h2><p>Start de handmatige controle om de bereikbaarheid en paginavelden te bekijken.</p></section>';
        }

        $checks = is_array($result['checks'] ?? null) ? $result['checks'] : [];
        $home = is_array($checks['home'] ?? null) ? $checks['home'] : [];
        $details = ($home['content_state'] ?? '') === 'available' && is_array($home['details'] ?? null) ? $home['details'] : null;
        $status = is_int($home['http_status'] ?? null) ? (string)$home['http_status'] : 'Onbekend';
        $elapsed = is_int($home['response_time_ms'] ?? null) ? number_format($home['response_time_ms'], 0, ',', '.').' ms' : 'Onbekend';
        $html .= '<section class="mk-overview" aria-labelledby="mk-monitor-observation"><div class="mk-section-heading"><div>'
            .'<h2 id="mk-monitor-observation">Resultaat van de controle</h2><p>Gecontroleerd op '.self::h(self::date($result['checked_at'] ?? null)).'.</p>'
            .'</div></div><div class="mk-kpis">'
            .self::metric('website-response', 'Startpagina', self::status($home), self::note($home), ($home['state'] ?? 'unavailable') !== 'unavailable')
            .self::metric('website-http', 'HTTP-status', $status, 'Reactie op https://brebobv.nl/. Doorverwijzingen worden niet gevolgd.', $status !== 'Onbekend')
            .self::metric('website-time', 'Responstijd', $elapsed, 'Tijd voor deze aanvraag; dit is geen meting van de volledige laadtijd in een browser.', $elapsed !== 'Onbekend')
            .self::metric('website-fields', 'Paginavelden', $details === null ? 'Niet beoordeeld' : 'Gelezen',
                $details === null ? self::contentNote($home) : 'Titel, omschrijving, H1, canonical en indexeerinstructies uit de ontvangen startpagina.', $details !== null)
            .'</div></section>';

        $html .= '<section class="mk-panel" aria-labelledby="mk-monitor-page-fields"><h2 id="mk-monitor-page-fields">Paginavelden en indexeerbaarheid</h2>'
            .'<p class="mk-muted">Dit zijn inhouds- en configuratiecontroles. Zoekposities, bezoekers en advertentieresultaten vragen een eigen meetbron.</p>';
        if ($details === null) {
            $html .= '<p class="mk-empty">'.self::h(self::contentNote($home)).' Er worden geen ontbrekende velden of SEO-resultaten verondersteld.</p>';
        } else {
            $h1Count = (int)($details['h1_count'] ?? 0);
            $examples = array_filter(is_array($details['h1_examples'] ?? null) ? $details['h1_examples'] : [], 'is_string');
            $canonicalCount = (int)($details['canonical_count'] ?? 0);
            $html .= '<ul class="mk-breakdown-list">'
                .self::field('Paginatitel', (string)($details['title'] ?? 'Ontbreekt'))
                .self::field('Meta-omschrijving', (string)($details['meta_description'] ?? 'Ontbreekt'))
                .self::field('H1-koppen', $h1Count.' gevonden', $examples === [] ? null : implode(' · ', $examples))
                .self::field('Canonical', (string)($details['canonical'] ?? 'Ontbreekt'),
                    $canonicalCount > 1 ? $canonicalCount.' canonical-verwijzingen gevonden; controleer welke verwijzing bedoeld is.' : 'Deze verwijzing is gelezen, niet bezocht.')
                .self::field('Robots-metatag', (string)($details['robots_meta'] ?? 'Geen robots-metatag gevonden'))
                .self::field('X-Robots-Tag', (string)($details['x_robots_tag'] ?? 'Geen X-Robots-Tag gevonden'))
                .self::field('Indexeerinstructie', ($details['noindex_found'] ?? false) === true ? 'noindex of none gevonden' : 'Geen noindex of none gevonden',
                    'Dit is een waarneming van de pagina-instructies; het bewijst niet of zoekmachines de pagina hebben geïndexeerd.')
                .'</ul>';
        }
        $html .= '</section><div class="mk-breakdowns">';
        foreach (['robots' => 'robots.txt', 'sitemap' => 'sitemap.xml'] as $key => $label) {
            $check = is_array($checks[$key] ?? null) ? $checks[$key] : [];
            $observations = ($check['content_state'] ?? '') === 'available' && is_array($check['details'] ?? null) ? $check['details'] : null;
            $html .= '<section class="mk-panel" data-website-check="'.self::h($key).'"><h2>'.self::h($label).'</h2>'
                .'<p><strong>'.self::h(self::status($check)).'</strong>'
                .(is_int($check['http_status'] ?? null) ? ' · HTTP '.(int)$check['http_status'] : ' · HTTP-status onbekend').'</p>'
                .'<p class="mk-muted">'.self::h(self::note($check)).'</p>';
            if ($observations === null) {
                $html .= '<p class="mk-empty">'.self::h(self::contentNote($check)).'</p>';
            } elseif ($key === 'robots') {
                $rootRules = (int)($observations['root_disallow_rules'] ?? 0);
                $html .= '<p>'.(int)($observations['sitemap_declarations'] ?? 0).' sitemap-verwijzingen gevonden.</p><p>'
                    .($rootRules > 0 ? $rootRules.' regels met Disallow: / gevonden. Controleer op welke crawlers deze regels van toepassing zijn.'
                        : 'Geen regel met Disallow: / gevonden. Andere toegangsregels kunnen wel van toepassing zijn.').'</p>';
            } else {
                $html .= '<p>'.(($observations['kind'] ?? '') === 'sitemapindex' ? 'Sitemapindex met ' : 'Sitemap met ')
                    .(int)($observations['entry_count'] ?? 0).(($observations['kind'] ?? '') === 'sitemapindex' ? ' sitemap-verwijzingen.' : ' URL-vermeldingen.').'</p>'
                    .'<p class="mk-note">Verwijzingen worden niet gevolgd. Vermelding in een sitemap bewijst geen indexatie.</p>';
            }
            $html .= '<p class="mk-note">Gecontroleerd: '.self::h(self::date($check['checked_at'] ?? null))
                .(is_int($check['response_time_ms'] ?? null) ? ' · '.number_format($check['response_time_ms'], 0, ',', '.').' ms' : '').'.</p></section>';
        }
        return $html.'</div>';
    }
}
