<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

/** Presentation only: canonical project, route authorization and feature gates stay with the caller. */
final class OfficeProjectWorkspace
{
    public const PRIMARY = [
        'overzicht'=>'Overzicht', 'werk'=>'Werk', 'werkbegroting'=>'Werkbegroting',
        'arbeid-inzet'=>'Inzet', 'inkoop'=>'Inkoop', 'verkoop'=>'Verkoop',
        'dossier'=>'Dossier', 'vgm'=>'VGM',
    ];

    public const WORK = [
        'werkvoorbereiding'=>'Kickstart', 'wbs-rbs'=>'Werkpakketten', 'planning'=>'Planning',
        'uitvoering'=>'Uitvoering', 'extra-werk'=>'Extra werk', 'oplevering'=>'Oplevering',
    ];

    public static function resolve(string $tab): string
    {
        return match ($tab) {
            'werk', 'kickstart' => 'werkvoorbereiding',
            'werkpakketten' => 'wbs-rbs',
            'inzet' => 'arbeid-inzet',
            'financieel' => 'werkbegroting',
            default => $tab,
        };
    }

    public static function group(string $tab): string
    {
        $tab = self::resolve($tab);
        if (isset(self::WORK[$tab])) return 'werk';
        return $tab === 'gebouwen' ? 'overzicht' : $tab;
    }

    public static function navigation(string $base, string $active, array $available): string
    {
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $link = static function(string $key, string $label, bool $current) use ($base, $escape): string {
            return '<a'.($current?' aria-current="page"':'').' href="'.$escape($base.'&tab='.$key).'">'.$escape($label).'</a>';
        };
        $group = self::group($active);
        $html = '<nav class="office-dossier-nav" aria-label="Projectdossier onderdelen">';
        foreach (self::PRIMARY as $key=>$label) {
            if (isset($available[self::resolve($key)])) $html .= $link($key, $label, $group === $key);
        }
        $html .= '</nav>';
        if ($group === 'werk') {
            $html .= '<nav class="office-dossier-nav project-work-nav" aria-label="Werkonderdelen">';
            foreach (self::WORK as $key=>$label) {
                if (isset($available[$key])) $html .= $link($key, $label, self::resolve($active) === $key);
            }
            $html .= '</nav>';
        }
        return $html;
    }
}
