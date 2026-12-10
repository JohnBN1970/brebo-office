<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

require_once __DIR__.'/OfficeMarketingLayout.php';

/** Read-only presentation of an already authorized Marketing snapshot. */
final class OfficeMarketingWorkspaceView
{
    private static function h(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function count(mixed $value): string
    {
        return $value === null ? 'Niet beschikbaar' : number_format((int)$value, 0, ',', '.');
    }

    private static function percent(mixed $value): string
    {
        return $value === null || !is_numeric($value) || !is_finite((float)$value)
            ? 'Geen grondslag' : number_format((float)$value, 1, ',', '.').'%';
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

    private static function metric(string $key, string $label, string $value, string $note, string $state): string
    {
        return '<article class="mk-kpi" data-metric="'.self::h($key).'" data-data-state="'.self::h($state).'">'
            .'<span class="mk-kpi-label">'.self::h($label).'</span>'
            .'<strong class="mk-kpi-value">'.self::h($value).'</strong>'
            .'<p class="mk-kpi-note">'.self::h($note).'</p></article>';
    }

    /**
     * $data is OfficeMarketingWorkspaceReadModel::snapshot() output.
     * $options['url'] builds a trusted internal route from a literal path and query.
     * Capability options control links only; target controllers recheck permissions.
     * Every text value, form value and URL is escaped here, including source labels.
     */
    public static function render(array $data, array $options = []): string
    {
        $url = $options['url'] ?? static function (string $path, array $query = []): string {
            return '/office-test/'.ltrim($path, '/')
                .($query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        };
        if (!is_callable($url)) throw new \InvalidArgumentException('Marketing route formatter is required.');
        $available = ($data['available'] ?? false) === true;
        $year = (int)($data['year'] ?? 0);
        $filters = is_array($data['filters'] ?? null) ? $data['filters'] : [];
        $sourceCode = (string)($filters['source_code'] ?? '');
        $campaign = (string)($filters['campaign'] ?? '');
        $query = ['jaar' => $year];
        if ($sourceCode !== '') $query['bron'] = $sourceCode;
        if ($campaign !== '') $query['campagne'] = $campaign;
        $leadQuery = $query + ['weergave' => 'lijst', 'resultaten' => 'alle'];
        $newLeadQuery = array_diff_key($query, ['jaar' => true]);
        $sourceOptions = is_array($data['source_options'] ?? null) ? $data['source_options'] : [];
        // Historical reports may include an inactive source; new leads may not.
        $activeSelectedSource = false;
        foreach ($sourceOptions as $source) {
            if (($source['code'] ?? '') === $sourceCode && ($source['active'] ?? false) === true) {
                $activeSelectedSource = true;
                break;
            }
        }
        if (!$activeSelectedSource) unset($newLeadQuery['bron']);
        $campaignOptions = is_array($data['campaign_options'] ?? null) ? $data['campaign_options'] : [];
        $summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];

        $html = '<main class="office-marketing-page"><header class="mk-heading"><div>'
            .'<p class="mk-eyebrow">CompanyControl · Marketing</p><h1>Marketing</h1>'
            .'<p class="mk-intro">Content, campagnes, websiteprojecten en acquisitie op één plek. Bekijk welke bronnen leads opleveren en volg de opvolging in CRM.</p>'
            .'</div><div class="mk-actions"><a href="'.self::h($url('crm/aanvragen', $leadQuery)).'">Bekijk leads en resultaten</a>';
        if (($options['can_create_lead'] ?? false) === true) {
            $html .= '<a class="mk-link-button" href="'.self::h($url('crm/aanvragen/nieuw', $newLeadQuery)).'">Nieuwe lead</a>';
        }
        $html .= '</div></header>'.OfficeMarketingLayout::navigation('results', $url)
            .OfficeMarketingLayout::ownership($url);

        $html .= '<form class="mk-filters" method="get" action="'.self::h($url('marketing')).'" aria-label="Marketingfilters">'
            .'<label for="mk-year">Jaar ontvangen<input id="mk-year" name="jaar" type="number" min="1900" max="9998" step="1" inputmode="numeric" required value="'.$year.'"></label>'
            .'<label for="mk-source">Bron<select id="mk-source" name="bron"><option value="">Alle bronnen</option>';
        $selectedSourceFound = $sourceCode === '';
        foreach ($sourceOptions as $source) {
            $code = (string)($source['code'] ?? $source['source_code'] ?? '');
            if ($code === '') continue;
            $selected = $sourceCode === $code;
            $selectedSourceFound = $selectedSourceFound || $selected;
            $label = (string)($source['label'] ?? $code);
            if (isset($source['active']) && !(bool)$source['active']) $label .= ' (inactief)';
            $html .= '<option value="'.self::h($code).'"'.($selected ? ' selected' : '').'>'.self::h($label).'</option>';
        }
        if (!$selectedSourceFound) $html .= '<option value="'.self::h($sourceCode).'" selected>'.self::h($sourceCode).'</option>';
        $html .= '</select></label><label for="mk-campaign">Campagne<select id="mk-campaign" name="campagne"><option value="">Alle campagnes</option>';
        $selectedCampaignFound = $campaign === '';
        foreach ($campaignOptions as $option) {
            $value = is_array($option) ? (string)($option['campaign'] ?? '') : (string)$option;
            if ($value === '') continue;
            $selected = $campaign === $value;
            $selectedCampaignFound = $selectedCampaignFound || $selected;
            $html .= '<option value="'.self::h($value).'"'.($selected ? ' selected' : '').'>'.self::h($value).'</option>';
        }
        if (!$selectedCampaignFound) $html .= '<option value="'.self::h($campaign).'" selected>'.self::h($campaign).'</option>';
        $html .= '</select></label><div class="mk-filter-actions"><button type="submit">Toepassen</button>'
            .'<a href="'.self::h($url('marketing', ['jaar' => $year])).'">Wis bron en campagne</a></div></form>';

        if (!$available) {
            $html .= '<section class="mk-notice" role="status"><h2>Marketinggegevens niet beschikbaar</h2>'
                .'<p>De leadgegevens kunnen nu niet worden opgehaald. Er wordt daarom geen resultaat berekend.</p></section>';
        } elseif (($data['state'] ?? '') === 'empty') {
            $html .= '<section class="mk-notice" role="status"><h2>Geen leads in deze selectie</h2>'
                .'<p>Er zijn geen leads ontvangen die bij dit jaar, deze bron en deze campagne passen. Pas de filters aan om een andere selectie te bekijken.</p></section>';
        }
        if (($data['limited'] ?? false) === true) {
            $html .= '<p class="mk-notice" role="status">Niet alle bron- of campagneregels worden getoond. Verfijn de filters om meer detail te zien; de totalen omvatten de volledige selectie.</p>';
        }

        $value = static fn(string $key): mixed => $available ? ($summary[$key] ?? null) : null;
        $leads = $value('leads');
        $deals = $value('deals');
        $eligible = $value('eligible_leads');
        $converted = $value('converted_leads');
        $withoutCampaign = $value('without_campaign');
        $state = static fn(mixed $number): string => $number === null ? 'unavailable' : ((int)$number === 0 ? 'zero' : 'available');
        $conversionKnown = $available && $eligible !== null && $converted !== null;
        $conversion = $conversionKnown ? self::percent($value('conversion_percent')) : 'Niet beschikbaar';
        $conversionNote = !$conversionKnown ? 'De conversie kan nu niet worden bepaald.'
            : ((int)$eligible === 0 ? 'Geen geldige leads in de selectie; er is geen noemer voor een percentage.'
                : self::count($converted).' van '.self::count($eligible).' geldige leads met een bestaande deal. Junk telt niet mee.');
        $html .= '<section class="mk-overview" aria-labelledby="mk-overview-title"><div class="mk-section-heading">'
            .'<div><h2 id="mk-overview-title">Resultaat van de selectie</h2><p>Leads ontvangen in '.$year.'. De voortgang toont de huidige stand van deze leads.</p></div></div>'
            .'<div class="mk-kpis">'
            .self::metric('leads', 'Ontvangen leads', self::count($leads), $leads === null ? 'Leadgegevens niet beschikbaar.'
                : 'Inclusief '.self::count($summary['junk'] ?? 0).' als junk gemarkeerde leads.', $state($leads))
            .self::metric('deals', 'Gekoppelde deals', self::count($deals), $deals === null ? 'Dealgegevens niet beschikbaar.'
                : self::count($converted).' geldige leads zijn gekoppeld aan een bestaande deal.', $state($deals))
            .self::metric('conversion', 'Van lead naar deal', $conversion, $conversionNote,
                !$conversionKnown ? 'unavailable' : ((int)$eligible === 0 ? 'empty' : $state($converted)))
            .self::metric('without_campaign', 'Zonder campagnenaam', self::count($withoutCampaign), $withoutCampaign === null
                ? 'Campagnegegevens niet beschikbaar.' : 'Geldige leads zonder campagnenaam in CRM. Junk telt niet mee.', $state($withoutCampaign))
            .'</div></section>';

        $html .= '<div class="mk-breakdowns">'
            .self::breakdown('sources', 'Herkomst per bron', 'Vergelijk het aantal leads en hun conversie per vastgelegde bron.', $data['sources'] ?? [], $available, $query, $url)
            .self::breakdown('campaigns', 'Campagnes uit CRM', 'Dit zijn de campagnenamen die bij leads zijn ingevuld. Elke naam blijft als afzonderlijke groep zichtbaar.', $data['campaigns'] ?? [], $available, $query, $url)
            .'</div>';
        $html .= self::recentLeads($data['recent_leads'] ?? [], $available, $options, $leadQuery, $url);
        $html .= self::intake(is_array($data['intake'] ?? null) ? $data['intake'] : [], $year, $options, $url);

        if (($options['documents_available'] ?? false) === true || ($options['projects_available'] ?? false) === true) {
            $html .= '<section class="mk-panel" aria-labelledby="mk-material-title"><h2 id="mk-material-title">Materiaal en projectreferenties</h2><div class="mk-resource-links">';
            if (($options['documents_available'] ?? false) === true) {
                $html .= '<a href="'.self::h($url('documenten')).'"><strong>Documenten bekijken</strong>'
                    .'<span>Open de beschikbare documenten en ga door naar het bijbehorende projectdossier.</span></a>';
            }
            if (($options['projects_available'] ?? false) === true) {
                $html .= '<a href="'.self::h($url('projecten')).'"><strong>Projecten bekijken</strong>'
                    .'<span>Zoek een project waarvoor je toegang hebt en open de vastgelegde informatie en documenten.</span></a>';
            }
            $html .= '</div></section>';
        }
        return $html.'</main>';
    }

    private static function breakdown(string $kind, string $title, string $intro, array $rows, bool $available, array $query, callable $url): string
    {
        $html = '<section class="mk-panel" aria-labelledby="mk-'.$kind.'-title"><h2 id="mk-'.$kind.'-title">'.self::h($title).'</h2><p class="mk-muted">'.self::h($intro).'</p>';
        if (!$available) return $html.'<p class="mk-empty">Gegevens niet beschikbaar.</p></section>';
        if ($rows === []) return $html.'<p class="mk-empty">Geen leads in deze selectie.</p></section>';
        $html .= '<ol class="mk-breakdown-list">';
        foreach ($rows as $row) {
            $linkQuery = $query + ['weergave' => 'lijst', 'resultaten' => 'alle'];
            $linkAvailable = true;
            if ($kind === 'sources') {
                $label = (string)($row['label'] ?? $row['source_label'] ?? 'Onbekende bron');
                $code = (string)($row['source_code'] ?? $row['code'] ?? '');
                $linkAvailable = $code !== '';
                $linkQuery['bron'] = $code;
            } else {
                $raw = (string)($row['campaign'] ?? '');
                $label = $raw === '' ? 'Geen campagnenaam' : $raw;
                $linkAvailable = $raw !== '';
                $linkQuery['campagne'] = $raw;
            }
            $html .= '<li class="mk-breakdown-row"><div class="mk-row-heading"><strong>'.self::h($label).'</strong>';
            if ($linkAvailable) $html .= '<a href="'.self::h($url('crm/aanvragen', $linkQuery)).'">Bekijk leads</a>';
            $eligible = $row['eligible_leads'] ?? null;
            $converted = $row['converted_leads'] ?? null;
            $html .= '</div><dl class="mk-row-metrics"><div><dt>Leads</dt><dd>'.self::count($row['leads'] ?? null).'</dd></div>'
                .'<div><dt>Met deal</dt><dd>'.self::count($converted).'</dd></div><div><dt>Conversie</dt><dd>'
                .($eligible === null || $converted === null ? 'Niet beschikbaar' : self::percent($row['conversion_percent'] ?? null)).'</dd></div></dl>'
                .'<p class="mk-note">'.($eligible === null || $converted === null ? 'Conversiegegevens niet beschikbaar.'
                    : ((int)$eligible === 0 ? 'Geen geldige leads voor de conversieberekening.'
                        : self::count($converted).' van '.self::count($eligible).' geldige leads; junk uitgesloten.')).'</p></li>';
        }
        return $html.'</ol></section>';
    }

    private static function recentLeads(array $leads, bool $available, array $options, array $query, callable $url): string
    {
        $html = '<section class="mk-panel" aria-labelledby="mk-recent-title"><div class="mk-section-heading"><div>'
            .'<h2 id="mk-recent-title">Recente leads en opvolging</h2><p class="mk-muted">De laatste twintig leads uit de selectie. Open het dossier voor contact, historie en de volgende stap.</p>'
            .'</div><a href="'.self::h($url('crm/aanvragen', $query)).'">Alle resultaten</a></div>';
        if (!$available) return $html.'<p class="mk-empty">Leads zijn nu niet beschikbaar.</p></section>';
        if ($leads === []) return $html.'<p class="mk-empty">Geen leads in deze selectie.</p></section>';
        $stages = ['new' => 'Nieuw', 'contacted' => 'In behandeling', 'onhold' => 'In de wacht', 'qualified' => 'Gekwalificeerd',
            'rejected' => 'Afgewezen', 'junk' => 'Junk', 'accepted' => 'Geaccepteerd', 'converted' => 'Omgezet naar deal'];
        $html .= '<ol class="mk-lead-list">';
        foreach ($leads as $lead) {
            $id = (int)($lead['id'] ?? 0);
            if ($id < 1) continue;
            $stage = (string)($lead['stage'] ?? '');
            $status = (string)($lead['status'] ?? '');
            $stageLabel = $stages[$stage] ?? ($stage === '' ? 'Fase niet vastgelegd' : $stage);
            if ($status === 'archived') $stageLabel .= ' · Gearchiveerd';
            $campaign = (string)($lead['campaign'] ?? '');
            $detail = $url('crm/aanvragen/detail', ['id' => $id]);
            $html .= '<li class="mk-lead-row"><div class="mk-lead-content"><a class="mk-lead-title" href="'.self::h($detail).'">'
                .self::h($lead['title'] ?? 'Lead #'.$id).'</a><dl class="mk-lead-meta"><div><dt>Ontvangen</dt><dd>'.self::h(self::date($lead['received_at'] ?? '')).'</dd></div>'
                .'<div><dt>Bron</dt><dd>'.self::h($lead['source_label'] ?? 'Onbekende bron').'</dd></div><div><dt>Campagne</dt><dd>'
                .self::h($campaign === '' ? 'Geen campagnenaam' : $campaign).'</dd></div></dl></div><div class="mk-lead-next">'
                .'<span class="mk-status">'.self::h($stageLabel).'</span><a href="'.self::h($detail).'">'.($status === 'active' ? 'Lead opvolgen' : 'Leaddossier openen').'</a>';
            $deal = (int)($lead['converted_opportunity_id'] ?? 0);
            if ($deal > 0 && ($options['deals_available'] ?? false) === true) {
                $html .= '<a href="'.self::h($url('crm/verkoopkansen/fase', ['id' => $deal])).'">Open deal #'.$deal.'</a>';
            }
            $html .= '</div></li>';
        }
        return $html.'</ol></section>';
    }

    private static function intake(array $intake, int $year, array $options, callable $url): string
    {
        $html = '<section class="mk-panel mk-intake" aria-labelledby="mk-intake-title"><h2 id="mk-intake-title">Gecontroleerde intakeherkomst</h2>'
            .'<p class="mk-muted">Een ontvangen aanvraag telt pas als gekoppeld wanneer de identiteit en klantrelatie zijn gecontroleerd. De hier vastgelegde herkomst wordt afzonderlijk getoond van de campagnenamen in CRM.</p>';
        if (($intake['available'] ?? false) !== true) {
            return $html.'<p class="mk-empty">Intakeherkomst is nog niet beschikbaar.</p></section>';
        }
        $html .= '<p class="mk-note">Intake-aanvragen ontvangen in '.$year.'. Bron- en campagnefilters hierboven gelden voor de leads; deze intakeaantallen tonen het hele jaar.</p>'
            .'<dl class="mk-intake-counts"><div><dt>Ontvangen aanvragen</dt><dd>'.self::count($intake['requests'] ?? null).'</dd></div>'
            .'<div><dt>Gecontroleerd gekoppeld</dt><dd>'.self::count($intake['linked_requests'] ?? null).'</dd></div>'
            .'<div><dt>Nog niet gekoppeld</dt><dd>'.self::count($intake['unlinked_requests'] ?? null).'</dd></div></dl>'
            .'<p class="mk-note">De gekoppelde aanvragen horen bij '.self::count($intake['linked_leads'] ?? null).' afzonderlijke leads.</p>';
        $requests = is_array($intake['recent_requests'] ?? null) ? $intake['recent_requests'] : [];
        if ($requests !== []) {
            $html .= '<details class="mk-intake-details"><summary>Recente aanvragen en hun koppeling</summary><ol class="mk-intake-list">';
            foreach ($requests as $request) {
                $id = (int)($request['id'] ?? 0);
                $html .= '<li><div class="mk-row-heading"><strong>Intake #'.$id.'</strong><span>'.self::h(self::date($request['received_at'] ?? '')).'</span></div>'
                    .'<dl class="mk-lead-meta"><div><dt>Bronregistratie</dt><dd>'.self::h($request['source'] ?? 'Niet vastgelegd').'</dd></div>'
                    .'<div><dt>Externe referentie</dt><dd>'.self::h(($request['source_request_id'] ?? '') ?: 'Niet vastgelegd').'</dd></div>'
                    .'<div><dt>Campagne-ID</dt><dd>'.self::h($request['campaign_id'] ?? 'Niet vastgelegd').'</dd></div>'
                    .'<div><dt>Campagnebron</dt><dd>'.self::h(($request['campaign_source_code'] ?? '') ?: 'Niet vastgelegd').'</dd></div>'
                    .'<div><dt>Eerste kanaal</dt><dd>'.self::h(($request['first_touch_channel'] ?? '') ?: 'Niet vastgelegd').'</dd></div></dl>';
                $leadId = (int)($request['lead_id'] ?? 0);
                $html .= $leadId > 0 ? '<a href="'.self::h($url('crm/aanvragen/detail', ['id' => $leadId])).'">Gekoppelde lead #'.$leadId.' openen</a>'
                    : '<p class="mk-note">Nog niet aan een lead gekoppeld.</p>';
                if ($id > 0 && $leadId === 0 && ($options['can_link_intake'] ?? false) === true) {
                    $html .= '<a href="'.self::h($url('crm/aanvragen/intake-koppelen', ['intake_id' => $id])).'">Deze aanvraag gecontroleerd koppelen</a>';
                }
                $html .= '</li>';
            }
            $html .= '</ol></details>';
        } else {
            $html .= '<p class="mk-empty">Geen intake-aanvragen ontvangen in dit jaar.</p>';
        }
        if (($options['can_link_intake'] ?? false) === true) {
            $html .= '<p class="mk-actions"><a href="'.self::h($url('crm/aanvragen/intake-koppelen')).'">Intake aan een bestaande lead koppelen</a></p>';
        }
        return $html.'</section>';
    }
}
