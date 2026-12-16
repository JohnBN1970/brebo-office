<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

/** Inner HTML for the authorized Marketing workspace; no forms or API calls. */
final class OfficeMarketingTwelveBuildView
{
    /**
     * The controller supplies the native mount-aware URL builder and the existing
     * intake-link capability. Target CRM controllers still enforce their rights.
     */
    public static function render(array $data, array $options = []): string
    {
        $url = $options['url'] ?? static function (string $path, array $query = []): string {
            return '/office-test/'.ltrim($path, '/')
                .($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        };
        if (!is_callable($url)) throw new \InvalidArgumentException('Marketing route formatter is required.');
        $intake = is_array($data['intake'] ?? null) ? $data['intake'] : [];
        $available = ($intake['available'] ?? false) === true;
        $state = !$available ? 'unavailable' : (($intake['requests'] ?? null) === 0 ? 'empty' : 'available');

        $html = '<p class="mk-actions"><a href="'
            .self::h($url('crm/aanvragen', ['weergave' => 'lijst', 'resultaten' => 'alle'])).'">CRM-leads bekijken</a></p>';

        $providerSync = $options['provider_sync'] ?? null;
        if (is_array($providerSync)) {
            require_once __DIR__.'/OfficeMarketingTwelveBuildSyncProjection.php';
            $html .= OfficeMarketingTwelveBuildSyncProjection::render($providerSync);
        }

        // Stored records alone are not evidence of working credentials or sync.
        if (($providerSync['state'] ?? null) !== 'synced') $html .= '<section class="mk-notice" role="status" data-integration-state="unverified">'
            .'<h2>Koppeling nog niet geverifieerd</h2>'
            .'<p>De actuele instellingen, API-verbinding en laatste synchronisatie zijn nog niet vastgesteld. Opgeslagen aanvragen worden hieronder afzonderlijk getoond.</p>'
            .'<dl class="mk-lead-meta"><div><dt>Eigenaar</dt><dd>Marketing</dd></div>'
            .'<div><dt>API-status</dt><dd>Nog niet geverifieerd</dd></div>'
            .'<div><dt>Laatste synchronisatie</dt><dd>Nog niet vastgesteld</dd></div></dl></section>';

        $html .= '<section class="mk-panel" aria-labelledby="mk-twelvebuild-flow"><h2 id="mk-twelvebuild-flow">Van aanvraag naar opvolging</h2>'
            .'<ol><li><strong>Ontvangen.</strong> Een uitnodiging wordt zichtbaar zodra deze als aanvraag in CompanyControl is opgeslagen.</li>'
            .'<li><strong>Beoordelen en koppelen.</strong> Controleer inhoud, discipline en identiteit voordat je een bestaande CRM-lead koppelt.</li>'
            .'<li><strong>Opvolgen in CRM.</strong> Open de gecontroleerde lead voor behandeling en eventuele dealvorming.</li></ol></section>';

        $html .= '<section class="mk-overview" aria-labelledby="mk-twelvebuild-counts"><div class="mk-section-heading"><div>'
            .'<h2 id="mk-twelvebuild-counts">Opgeslagen 12Build-aanvragen</h2>'
            .'<p>Alle ontvangen registraties in CompanyControl. Een aanvraag telt pas als gekoppeld wanneer een gecontroleerde koppeling naar een bestaande lead is vastgelegd.</p>'
            .'</div></div><div class="mk-kpis">';
        foreach ([
            ['requests', 'Ontvangen aanvragen', 'Opgeslagen intake, over alle ontvangstjaren.'],
            ['linked_requests', 'Gecontroleerd gekoppeld', 'Aanvragen met een bewezen koppeling naar een lead.'],
            ['unlinked_requests', 'Nog niet gekoppeld', 'Aanvragen zonder bewezen CRM-koppeling.'],
            ['linked_leads', 'Afzonderlijke leads', 'Meerdere aanvragen kunnen bij dezelfde lead horen.'],
        ] as [$key, $label, $note]) {
            $value = $available ? ($intake[$key] ?? null) : null;
            $html .= '<article class="mk-kpi" data-metric="'.self::h($key).'" data-data-state="'.$state.'">'
                .'<span class="mk-kpi-label">'.self::h($label).'</span><strong class="mk-kpi-value">'.self::count($value).'</strong>'
                .'<p class="mk-kpi-note">'.self::h($note).'</p></article>';
        }
        $html .= '</div></section>';

        $html .= '<section class="mk-panel mk-intake" aria-labelledby="mk-twelvebuild-recent"><h2 id="mk-twelvebuild-recent">Recente aanvragen</h2>';
        if (!$available) {
            return $html.'<p class="mk-empty">De opgeslagen intakegegevens zijn op dit moment niet beschikbaar. Aantallen en koppelingen kunnen daarom nog niet worden getoond.</p></section>';
        }
        if (($intake['legacy_requests'] ?? 0) > 0) {
            $html .= '<p class="mk-note">'.self::count($intake['legacy_requests']).' aanvragen hebben het historische bronlabel 12build. Deze registraties worden alleen ter inzage getoond.</p>';
        }
        $requests = is_array($intake['recent_requests'] ?? null) ? $intake['recent_requests'] : [];
        if ($requests === []) {
            return $html.'<p class="mk-empty">Er zijn nog geen opgeslagen 12Build-aanvragen.</p></section>';
        }
        $html .= '<p class="mk-muted">De twintig meest recent opgeslagen aanvragen. De ontvangstdatum is geen bevestiging van een geslaagde API-synchronisatie.</p><ol class="mk-intake-list">';
        foreach (array_slice($requests, 0, 20) as $request) {
            if (!is_array($request)) continue;
            $id = (int)($request['id'] ?? 0);
            $source = (string)($request['source'] ?? '');
            if ($id < 1 || !in_array($source, ['twelvebuild', '12build'], true)) continue;
            $legacy = $source === '12build';
            $reference = (string)($request['source_request_id'] ?? '');
            $status = (string)($request['status'] ?? '');
            $statusLabel = $status === 'received' ? 'Ontvangen' : ($status === '' ? 'Niet vastgelegd' : $status);
            $html .= '<li data-intake-id="'.$id.'"><div class="mk-row-heading"><strong>Aanvraag #'.$id.'</strong>'
                .'<span>'.self::h(self::date($request['received_at'] ?? '')).'</span></div><dl class="mk-lead-meta">'
                .'<div><dt>Externe aanvraagreferentie</dt><dd>'.self::h($reference === '' ? 'Niet vastgelegd' : $reference).'</dd></div>'
                .'<div><dt>Bron</dt><dd>'.($legacy ? '12Build · historisch bronlabel 12build' : '12Build · twelvebuild').'</dd></div>'
                .'<div><dt>Intakestatus</dt><dd>'.self::h($statusLabel).'</dd></div></dl>';
            $leadId = (int)($request['lead_id'] ?? 0);
            if ($leadId > 0) {
                $html .= '<a href="'.self::h($url('crm/aanvragen/detail', ['id' => $leadId])).'">Gekoppelde lead #'.$leadId.' openen</a>';
            } elseif (!$legacy && ($options['can_link_intake'] ?? false) === true) {
                $html .= '<p class="mk-note">Nog niet aan een lead gekoppeld.</p><a href="'
                    .self::h($url('crm/aanvragen/intake-koppelen', ['intake_id' => $id])).'">Aanvraag beoordelen en gecontroleerd koppelen</a>';
            } else {
                $html .= '<p class="mk-note">Nog niet aan een lead gekoppeld.</p>';
            }
            $html .= '</li>';
        }
        return $html.'</ol></section>';
    }

    private static function h(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function count(mixed $value): string
    {
        return $value === null ? 'Niet beschikbaar' : number_format((int)$value, 0, ',', '.');
    }

    private static function date(mixed $value): string
    {
        $raw = (string)$value;
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T].*)?$/D', $raw, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            return 'Datum niet beschikbaar';
        }
        return $parts[3].'-'.$parts[2].'-'.$parts[1];
    }
}
