<?php
declare(strict_types=1);

namespace Brebo\Office\Intake;

/** Shared, read-only dossier stage indicator. A current step is never a write action. */
final class OfficePhaseChevronView
{
    public static function render(array $steps, string $current, string $label): string
    {
        $h=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<div class="phases office-phase-chevron" role="group" aria-label="'.$h($label).'">';
        foreach ($steps as $key=>$name) {
            if (!is_string($key) || !preg_match('/\A[a-z0-9_-]+\z/D',$key) || !is_string($name)) {
                throw new \InvalidArgumentException('Invalid dossier phase');
            }
            $active=$key===$current;
            $html.='<span class="phase-'.$h($key).($active?' active':'').'"'.($active?' aria-current="step"':'').'>'.$h($name).'</span>';
        }
        return $html.'</div>';
    }

    public static function leadSteps(string $current): array
    {
        $steps=['new'=>'Nieuw','contacted'=>'In behandeling','qualified'=>'Gekwalificeerd',
            'onhold'=>'Onhold','rejected'=>'Afgewezen','junk'=>'Junk'];
        if ($current==='accepted') $steps['accepted']='Geaccepteerd (historisch)';
        if ($current==='converted') $steps['converted']='Omgezet naar Deal';
        return $steps;
    }

    public static function project(string $status): string
    {
        $steps=['initiatie'=>'Initiatie','voorbereiding'=>'Voorbereiding','uitvoering'=>'Uitvoering',
            'oplevering'=>'Oplevering','onderhoud'=>'Onderhoud / nazorg','gereed'=>'Gereed'];
        // Native project status is the only proven source here. Do not infer phases
        // from the active navigation tab, dates, invoices or incomplete checklist data.
        $current=match(strtolower(trim($status))) {
            'concept','draft'=>'initiatie',
            'preparation','voorbereiding'=>'voorbereiding',
            'active','execution','in_progress','uitvoering'=>'uitvoering',
            'completed','finished','afgerond'=>'gereed',
            default=>'',
        };
        $html=self::render($steps,$current,'Projectfasen');
        if ($current==='') $html.='<p class="office-phase-note">Geen projectfase vastgesteld op basis van de geregistreerde status.</p>';
        return $html;
    }
}
