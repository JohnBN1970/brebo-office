<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use InvalidArgumentException;

/**
 * Server-rendered, read-only budget panel for an existing authorized Office
 * project page. Caller MUST enforce project ACL and escape output context.
 * No database writes, no external API and no invented financial totals.
 */
final class ProjectBudgetPanel
{
    public static function render(array $view): string
    {
        $projectId = $view['project_id'] ?? null;
        if (!is_int($projectId) || $projectId < 1 || !isset($view['kpis'], $view['source_status'])) {
            throw new InvalidArgumentException('Invalid project budget view.');
        }
        require_once dirname(__DIR__).'/Finance/OfficeMoneyDisplay.php';
        $currency = $view['currency'] ?? 'EUR';
        $locale = $view['money_locale'] ?? 'nl-NL';
        $money = static fn(int $cents): string => \Brebo\Office\Finance\OfficeMoneyDisplay::formatCents($cents, $currency, $locale);
        $kpis = $view['kpis'];
        $status = $view['source_status'];
        $fields = [
            'baseline_cents'=>'Vastgestelde werkbegroting',
            'awarded_cents'=>'Verstrekte inkoopopdrachten',
            'actual_cents'=>'Geboekte kosten',
            'open_commitment_cents'=>'Openstaande verplichtingen',
            'forecast_cents'=>'Verwachte eindkosten',
            'variance_cents'=>'Begrotingsafwijking',
        ];
        $html = '<section class="office-work-budget" aria-label="Werkbegroting">';
        $html .= '<h2>Werkbegroting</h2>';
        if (is_int($view['baseline_id'] ?? null)) {
            $html .= '<p>Vergrendelde werkbegroting #'.(int)$view['baseline_id']
                .' · versie '.(int)($view['baseline_version'] ?? 0).'. Bron: geaccepteerde calculatie.</p>';
        }
        $html .= '<div class="office-work-budget__kpis">';
        foreach ($fields as $key=>$label) {
            $amount = $kpis[$key] ?? null;
            if ($amount !== null && !is_int($amount)) throw new InvalidArgumentException('Invalid KPI value.');
            $value = $amount === null ? 'Nog niet beschikbaar' : $money($amount);
            $html .= '<div class="office-work-budget__kpi"><strong>'.self::e($label).'</strong><span>'.self::e($value).'</span></div>';
        }
        $html .= '</div><h3>Bronstatus</h3><dl>';
        $sourceLabels=['baseline'=>'Werkbegroting','execution'=>'Hoeveelheden en uren','procurement'=>'Inkoop','finance'=>'Financiën','labor'=>'Urenregistratie','labor_costs'=>'Arbeidskosten','remaining_work'=>'Resterend werk'];
        $stateLabels=['locked'=>'Vastgesteld','missing'=>'Nog niet vastgelegd','not_connected'=>'Nog niet gekoppeld','provided'=>'Gekoppeld','not_reconciled'=>'Nog niet afgestemd','incomplete'=>'Onvolledig','reconciled'=>'Gecontroleerd en afgestemd','not_available'=>'Nog niet beschikbaar','posted_partial'=>'Geboekte kosten; brondekking nog onvolledig','unavailable'=>'Niet beschikbaar','provisional'=>'Voorlopige registratie','exceptions_present'=>'Registratie met afwijkingen'];
        foreach ($status as $source=>$state) {
            if (!is_scalar($source) || !is_scalar($state)) throw new InvalidArgumentException('Invalid source state.');
            $html .= '<dt>'.self::e($sourceLabels[(string)$source]??(string)$source).'</dt><dd>'.self::e($stateLabels[(string)$state]??(string)$state).'</dd>';
        }
        $html .= '</dl>';
        if (($status['finance'] ?? null) !== 'reconciled') $html .= '<p>FinanceCenter: facturen en inkoopopdrachten zijn nog niet gereconcilieerd. '
            .'Totale werkelijke kosten en openstaande verplichtingen zijn daarom niet beschikbaar. '
            .'Een inkoopopdracht is geen betaling.</p>';
        $actualLabor = $view['actual_labor_costs'] ?? null;
        if ($actualLabor !== null && (!is_array($actualLabor) || !is_int($actualLabor['actual_cost_cents'] ?? null)
            || $actualLabor['actual_cost_cents'] < 0 || !is_int($actualLabor['entries'] ?? null)
            || $actualLabor['entries'] < 0)) {
            throw new InvalidArgumentException('Invalid posted labor cost evidence.');
        }
        $labor = $view['labor_evidence'] ?? null;
        if ($labor !== null) {
            if (!is_array($labor) || !in_array($labor['state'] ?? null,
                ['unavailable', 'provisional', 'exceptions_present'], true)
                || !array_key_exists('labor_actual_cents', $labor)
                || $labor['labor_actual_cents'] !== null) {
                throw new InvalidArgumentException('Invalid provisional labor evidence.');
            }
            $html .= '<h3>OnSite – urenregistratie</h3>';
            if ($labor['state'] === 'unavailable') {
                $html .= '<p>Urenregistratie niet beschikbaar.</p>';
            } else {
                $seconds = $labor['duration_seconds'] ?? null;
                $sessions = $labor['session_count'] ?? null;
                if (!is_int($seconds) || $seconds < 0 || !is_int($sessions) || $sessions < 0) {
                    throw new InvalidArgumentException('Invalid labor duration.');
                }
                $html .= '<p>Geregistreerde aanwezigheid: '
                    . self::e(number_format($seconds / 3600, 2, ',', '.'))
                    . ' uur in '.self::e((string)$sessions).' sessies.</p>';
                if ($labor['state'] === 'exceptions_present') {
                    $html .= '<p>Er zijn afwijkingen in de urenregistratie.</p>';
                }
                $html .= '<p>Voorlopige registratie; niet goedgekeurd of als arbeidskosten geboekt.</p>';
            }
        }
        $html .= '<h3>Begrotingsregels</h3>';
        $lines = $view['cost_lines'] ?? [];
        if (!is_array($lines)) throw new InvalidArgumentException('Invalid budget lines.');
        if ($lines === []) {
            $html .= '<p>Geen vastgestelde begrotingsregels beschikbaar.</p>';
        } else {
            $types = ['labor'=>'Arbeid', 'material'=>'Materiaal', 'equipment'=>'Materieel',
                'subcontract'=>'Onderaanneming', 'other'=>'Overige kosten'];
            $totals = array_fill_keys(array_keys($types), 0);
            $html .= '<div class="office-work-budget__table" tabindex="0" role="region" aria-label="Begrotingsregels"><table><thead><tr><th scope="col">Regel</th><th scope="col">Kostensoort</th>'
                . '<th scope="col">Activiteit</th><th scope="col">Begroot excl. btw</th></tr></thead><tbody>';
            foreach ($lines as $line) {
                if (!is_array($line) || !is_string($line['code'] ?? null)
                    || !isset($types[$line['cost_type'] ?? ''])
                    || !is_int($line['baseline_cents'] ?? null) || $line['baseline_cents'] < 0) {
                    throw new InvalidArgumentException('Invalid budget line.');
                }
                if ($line['baseline_cents'] > PHP_INT_MAX - $totals[$line['cost_type']]) {
                    throw new InvalidArgumentException('Budget cost type total overflow.');
                }
                $totals[$line['cost_type']] += $line['baseline_cents'];
                $activity = $line['activity_ref'] ?? '';
                if (!is_string($activity)) throw new InvalidArgumentException('Invalid activity.');
                $html .= '<tr><td>'.self::e($line['code']).'</td><td>'
                    . self::e($types[$line['cost_type']]).'</td><td>'.self::e($activity)
                    . '</td><td>'.self::e($money($line['baseline_cents'])).'</td></tr>';
            }
            $html .= '</tbody></table></div><h3>Kostenverdeling en bewaking per kostensoort</h3>'
                . '<p>Begroot is afkomstig uit de vergrendelde werkbegroting. Verplicht, werkelijk en prognose worden pas per kostensoort getoond na gecontroleerde bronkoppeling.</p>'
                . '<div class="office-work-budget__cost-table" tabindex="0" role="region" aria-label="Kostenverdeling"><table><thead><tr>'
                . '<th scope="col">Kostensoort</th><th scope="col">Begroot</th>'
                . '<th scope="col">Verplicht</th><th scope="col">Werkelijk</th><th scope="col">Prognose</th>'
                . '</tr></thead><tbody>';
            $totalBudget = 0;
            foreach ($types as $type=>$label) {
                if ($totals[$type] > PHP_INT_MAX - $totalBudget) {
                    throw new InvalidArgumentException('Budget total overflow.');
                }
                $totalBudget += $totals[$type];
                $actualCell = '—';
                if ($type === 'labor' && $actualLabor !== null && $actualLabor['entries'] > 0) {
                    $actualCell = $money($actualLabor['actual_cost_cents']);
                }
                $html .= '<tr><th scope="row">'.self::e($label).'</th><td>'.self::e($money($totals[$type]))
                    .'</td><td>—</td><td>'.self::e($actualCell).'</td><td>—</td></tr>';
            }
            $lockedTotal = $kpis['baseline_cents'] ?? null;
            if ($lockedTotal !== null && (!is_int($lockedTotal) || $lockedTotal !== $totalBudget)) {
                throw new InvalidArgumentException('Locked budget total differs from cost lines.');
            }
            $aggregate = static function (mixed $cents) use ($money): string {
                if ($cents === null) return '—';
                if (!is_int($cents) || $cents < 0) {
                    throw new InvalidArgumentException('Invalid aggregate cost amount.');
                }
                return $money($cents);
            };
            $html .= '<tr><th scope="row">Totaal</th><td>'.self::e($money($totalBudget))
                .'</td><td>'.self::e($aggregate($kpis['awarded_cents'] ?? null))
                .'</td><td>'.self::e($aggregate($kpis['actual_cents'] ?? null))
                .'</td><td>'.self::e($aggregate($kpis['forecast_cents'] ?? null))
                .'</td></tr></tbody></table></div>';

        }
        require_once __DIR__.'/ProjectBudgetExecutionPanel.php';
        $html .= ProjectBudgetExecutionPanel::render($view['execution_snapshot']??null);
        if(is_array($view['actuals_comparison']??null)){
            require_once __DIR__.'/ProjectActualsComparison.php';
            $html .= ProjectActualsComparison::render($view['actuals_comparison'],$money,($view['actuals_knowledge_create']??false)===true);
        }
        $html .= '<p>Prognoses en afwijkingen worden pas getoond wanneer alle benodigde bronnen zijn gecontroleerd.</p></section>';
        return $html;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
