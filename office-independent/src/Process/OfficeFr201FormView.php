<?php
declare(strict_types=1);
namespace Brebo\Office\Process;

/**
 * FR-201 supplement form for the existing CRM lead.
 * Controller must authenticate, authorize lead access, validate CSRF and
 * dispatch to OfficeFr201Repository. This renderer performs NO writes.
 */
final class OfficeFr201FormView
{
    /** Lead master fields are displayed by CRM, never duplicated here. */
    private const MASTER_FIELDS = [
        'channel', 'source_reference', 'contact_name', 'contact_email',
        'customer_question', 'relation_id', 'owner_user_id', 'received_at',
    ];

    public static function render(
        int $leadId,
        array $supplement,
        int $revision,
        string $trustedActionUrl,
        string $csrfToken,
        bool $canEdit,
        array $context = []
    ): string {
        if ($leadId < 1 || $revision < 0 || $trustedActionUrl === '' || $csrfToken === '') return '';
        require_once __DIR__.'/OfficeFr201Intake.php';
        require_once __DIR__.'/OfficeLeadQualification.php';
        require_once __DIR__.'/OfficeLeadQualificationReview.php';
        $h = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<section class="office-fr201 office-dossier-panel" aria-label="FR-201 klantvraag en intake">'
            .'<h3>FR-201 · Klantvraag en intake <small>v1.0</small></h3>'
             .'<p>Beantwoord wat al bekend is. Ontbrekende gegevens kunnen later worden aangevuld; de oorspronkelijke lead en herkomst blijven leidend.</p>';
        if (!$canEdit) {
            $html .= '<p>Alleen lezen; geen bewerkrechten.</p><dl>';
            foreach (OfficeFr201Intake::fields() as $key => $field) {
                if (in_array($key, self::MASTER_FIELDS, true)) continue;
                $value=$supplement[$key]??'';
                if (!is_string($value) || trim($value)==='') continue;
                $html .= '<dt>'.$h($field['label']).'</dt><dd>'.nl2br($h($value),false).'</dd>';
            }
            return $html.'</dl>'.self::qualification($supplement,false,$context!==[]).self::review($supplement,false,$context).'</section>';
        }
        $html .= '<form class="office-dossier-form" method="post" action="'.$h($trustedActionUrl).'">'
            .'<input type="hidden" name="csrf_token" value="'.$h($csrfToken).'">'
            .'<input type="hidden" name="lead_id" value="'.$leadId.'">'
            .'<input type="hidden" name="expected_revision" value="'.$revision.'">'
            .'<input type="hidden" name="fr201_action" value="save_supplement">'.self::qualification($supplement,true,$context!==[]);
        $sections = [
            'Opdracht en gewenste uitkomst' => ['desired_result', 'scope', 'reason'],
            'Gebouw, materialen en bewijsstukken' => ['location', 'materials', 'quantities', 'documents'],
            'Planning, budget en ontbrekende informatie' => ['planning', 'budget', 'uncertainties', 'next_action'],
        ];
        $rendered = [];
        foreach ($sections as $heading => $keys) {
            $technical=$heading==='Gebouw, materialen en bewijsstukken';
            if ($technical) $html.='<details><summary>Reeds ontvangen technische gegevens (optioneel; verdere uitwerking in Deal)</summary>';
            $html .= '<fieldset><legend>'.$h($heading).'</legend><div class="office-fr201-fields">';
            foreach ($keys as $key) {
                $field = OfficeFr201Intake::fields()[$key] ?? null;
                if ($field === null || in_array($key, self::MASTER_FIELDS, true)) continue;
                $value = $supplement[$key] ?? '';
                if (!is_string($value)) $value = '';
                $html .= '<label>'.$h($field['label']).' <small>'.($field['required']?'Verplicht voor complete intake':'Optioneel').' · '.($value===''?'Onbekend':'FR-201 aanvulling').'</small><textarea name="fr201['.$h($key).']" rows="2" maxlength="10000">'.$h($value).'</textarea></label>';
                $rendered[$key] = true;
            }
            $html .= '</div></fieldset>';
            if ($technical) $html.='</details>';
        }
        $html .= '<details><summary>Aanvullende FR-201 registratie</summary><fieldset><legend>Contact en registratie</legend><div class="office-fr201-fields">';
        foreach (OfficeFr201Intake::fields() as $key => $field) {
            if (isset($rendered[$key]) || in_array($key, self::MASTER_FIELDS, true)) continue;
            $value = $supplement[$key] ?? '';
            if (!is_string($value)) $value = '';
            $html .= '<label>'.$h($field['label']).' <small>'.($field['required']?'Verplicht voor complete intake':'Optioneel').' · '.($value===''?'Onbekend':'FR-201 aanvulling').'</small><textarea name="fr201['.$h($key).']" rows="2" maxlength="10000">'.$h($value).'</textarea></label>';
        }
        $html .= '</div></fieldset></details>';
        $html .= self::review($supplement,true,$context);
        $html .= '<label>Reden van wijziging <input type="text" name="change_reason" maxlength="500" required></label>'
            .'<button type="submit">Aanvullingen opslaan</button>';
        if ($context!==[]) foreach (OfficeLeadQualificationReview::DECISIONS as $code=>$label) $html.='<button type="submit" name="fr201_decision" value="'.$h($code).'">'.$h($label).' — besluit vastleggen</button>';
        $html.='</form></section>';
        return $html;
    }

    private static function review(array $data,bool $editable,array $context): string
    {
        if ($context===[]) return '';
        $h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $relation=$context['relation']??[];
        $lead=$context['lead']??[];
        $html='<fieldset><legend>Opdrachtgever en herkomst</legend><dl class="office-dossier-facts">';
        foreach (['Opdrachtgever'=>$relation['display_name']??'','Statutaire naam'=>$relation['legal_name']??'','KvK (zakelijk)'=>$relation['chamber_of_commerce']??'','Contactpersoon'=>$lead['contact_name']??'','Telefoon relatie'=>$relation['phone']??'','E-mail'=>$lead['contact_email']??'','Verantwoordelijke'=>$lead['owner_operator_id']??'','Klantvraag'=>$lead['description']??''] as $label=>$value) {
            $html.='<dt>'.$h($label).'</dt><dd>'.$h($value?:'Onbekend').' <small>CRM · '.($value?'bekend':'aanvullen via lead of relatie').'</small></dd>';
        }
        $html.='</dl></fieldset><fieldset><legend>Advies en zakelijke controles</legend><p>'.$h(OfficeLeadQualificationReview::advice($data)).'</p><p><a href="https://insolventies.rechtspraak.nl/" target="_blank" rel="noopener noreferrer">Gratis Centraal Insolventieregister openen</a> · Zoek uitsluitend op KvK van een bevestigde Nederlandse rechtspersoon. Geen treffer bewijst geen kredietwaardigheid. Geen automatische aanvraag, ook niet bij Debtt.</p>';
        if (!empty($data['cir_identity'])&&$data['cir_identity']!==OfficeLeadQualificationReview::identity($relation)) $html.='<p>Relatie gewijzigd: eerdere zakelijke controle is niet meer geldig. Wis het resultaat vóór hercontrole.</p>';
        foreach (OfficeLeadQualificationReview::FIELDS as $key=>[$label,$choices]) {
            $value=$data[$key]??($choices?'unknown':'');
            $html.='<label>'.$h($label).' <small>'.($value===''||$value==='unknown'?'Onbekend':'Handmatig vastgelegd').' · '.(in_array($key,['customer_type','fit'],true)?'Kernvraag':'Indien toepasselijk').'</small>';
            if (!$editable) $html.='<span>'.$h($choices[$value]??($value?:'Onbekend')).'</span>';
            elseif ($choices) {
                $html.='<select name="fr201['.$h($key).']">';
                foreach($choices as $code=>$text)$html.='<option value="'.$h($code).'"'.($value===$code?' selected':'').'>'.$h($text).'</option>';
                $html.='</select>';
            } else $html.='<input name="fr201['.$h($key).']" type="'.(in_array($key,['cir_date','debtt_date'],true)?'date':'text').'" maxlength="2000" value="'.$h($value).'">';
            $html.='</label>';
        }
        $html.='</fieldset><fieldset><legend>Verwachte opdrachtomzet excl. btw</legend>';
        $e=$context['estimate']??['count'=>0,'reason'=>'Niet beschikbaar'];
        $html.='<p>Vergelijking: gelijke set diensten, EUR, maximaal één bedrag per Deal. Vastgelegde contractprijs of geaccepteerde calculatie-offerte bij een gegunde Deal, dan wel gecontroleerde externe calculatie; geen winst of gunningskans.</p><p>Vergelijkbare Deals: '.(int)$e['count'].'.</p>';
        if(isset($e['low'])) $html.='<p><strong>€ '.number_format($e['low']/100,0,',','.').' – € '.number_format($e['high']/100,0,',','.').'</strong> (mediaan € '.number_format($e['median']/100,0,',','.').')</p><p>'.(int)$e['contract'].' contractprijzen, '.(int)$e['calc'].' calculatie-offertes. Historische spreiding, hoge onzekerheid: omvang, prijspeil en materialen zijn nog niet genormaliseerd.</p>';
        else $html.='<p>'.$h($e['reason']).'</p>';
        $html.='</fieldset><fieldset><legend>Menselijk kwalificatiebesluit</legend><p>'.$h(OfficeLeadQualificationReview::DECISIONS[$data['decision']??'']??'Nog geen besluit').'</p>';
        if(isset($data['decision_at']))$html.='<p>'.$h($data['decision_at']).' · account '.$h($data['decision_actor']??'').' · '.$h($data['decision_reason']??'').'</p>';
        if($editable)$html.='<p>Opslaan zonder besluit trekt een eerder besluit in. Doorzetten registreert de kwalificatie; maak daarna bewust de Deal aan.</p>';
        if(!empty($context['history'])){
            $html.='<details><summary>Besluithistorie</summary><ul>';
            foreach($context['history'] as $row){
                $event=json_decode((string)($row['data_json']??''),true);
                $html.='<li>Revisie '.(int)$row['revision'].' · '.$h($row['actor_operator_id']).' · '.$h($event['decision_at']??'').' · '.$h(OfficeLeadQualificationReview::DECISIONS[$event['decision']??'']??'Aanvulling').' · '.$h($row['reason']).'</li>';
            }
            $html.='</ul></details>';
        }
        return $html.'</fieldset>';
    }

    private static function qualification(array $data,bool $editable,bool $expanded=false): string
    {
        $h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<fieldset><legend>Lead kwalificeren</legend><p>Willen en kunnen we de aanvraag behandelen? Technische uitwerking hoort bij de Deal.</p>';
        $services=OfficeLeadQualification::services($data);
        $html.='<h4>Gevraagde dienstverlening</h4><div class="office-fr201-services">';
        if ($editable) {
            $html.='<input type="hidden" name="fr201[qual_services][]" value="">';
            foreach (OfficeLeadQualification::SERVICES as $code=>$label) {
                $html.='<label><input type="checkbox" name="fr201[qual_services][]" value="'.$h($code).'"'.(in_array($code,$services,true)?' checked':'').'> '.$h($label).'</label>';
            }
        } else {
            $html.='<p>'.$h($services===[]?'Nog onbekend':implode(', ',array_map(static fn(string $s):string=>OfficeLeadQualification::SERVICES[$s],$services))).'</p>';
        }
        $html.='</div><div class="office-fr201-fields">';
        foreach (OfficeLeadQualification::questions() as $key=>$field) {
            if ($expanded&&in_array($key,['qual_credit','qual_credit_result'],true)) continue;
            $answer=OfficeLeadQualification::answer($data,$key);
            if ($key==='qual_credit_result'&&OfficeLeadQualification::answer($data,'qual_credit')!=='yes') continue;
            $html.='<label>'.$h($field['label']);
            if ($editable) {
                $html.='<select name="fr201['.$h($key).']">';
                foreach ($field['options'] as $code=>$label) $html.='<option value="'.$h($code).'"'.($answer===$code?' selected':'').'>'.$h($label).'</option>';
                $html.='</select>';
            } else $html.='<span>'.$h($field['options'][$answer]).'</span>';
            $html.='</label>';
        }
        foreach (OfficeLeadQualification::details() as $key=>$label) {
            if ($expanded&&$key==='qual_credit_ref') continue;
            if ($key==='qual_credit_ref'&&OfficeLeadQualification::answer($data,'qual_credit')!=='yes') continue;
            $value=is_string($data[$key]??null)?$data[$key]:'';
            $html.='<label>'.$h($label).($editable?'<input type="'.($key==='qual_followup_date'?'date':'text').'" name="fr201['.$h($key).']" maxlength="2000" value="'.$h($value).'">':'<span>'.$h($value).'</span>').'</label>';
        }
        $html.='</div><div class="office-fr201-actions"><h4>Openstaande acties</h4><p>Na opslaan worden de acties opnieuw bepaald. Creditbeoordeling blijft intern.</p>';
        $actions=OfficeLeadQualification::actions($data);
        if ($actions===[]) $html.='<p>Geen open vragen volgens de huidige antwoorden. Dit is geen automatische vrijgave.</p>';
        else { $html.='<ul>';foreach ($actions as $key=>$action) {if($expanded&&str_starts_with($key,'credit_'))continue; $html.='<li>'.$h($action).'</li>';}$html.='</ul>'; }
        return $html.'</div></fieldset>';
    }
}

