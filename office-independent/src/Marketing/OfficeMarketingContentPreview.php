<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

use InvalidArgumentException;

/** Escaped, private editorial previews. No media retrieval, JavaScript or publication. */
final class OfficeMarketingContentPreview
{
    /** The caller authorizes the draft and project before rendering; targets recheck access. */
    public static function render(array $input, array $options = []): string
    {
        require_once __DIR__.'/OfficeMarketingContentDraft.php';
        try {
            $draft = OfficeMarketingContentDraft::validate($input);
        } catch (InvalidArgumentException $error) {
            return '<section class="mk-content-preview mk-content-preview-invalid" aria-label="Conceptvoorbeeld">'
                .'<h2>Conceptvoorbeeld</h2><p>Corrigeer de invoer om het voorbeeld te bekijken.</p>'
                .'<p role="status">'.self::h($error->getMessage()).'</p></section>';
        }
        $type = $draft['content_type'];
        if ($type === 'annual_plan') {
            require_once __DIR__.'/OfficeMarketingLayout.php';
            require_once __DIR__.'/OfficeMarketingAnnualPlanView.php';
            return OfficeMarketingAnnualPlanView::render($draft,$options);
        }
        $title = trim($draft['title']) !== '' ? $draft['title'] : 'Titel nog niet ingevuld';
        $html = '<section class="mk-content-preview" data-content-type="'.self::h($type).'" aria-label="Conceptvoorbeeld">'
            .'<header class="mk-preview-heading"><p class="mk-preview-label">Concept · '.self::h(OfficeMarketingContentDraft::TYPES[$type]).'</p>'
            .'<h2>Conceptvoorbeeld</h2><p>Dit voorbeeld is niet gepubliceerd. Goedkeuring en daadwerkelijke plaatsing zijn afzonderlijke stappen.</p></header>';
        if ($draft['project_id'] !== null) {
            $html .= self::projectLink($draft['project_id'], $options);
        }
        if ($draft['campaign'] !== '') {
            $html .= '<p class="mk-preview-context">Campagne: <span>'.self::h($draft['campaign']).'</span></p>';
        }

        if ($type === 'google_ads') {
            $html .= '<article class="mk-preview-ad" aria-label="Zoekadvertentieconcept"><p class="mk-preview-label">Advertentievoorbeeld · mogelijke combinatie</p>'
                .'<p class="mk-preview-url">'.self::h($draft['landing_url'] !== '' ? $draft['landing_url'] : 'Landingspagina nog niet ingevuld').'</p>'
                .'<h3>'.self::h($draft['headlines'] !== [] ? implode(' | ', array_slice($draft['headlines'], 0, 3)) : 'Advertentiekoppen nog niet ingevuld').'</h3>'
                .'<p>'.self::h($draft['descriptions'] !== [] ? implode(' ', array_slice($draft['descriptions'], 0, 2)) : 'Advertentieomschrijvingen nog niet ingevuld').'</p>'
                .'</article><details class="mk-preview-variants"><summary>Alle advertentievarianten</summary>'
                .'<h3>Koppen</h3>'.self::items($draft['headlines']).'<h3>Omschrijvingen</h3>'.self::items($draft['descriptions']).'</details>';
        } elseif ($type === 'social') {
            $html .= '<article class="mk-preview-social" aria-label="Socialmediaconcept"><p class="mk-preview-label">'
                .self::h(OfficeMarketingContentDraft::SOCIAL_PLATFORMS[$draft['social_platform']]).' · berichtvoorstel</p>'
                .'<h3>'.self::h($title).'</h3>'.self::body($draft['body'])
                .self::callToAction($draft).self::media($draft).'</article>';
        } else {
            $html .= '<article class="mk-preview-web" aria-label="Webtekstconcept"><h3>'.self::h($title).'</h3>'
                .self::body($draft['body']).self::callToAction($draft).self::media($draft).'</article>';
            $seoTitle = $draft['seo_title'] !== '' ? $draft['seo_title'] : $title;
            $html .= '<section class="mk-preview-seo" aria-label="SEO-voorbeeld"><h3>SEO-voorbeeld</h3>'
                .'<p class="mk-preview-url">'.self::h($draft['landing_url'] !== '' ? $draft['landing_url'] : ($draft['page_slug'] !== '' ? $draft['page_slug'] : 'Paginapad nog niet ingevuld')).'</p>'
                .'<h4>'.self::h($seoTitle).'</h4><p>'.self::h($draft['meta_description'] !== '' ? $draft['meta_description'] : 'Metaomschrijving nog niet ingevuld').'</p>'
                .'<p class="mk-preview-note">SEO-titel: '.OfficeMarketingContentDraft::length($draft['seo_title']).' tekens. Metaomschrijving: '
                .OfficeMarketingContentDraft::length($draft['meta_description']).' tekens. Controleer of beide duidelijk zijn en aansluiten op de pagina. Zoekmachines kunnen een andere weergave kiezen.</p></section>';
        }

        $html .= self::planning($draft);
        $errors = OfficeMarketingContentDraft::reviewErrors($draft);
        if ($errors !== []) {
            $html .= '<section class="mk-preview-review" aria-label="Nog aan te vullen"><h3>Nog aan te vullen vóór beoordeling</h3>'.self::items($errors).'</section>';
        } else {
            $html .= '<p class="mk-preview-review">De vereiste redactievelden zijn ingevuld. Feiten, media en deze exacte revisie moeten nog inhoudelijk worden beoordeeld.</p>';
        }
        return $html.'</section>';
    }

    private static function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function body(string $value): string
    {
        if (trim($value) === '') return '<p class="mk-preview-empty">Concepttekst nog niet ingevuld.</p>';
        $paragraphs = preg_split('/\r?\n\s*\r?\n/', $value);
        return implode('', array_map(static fn(string $paragraph): string => '<p>'.nl2br(self::h($paragraph), false).'</p>', $paragraphs ?: [$value]));
    }

    private static function items(array $values): string
    {
        if ($values === []) return '<p class="mk-preview-empty">Nog niet ingevuld.</p>';
        return '<ul>'.implode('', array_map(static fn(string $value): string => '<li>'.self::h($value).'</li>', $values)).'</ul>';
    }

    private static function callToAction(array $draft): string
    {
        $html = '';
        if ($draft['cta'] !== '') $html .= '<p class="mk-preview-cta">'.self::h($draft['cta']).'</p>';
        if ($draft['landing_url'] !== '') $html .= '<p class="mk-preview-url">'.self::h($draft['landing_url']).'</p>';
        return $html;
    }

    private static function media(array $draft): string
    {
        if ($draft['media_reference'] === '') return '';
        return '<figure class="mk-preview-media"><figcaption>Mediareferentie: '.self::h($draft['media_reference'])
            .($draft['alt_text'] !== '' ? '<br>Alternatieve tekst: '.self::h($draft['alt_text']) : '')
            .'</figcaption><p class="mk-preview-note">Controleer de afzonderlijke mediavrijgave vóór gebruik in dit kanaal.</p></figure>';
    }

    private static function projectLink(int $projectId, array $options): string
    {
        $label = isset($options['project_label']) && is_string($options['project_label'])
            ? $options['project_label'] : 'Project '.$projectId;
        $builder = $options['url'] ?? static fn(string $path, array $query): string => '/office-test/'.$path.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $url = is_callable($builder) ? $builder('projecten/detail', ['id' => $projectId]) : '';
        $safe = is_string($url) && preg_match('~^/(?:office-test/|office/|index\.php\?office_route=)~D', $url)
            && !preg_match('/[\x00-\x20\x7F\\\\]/', $url);
        return '<p class="mk-preview-context">Office-bron: '.($safe ? '<a href="'.self::h($url).'">'.self::h($label).'</a>' : self::h($label)).'</p>';
    }

    private static function planning(array $draft): string
    {
        $items = [];
        foreach (['budget_daily_eur' => 'Voorgesteld gemiddeld dagbudget', 'budget_cap_eur' => 'Interne budgetgrens'] as $key => $label) {
            if ($draft[$key] !== '') {
                [$whole, $fraction] = explode('.', $draft[$key]);
                $formatted = preg_replace('/\B(?=(?:[0-9]{3})+(?![0-9]))/', '.', $whole).','.$fraction;
                $items[] = '<dt>'.self::h($label).'</dt><dd>€ '.self::h($formatted).'</dd>';
            }
        }
        foreach (['start_date' => 'Geplande begindatum', 'end_date' => 'Geplande einddatum'] as $key => $label) {
            if ($draft[$key] !== '') $items[] = '<dt>'.self::h($label).'</dt><dd>'.self::h(substr($draft[$key], 8, 2).'-'.substr($draft[$key], 5, 2).'-'.substr($draft[$key], 0, 4)).'</dd>';
        }
        if ($draft['scheduled_at'] !== '') {
            $items[] = '<dt>Gepland redactiemoment</dt><dd>'.self::h(str_replace('T', ' ', $draft['scheduled_at'])).' (Europe/Amsterdam)</dd>';
        }
        if ($items === []) return '';
        return '<section class="mk-preview-planning"><h3>Redactieplanning</h3><dl>'.implode('', $items).'</dl>'
            .'<p class="mk-preview-note">Dit zijn geplande bedragen en momenten. Een gemiddeld dagbudget is geen harde daglimiet. De interne budgetgrens wordt nog niet technisch bewaakt in Google Ads. Er zijn geen werkelijke advertentiekosten of automatische publicaties aan verbonden.</p></section>';
    }
}
