<?php
declare(strict_types=1);
namespace Brebo\Office\Marketing;

final class OfficeMarketingLayout
{
    public const SECTIONS = [
        'results' => ['Resultaten', 'marketing'],
        'plan' => ['Jaarplannen', 'marketing/content', ['view'=>'jaarplan']],
        'content' => ['Content & SEO', 'marketing/content'],
        'campaigns' => ['Campagnes & social', 'marketing/campagnes'],
        'projects' => ['Websiteprojecten', 'marketing/websiteprojecten'],
        'twelvebuild' => ['12Build', 'marketing/12build'],
        'monitoring' => ['Websitecontrole', 'marketing/monitoring'],
    ];

    /** Version only these release-owned assets so cached CSS/JS follows the deployed content. */
    public static function assetPath(string $asset): string
    {
        if (!in_array($asset, ['office-marketing.css', 'office-marketing-editor.js'], true)) {
            throw new \InvalidArgumentException('marketing_asset');
        }
        $hash = @hash_file('sha256', dirname(__DIR__, 2).'/resources/'.$asset);
        if (!is_string($hash)) throw new \RuntimeException('marketing_asset_unavailable');
        return '/assets/'.$asset.'?v='.substr($hash, 0, 12);
    }

    public static function navigation(string $active, callable $url): string
    {
        $html = '<nav class="mk-section-nav" aria-label="Marketingonderdelen">';
        foreach (self::SECTIONS as $key => $definition) {
            [$label,$path] = $definition;
            $html .= '<a href="'.self::h($url($path, $definition[2] ?? [])).'"'.($key === $active ? ' aria-current="page"' : '').'>'.self::h($label).'</a>';
        }
        return $html.'</nav>';
    }

    public static function page(string $section, string $title, string $intro, string $content, callable $url): string
    {
        if (!isset(self::SECTIONS[$section])) throw new \InvalidArgumentException('marketing_section');
        return '<main class="office-marketing-page office-marketing-'.self::h($section).'">'
            .'<header class="mk-heading"><div><p class="mk-eyebrow">CompanyControl · Marketing</p>'
            .'<h1>'.self::h($title).'</h1><p class="mk-intro">'.self::h($intro).'</p></div></header>'
            .self::navigation($section, $url).$content.'</main>';
    }

    public static function ownership(callable $url): string
    {
        $cards = [
            ['Content, SEO en advertenties', 'Bewerk webteksten, maak campagneconcepten en bereid socialmediaberichten voor.', 'marketing/content/nieuw', 'Open de redactie'],
            ['Projecten op de website', 'Maak een publicatieconcept bij een bestaand Office-project. Beoordeel tekst en beeld vóór vrijgave.', 'marketing/websiteprojecten', 'Bekijk websiteprojecten'],
            ['Kanalen en website', 'Volg aanvragen uit 12Build en controleer de publieke website vanuit Marketing.', 'marketing/12build', 'Open 12Build'],
        ];
        $html = '<section class="mk-panel" aria-labelledby="mk-work-title"><h2 id="mk-work-title">Werken aan marketing</h2><div class="mk-work-grid">';
        foreach ($cards as [$title, $intro, $path, $label]) {
            $html .= '<article class="mk-work-card"><h3>'.self::h($title).'</h3><p>'.self::h($intro).'</p>'
                .'<a href="'.self::h($url($path)).'">'.self::h($label).'</a></article>';
        }
        return $html.'</div></section>';
    }

    public static function h(mixed $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
