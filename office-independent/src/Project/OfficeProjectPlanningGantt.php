<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

/** Read-only projection of the native planning ledger; no inferred physical progress. */
final class OfficeProjectPlanningGantt
{
    /** @param list<array<string,mixed>> $activities */
    public static function render(array $activities, ?\DateTimeImmutable $now = null): string
    {
        $zone = new \DateTimeZone('Europe/Amsterdam');
        $now = ($now ?? new \DateTimeImmutable('now', $zone))->setTimezone($zone);
        $escape = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $scheduled = [];
        $undated = 0;
        foreach ($activities as $activity) {
            if (($activity['status'] ?? '') === 'cancelled') continue;
            $start = (string)($activity['starts_at'] ?? '');
            $end = (string)($activity['ends_at'] ?? '');
            $s = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $start, $zone);
            $e = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $end, $zone);
            if (!$s || !$e || $s->format('Y-m-d H:i:s') !== $start || $e->format('Y-m-d H:i:s') !== $end || $e <= $s) {
                ++$undated; continue;
            }
            $scheduled[] = ['row'=>$activity, 'start'=>$s->getTimestamp(), 'end'=>$e->getTimestamp()];
        }
        if ($scheduled === []) {
            return '<section aria-label="Planschema"><h3>Planschema</h3><p>Vul start- en einddatums in om de planning te tonen.</p></section>';
        }
        $min = min(array_column($scheduled, 'start'));
        $max = max(array_column($scheduled, 'end'));
        $span = max(1, $max - $min);
        $timestamp = $now->getTimestamp();
        $date = static fn(int $value): string => (new \DateTimeImmutable('@'.$value))->setTimezone($zone)->format('d-m-Y');
        $position = static fn(float $value): string => number_format($value, 4, '.', '');
        $standline = $timestamp >= $min && $timestamp <= $max
            ? '<line class="project-plan-today" x1="'.$position(100*($timestamp-$min)/$span).'" x2="'.$position(100*($timestamp-$min)/$span).'" y1="0" y2="24"/>'
            : '';
        $html = '<section class="project-plan-overview" aria-label="Planschema"><h3>Planschema</h3>'
            . '<p>Periode: '.$escape($date($min)).' – '.$escape($date($max)).' · Stand: '.$escape($now->format('d-m-Y H:i')).'</p>'
            . '<p>Groen: op lineaire planning (marge 1 procentpunt), donkergroen: voor, paars: achter. Grijs: onbekend of actualisatie nodig. Binnenbalk: gemelde voortgang. Vergelijking op verstreken kalendertijd, geen productiecurve; rood vereist nog kritieke afhankelijkheden.</p>';
        if ($undated > 0) $html .= '<p>'.$undated.' activiteiten zonder geldige planning.</p>';
        if ($standline === '') $html .= '<p>De actuele datum ligt buiten de getoonde periode.</p>';
        $html .= '<div class="office-planning-gantt"><table><thead><tr>'
            . '<th scope="col">Activiteit</th><th scope="col">Planning</th><th scope="col">Periode</th><th scope="col">Status</th></tr></thead><tbody>';
        foreach ($scheduled as $item) {
            $row = $item['row'];
            $left = 100 * ($item['start'] - $min) / $span;
            $width = max(0.01, 100 * ($item['end'] - $item['start']) / $span);
            $status = (string)($row['status'] ?? '');
            $late = in_array($status, ['planned','ready','in_progress'], true) && $timestamp > $item['end'];
            $label = $late ? 'Einddatum verstreken' : match($status) {
                'done'=>'Gereed; timing onbekend', 'draft'=>'Concept', 'planned'=>'Gepland',
                'ready'=>'Vrijgave geregistreerd', 'in_progress'=>'In uitvoering', default=>'Onbekend'
            };
            $color=$late?'project-plan-late':'project-plan-unknown';
            $actual=null;
            $evidence=json_decode((string)($row['progress_evidence']??''),true);
            if (is_array($evidence) && in_array($status,['planned','ready','in_progress','done'],true)
                && is_int($evidence['progress_percent']??null) && $evidence['progress_percent']>=0 && $evidence['progress_percent']<=100
                && ($evidence['status']??null)===$status && is_string($evidence['observed_at']??null)) {
                $observed=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$evidence['observed_at'],$zone);
                if ($observed && $observed->format('Y-m-d H:i:s')===$evidence['observed_at'] && $observed<=$now
                    && (($status==='done')===($evidence['progress_percent']===100))) {
                    $actual=$evidence['progress_percent'];
                    // Interim linear elapsed-calendar baseline; not a resource-loaded production curve.
                    $comparison=$status==='done'?$observed->getTimestamp():$timestamp;
                    $expected=max(0,min(100,100*($comparison-$item['start'])/($item['end']-$item['start'])));
                    $delta=$actual-$expected;
                    if ($status==='done') {
                        $color=$comparison>$item['end']?'project-plan-late':($comparison<$item['end']?'project-plan-ahead':'project-plan-on-track');
                        $label=$comparison>$item['end']?'Te laat gereed':($comparison<$item['end']?'Vroeg gereed':'Op tijd gereed');
                    } elseif ($timestamp>$item['end'] || $delta < -1) {
                        $color='project-plan-late'; $label='Achter op lineaire planning';
                    } elseif ($delta > 1) {
                        $color='project-plan-ahead'; $label='Voor op lineaire planning';
                    } elseif ($observed->format('Y-m-d')===$now->format('Y-m-d')) {
                        $color='project-plan-on-track'; $label='Op lineaire planning';
                    } else {
                        $color='project-plan-unknown'; $label='Actualisatie nodig';
                    }
                    // Older observations cannot establish a current lead or current on-track state.
                    if ($status!=='done' && $observed->format('Y-m-d')!==$now->format('Y-m-d') && $color==='project-plan-ahead') {
                        $color='project-plan-unknown'; $label='Actualisatie nodig';
                    }
                    $label.=' · '.$actual.'% gemeld op '.$observed->format('d-m-Y H:i');
                }
            }
            $fills = ['project-plan-unknown'=>'#64748b', 'project-plan-late'=>'#9333b7', 'project-plan-on-track'=>'#22a559', 'project-plan-ahead'=>'#166534'];
            $fill = $fills[$color] ?? $fills['project-plan-unknown'];
            $html .= '<tr><th scope="row">'.$escape(($row['code'] ?? '').' '.($row['title'] ?? '')).'</th>'
                . '<td><svg class="project-plan-track" viewBox="0 0 100 24" preserveAspectRatio="none" aria-hidden="true">'
                . '<rect class="project-plan-bar '.$color.'" fill="'.$fill.'" x="'.$position($left).'" y="4" width="'.$position(min($width,100-$left)).'" height="16"/>'
                . ($actual!==null && $actual>0?'<rect class="project-plan-actual" x="'.$position($left).'" y="9" width="'.$position(min($width,100-$left)*$actual/100).'" height="6"/>':'')
                . $standline.'</svg></td><td>'.$escape($date($item['start'])).' – '.$escape($date($item['end'])).'</td>'
                . '<td>'.$escape($label).'</td></tr>';
        }
        return $html.'</tbody></table></div></section>';
    }
}
