<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeAiKnowledgeView
{
    public const DOMAINS = [
        'calculation'=>'Calculatie en arbeidsnormen',
        'construction'=>'Materialen en bouwtechniek',
        'inspection'=>'Inspectie en advies',
        'project_management'=>'Projectmanagement',
        'regulation'=>'Wet- en regelgeving',
        'business_process'=>'Bedrijfsprocessen',
    ];

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function render(array $rows, string $domain, string $project, string $status = 'all'): string
    {
        if (!isset(self::DOMAINS[$domain]) || !preg_match('/^[1-9][0-9]*$/D',$project)
            || !in_array($status,['all','draft','approved','withdrawn'],true)) {
            throw new \InvalidArgumentException('knowledge_invalid_filter');
        }
        $html='<section class="office-knowledge"><h1>AI &amp; Kennismodel</h1>'
            .'<form method="get"><input type="hidden" name="project_id" value="'.self::e($project).'">'
            .'<label>Kennisgebied <select name="domain">';
        foreach (self::DOMAINS as $key=>$label) {
            $html.='<option value="'.self::e($key).'"'.($key===$domain?' selected':'').'>'.self::e($label).'</option>';
        }
        $html.='</select></label><label>Status <select name="status">';
        $labels=['all'=>'Alle','draft'=>'Concept','approved'=>'Goedgekeurd','withdrawn'=>'Ingetrokken'];
        foreach ($labels as $key=>$label) {
            $html.='<option value="'.$key.'"'.($key===$status?' selected':'').'>'.$label.'</option>';
        }
        $html.='</select></label><button type="submit">Filteren</button></form>'
            .'<table><thead><tr><th>Kennis</th><th>Revisie</th><th>Status</th><th>Bron</th><th>Historie</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            if ($status!=='all' && $row['status']!==$status) continue;
            $url='?'.http_build_query(['project_id'=>$project,'domain'=>$domain,'status'=>$status,'knowledge_id'=>$row['knowledge_id']]);
            $html.='<tr><td>'.self::e((string)$row['title']).'</td><td>'.(int)$row['revision']
                .'</td><td>'.self::e($labels[$row['status']]??'Onbekend').'</td><td>'.self::e((string)$row['source_reference'])
                .'</td><td><a href="'.self::e($url).'">Revisies bekijken</a></td></tr>';
        }
        return $html.'</tbody></table></section>';
    }
}
