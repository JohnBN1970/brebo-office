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

    public static function forms(string $domain, string $csrf, array $permissions, array $history = []): string
    {
        if (!isset(self::DOMAINS[$domain]) || !preg_match('/^[a-f0-9]{64}$/D',$csrf)) {
            throw new \InvalidArgumentException('knowledge_invalid_form');
        }
        $hidden='<input type="hidden" name="csrf" value="'.self::e($csrf).'">';
        $fields=static function(array $row): string {
            return '<label>Titel <input required name="title" maxlength="255" value="'.self::e((string)($row['title']??'')).'"></label>'
                .'<label>Kennisinhoud <textarea required name="content" maxlength="100000">'.self::e((string)($row['content']??'')).'</textarea></label>'
                .'<label>Bron <input required name="source" maxlength="1000" value="'.self::e((string)($row['source_reference']??'')).'"></label>';
        };
        $html='';
        if (($permissions['create']??false)===true) {
            $html.='<details><summary>Nieuwe kennis</summary><form method="post">'.$hidden
                .'<input type="hidden" name="action" value="create"><input type="hidden" name="domain" value="'.self::e($domain).'">'
                .$fields([]).'<button type="submit">Opslaan als concept</button></form></details>';
        }
        if (!$history) return $html;
        $latest=$history[0];
        $identity='<input type="hidden" name="knowledge_id" value="'.self::e((string)$latest['knowledge_id']).'">'
            .'<input type="hidden" name="revision" value="'.(int)$latest['revision'].'">';
        $html.='<section><h2>Revisiehistorie</h2>';
        foreach ($history as $row) {
            $html.='<details><summary>Revisie '.(int)$row['revision'].' – '.self::e((string)$row['status']).'</summary>'
                .'<h3>'.self::e((string)$row['title']).'</h3><pre>'.self::e((string)$row['content']).'</pre>'
                .'<p>Bron: '.self::e((string)$row['source_reference']).'</p>'
                .'<p>Auteur: '.self::e((string)$row['authored_by']).' / '.self::e((string)$row['authored_at']).'</p>'
                .'<p>Goedkeurder: '.self::e((string)($row['approved_by']??'')).' / '.self::e((string)($row['approved_at']??'')).'</p>'
                .'<p>Intrekking: '.self::e((string)($row['withdrawn_by']??'')).' / '.self::e((string)($row['withdrawn_at']??'')).' / '.self::e((string)($row['withdrawal_reason']??'')).'</p></details>';
        }
        if (($permissions['create']??false)===true) {
            $html.='<details><summary>Nieuwe revisie</summary><form method="post">'.$hidden.$identity
                .'<input type="hidden" name="action" value="revise">'.$fields($latest)
                .'<button type="submit">Nieuwe conceptrevisie opslaan</button></form></details>';
        }
        if (($permissions['review']??false)===true && $latest['status']==='draft') {
            $html.='<form method="post">'.$hidden.$identity.'<input type="hidden" name="action" value="approve">'
                .'<button type="submit">Goedkeuren</button></form>';
        }
        if (($permissions['withdraw']??false)===true && $latest['status']!=='withdrawn') {
            $html.='<details><summary>Kennis intrekken</summary><form method="post">'.$hidden.$identity
                .'<input type="hidden" name="action" value="withdraw"><label>Reden <textarea required name="reason" maxlength="1000"></textarea></label>'
                .'<button type="submit">Intrekking bevestigen</button></form></details>';
        }
        return $html.'</section>';
    }
}
