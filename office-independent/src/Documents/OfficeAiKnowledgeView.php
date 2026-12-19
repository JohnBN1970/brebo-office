<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceAdvice.php';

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

    public static function render(array $rows, string $domain, string $project, string $status = 'all', bool $embedded = false): string
    {
        if (!isset(self::DOMAINS[$domain]) || !preg_match('/^[1-9][0-9]*$/D',$project)
            || !in_array($status,['all','draft','approved','withdrawn'],true)) {
            throw new \InvalidArgumentException('knowledge_invalid_filter');
        }
        $html='<section class="office-knowledge">'.($embedded?'<h2>Kennisregels</h2>':'<h1>AI &amp; Kennismodel</h1>')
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


    /** Independent reviewer sees the exact content and source before an approval action. */
    public static function reviewPanel(array $history,string $actor,string $csrf,bool $mayReview,string $withdrawCsrf='',string $retryReason='',bool $retryWithdrawal=false,array $revisionForm=[],bool $own=false): string
    {
        if (!$history) return '';
        $latest=$history[0];
        $html='<section class="office-knowledge"><h2>Bron en revisie beoordelen</h2>'
            .'<p>Goedkeuring maakt uitsluitend deze revisie beschikbaar voor de bestaande kennisconsumenten. Voor goedkeuring van een eigen revisie is een apart recht nodig.</p>';
        foreach($history as $i=>$row) {
            $html.='<details'.($i===0?' open':'').'><summary>Revisie '.(int)$row['revision'].' — '.self::e((string)$row['status']).'</summary>'
                .'<h3>'.self::e((string)$row['title']).'</h3><p>Bron: '.self::e((string)$row['source_reference']).'</p>'
                .'<p>Auteur: '.self::e((string)$row['authored_by']).' / '.self::e((string)$row['authored_at']).'</p>'
                .(($row['self_approved']??0)?'<p>Eigen revisie goedgekeurd</p>':'')
                .'<p>Goedkeurder: '.self::e((string)($row['approved_by']??'')).' / '.self::e((string)($row['approved_at']??'')).'</p>'
                .'<p>Intrekking: '.self::e((string)($row['withdrawn_by']??'')).' / '.self::e((string)($row['withdrawn_at']??'')).' / '.self::e((string)($row['withdrawal_reason']??'')).'</p>';
            $rule=json_decode((string)$row['content'],true);
            if (is_array($rule)&&($rule['schema']??null)==='mjop_advice_v1') {
                $html.='<dl>';
                foreach(['classification'=>'Bouwdeelcode','material'=>'Materiaal','description'=>'Maatregel','kind'=>'Type maatregel','defect_code'=>'Gebrekcode','cycle_years'=>'Cyclus (jaren)','cycle_basis'=>'Referentiebasis','building_year_fallback'=>'Bouwjaar als terugval','unit'=>'Eenheid','price_year'=>'Prijspeil'] as $key=>$label) {
                    $v=$rule[$key]??null;
                    $value=is_bool($v)?($v?'Ja':'Nee'):(is_scalar($v)?(string)$v:'Onbekend');
                    $html.='<dt>'.self::e($label).'</dt><dd>'.self::e($value).'</dd>';
                }
                $price=$rule['unit_cost_cents']??null;
                $html.='<dt>Eenheidsraming (EUR, excl. btw)</dt><dd>'.self::e(is_int($price)&&$price>=0?intdiv($price,100).','.str_pad((string)($price%100),2,'0',STR_PAD_LEFT):'Onbekend').'</dd></dl>';
            }
            $html.='<details'.($i===0&&(!is_array($rule)||($rule['schema']??null)!=='mjop_advice_v1')?' open':'').'><summary>Exacte broninhoud en integriteitshash</summary><pre>'.self::e((string)$row['content']).'</pre><p>SHA-256: '.self::e((string)$row['content_sha256']).'</p></details></details>';
        }
        if ($mayReview && $latest['status']==='draft' && (((string)$latest['authored_by']===$actor)===$own)
            && preg_match('/^[a-f0-9]{64}$/D',$csrf)
            && hash_equals((string)$latest['content_sha256'],hash('sha256',(string)$latest['content']))) {
            $html.='<form method="post" class="office-dossier-form"><input type="hidden" name="csrf" value="'.self::e($csrf).'">'
                .'<input type="hidden" name="action" value="'.($own?'approve_own':'approve').'"><input type="hidden" name="knowledge_id" value="'.self::e((string)$latest['knowledge_id']).'">'
                .'<input type="hidden" name="revision" value="'.(int)$latest['revision'].'"><input type="hidden" name="content_hash" value="'.self::e((string)$latest['content_sha256']).'">'
                .'<button type="submit">'.($own?'Eigen revisie goedkeuren':'Deze revisie goedkeuren').'</button><input type="hidden" name="form_complete" value="1"></form>';
        }
        if (in_array($latest['status'],['draft','approved'],true)
            && preg_match('/^[a-f0-9]{64}$/D',$withdrawCsrf)
            && hash_equals((string)$latest['content_sha256'],hash('sha256',(string)$latest['content']))) {
            $html.='<details'.($retryWithdrawal?' open':'').'><summary>Kennis intrekken</summary>'
                .'<p>Deze bron wordt niet meer gebruikt voor nieuwe adviezen. Eerdere dossier- en rapportrevisies blijven behouden. Geef een controleerbare reden.</p>'
                .'<form class="office-dossier-form" method="post"><input type="hidden" name="action" value="withdraw">'
                .'<input type="hidden" name="csrf" value="'.self::e($withdrawCsrf).'"><input type="hidden" name="knowledge_id" value="'.self::e((string)$latest['knowledge_id']).'">'
                .'<input type="hidden" name="revision" value="'.(int)$latest['revision'].'"><input type="hidden" name="content_hash" value="'.self::e((string)$latest['content_sha256']).'">'
                .'<input type="hidden" name="expected_status" value="'.self::e((string)$latest['status']).'">'
                .'<label>Reden intrekking<textarea name="reason" required maxlength="1000">'.self::e($retryReason).'</textarea></label>'
                .'<button type="submit">Intrekking bevestigen</button><input type="hidden" name="form_complete" value="1"></form></details>';
        }
        if($revisionForm)$html.=self::revisionEditor($latest,$revisionForm);
        return $html.'</section>';
    }

    private static function revisionEditor(array $row,array $form):string
    {
        $csrf=$form['csrf']??'';
        if(!is_string($csrf)||!preg_match('/^[a-f0-9]{64}$/D',$csrf)||!is_array($form['fields']??null))return '';
        $fields=$form['fields'];
        $raw=static fn(string $key):string=>is_string($fields[$key]??null)?$fields[$key]:'';
        $value=static fn(string $key):string=>self::e($raw($key));
        $html='<details'.(!empty($form['retry'])?' open':'').'><summary>Onderhoudskennis reviseren</summary>'
            .'<p>Er wordt een nieuwe conceptrevisie gemaakt. Een eerdere goedgekeurde versie is daarna niet meer beschikbaar voor nieuwe adviezen totdat de nieuwe versie is goedgekeurd. De historie blijft behouden.</p>'
            .'<form class="office-dossier-form" method="post"><input type="hidden" name="action" value="revise">'
            .'<input type="hidden" name="csrf" value="'.self::e($csrf).'"><input type="hidden" name="knowledge_id" value="'.self::e((string)$row['knowledge_id']).'">'
            .'<input type="hidden" name="revision" value="'.(int)$row['revision'].'"><input type="hidden" name="content_hash" value="'.self::e((string)$row['content_sha256']).'">'
            .'<input type="hidden" name="expected_status" value="'.self::e((string)$row['status']).'">';
        foreach(['title'=>['Titel',255],'source'=>['Bron / document en revisie',1000],'classification'=>['Bouwdeelcode',100],
            'material'=>['Materiaal',180],'defect_code'=>['Gebrekcode (optioneel)',100],'unit'=>['Eenheid',30]] as $key=>[$label,$max]){
            $html.='<label>'.self::e($label).' <input name="knowledge_rule['.$key.']" maxlength="'.$max.'" value="'.$value($key).'"'.($key==='defect_code'?'':' required').'></label>';
        }
        $html.='<label>Maatregel <textarea name="knowledge_rule[description]" required maxlength="2000">'.$value('description').'</textarea></label>';
        foreach(['kind'=>['herstel'=>'Herstel','vervanging'=>'Vervanging','preventief'=>'Preventief','verbetering'=>'Verbetering'],
            'cycle_basis'=>['maintenance'=>'Laatste onderhoud','installation'=>'Plaatsing of vervanging'],
            'building_year_fallback'=>['0'=>'Nee','1'=>'Ja, mits gecontroleerd']] as $key=>$options){
            $label=['kind'=>'Type maatregel','cycle_basis'=>'Referentiebasis','building_year_fallback'=>'Bouwjaar als terugval'][$key];
            $html.='<label>'.self::e($label).' <select name="knowledge_rule['.$key.']" required><option value="">Kies</option>';
            foreach($options as $option=>$label)$html.='<option value="'.self::e((string)$option).'"'.($raw($key)===(string)$option?' selected':'').'>'.self::e($label).'</option>';
            $html.='</select></label>';
        }
        $html.='<label>Herkomstsoort bronprijs <select name="knowledge_rule[price_kind]"><option value="">Kies bij een prijs</option>';
        foreach(\Brebo\Office\Maintenance\OfficeMaintenanceAdvice::PRICE_KINDS as $option=>$label)$html.='<option value="'.self::e($option).'"'.($raw('price_kind')===$option?' selected':'').'>'.self::e($label).'</option>';
        $html.='</select></label><p>Alleen een goedgekeurde onderhoudsraming wordt als voorstel overgenomen. Andere prijssoorten blijven bronbewijs.</p>';
        $html.='<label>Cyclus (jaren) <input name="knowledge_rule[cycle_years]" type="number" min="0" max="100" step="1" required value="'.$value('cycle_years').'"></label>'
            .'<label>Bronraming excl. btw (optioneel) <input name="knowledge_rule[unit_cost_euros]" inputmode="decimal" maxlength="14" value="'.$value('unit_cost_euros').'"></label>'
            .'<label>Prijspeil bron <input name="knowledge_rule[price_year]" type="number" min="1900" max="2260" value="'.$value('price_year').'"></label>'
            .'<button type="submit">Nieuwe conceptrevisie opslaan</button><input type="hidden" name="form_complete" value="1"></form></details>';
        return $html;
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
                .(($row['self_approved']??0)?'<p>Eigen revisie goedgekeurd</p>':'')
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
