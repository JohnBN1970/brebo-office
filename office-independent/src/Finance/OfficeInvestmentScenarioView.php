<?php
declare(strict_types=1);

namespace Brebo\Office\Finance;

require_once __DIR__.'/OfficeInvestmentScenario.php';

/** Shared, escaped KPI presentation for a server-calculated financial scenario.
 * Callers own authorization, provenance, explicit saving and the enclosing section.
 */
final class OfficeInvestmentScenarioView
{
    public static function render(array $result): string
    {
        $h=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<div class="office-investment-kpi-grid">';
        foreach(OfficeInvestmentScenario::cards($result) as $card){
            $html.='<div class="office-investment-kpi" data-kpi="'.$h($card['key']).'" data-tone="'.$h($card['tone']).'">'
                .'<span>'.$h($card['label']).'</span><strong>'.$h($card['value']).'</strong><small>'.$h($card['detail']).'</small></div>';
        }
        return $html.'</div>';
    }
}
