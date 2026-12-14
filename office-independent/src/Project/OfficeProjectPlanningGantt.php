<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

/**
 * Read-only HTML Gantt projection. All dates originate from the native
 * planning ledger; the output cannot change activities or release Take-off.
 */
final class OfficeProjectPlanningGantt
{
    /** @param list<array<string,mixed>> $activities */
    public static function render(array $activities): string
    {
        $escape = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $scheduled = [];
        foreach ($activities as $activity) {
            if(($activity['status']??'')==='cancelled')continue;
            $start = (string)($activity['starts_at'] ?? '');
            $end = (string)($activity['ends_at'] ?? '');
            if ($start === '' || $end === '') continue;
            $s = strtotime($start);
            $e = strtotime($end);
            if ($s === false || $e === false || $e <= $s) continue;
            $scheduled[] = ['row'=>$activity, 'start'=>$s, 'end'=>$e];
        }
        if ($scheduled === []) {
            return '<section aria-label="Planschema"><h3>Planschema</h3><p>Vul start- en einddatums in om de planning te tonen.</p></section>';
        }
        $min = min(array_column($scheduled, 'start'));
        $max = max(array_column($scheduled, 'end'));
        $span = max(1, $max - $min);
        $html = '<section aria-label="Planschema"><h3>Planschema</h3>'
            . '<p>Periode: ' . $escape(date('d-m-Y', $min)) . ' t/m ' . $escape(date('d-m-Y', $max)) . '</p>'
            . '<div class="office-planning-gantt" style="overflow-x:auto"><table style="width:100%;border-collapse:collapse"><thead><tr>'
            . '<th scope="col">Activiteit</th><th scope="col">Planning</th><th scope="col">Periode</th></tr></thead><tbody>';
        foreach ($scheduled as $item) {
            $row = $item['row'];
            $left = 100 * ($item['start'] - $min) / $span;
            $width = max(0.5, 100 * ($item['end'] - $item['start']) / $span);
            $html .= '<tr><th scope="row">' . $escape(($row['code'] ?? '') . ' ' . ($row['title'] ?? '')) . '</th>'
                . '<td style="min-width:260px"><div style="height:22px;position:relative;background:#edf0f3;border-radius:4px">'
                . '<div style="position:absolute;top:3px;height:16px;border-radius:3px;background:#357c9c;left:'
                . number_format($left, 4, '.', '') . '%;width:' . number_format($width, 4, '.', '') . '%"></div></div></td>'
                . '<td>' . $escape(date('d-m-Y', $item['start'])) . ' – ' . $escape(date('d-m-Y', $item['end'])) . '</td></tr>';
        }
        return $html . '</tbody></table></div></section>';
    }
}
