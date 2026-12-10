<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

/** Compact presentation of the existing authorized Finance overview, not a financial ledger. */
final class OfficeProjectSalesView
{
    private static function e(mixed $value): string
    {
        return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
    private static function money(string $amount): string
    {
        return self::e('€ '.number_format((float)$amount,2,',','.'));
    }
    private static function contractName(array $contract): string
    {
        return (string)($contract['contract_number']?:'#'.$contract['id']);
    }
    private static function contractStatus(array $contract): string
    {
        $status=(string)($contract['status']??'');
        return ['draft'=>'Concept','active'=>'Actief','signed'=>'Ondertekend','approved'=>'Goedgekeurd','completed'=>'Afgerond','cancelled'=>'Geannuleerd'][$status]??($status!==''?$status:'Niet vastgelegd');
    }
    private static function metric(string $label,string $value,bool $major=false): string
    {
        return '<div class="project-sales-metric'.($major?' is-major':'').'"><small>'.self::e($label).'</small><strong>'.self::money($value).'</strong></div>';
    }
    private static function icon(string $key): string
    {
        $paths=[
          'contract'=>'M6 3h8l4 4v14H6z M14 3v5h5 M9 15l2 2 4-5',
          'term'=>'M3 5h18v16H3z M7 2v6 M17 2v6 M3 10h18 M7 14h2 M12 14h2',
          'change'=>'M3 6h12 M3 12h8 M3 18h8 M18 10v10 M13 15h10',
          'invoice'=>'M5 3l2 2 3-2 2 2 3-2 2 2 2-2v18l-2-2-2 2-3-2-2 2-3-2-2 2z M8 9h8 M8 13h8 M8 17h4',
        ];
        return '<svg class="project-sales-icon" aria-hidden="true" focusable="false" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="'.$paths[$key].'"/></svg>';
    }
    private static function row(string $key,string $label,string $subtitle,string $action,string $body): string
    {
        return '<details class="project-sales-row"><summary>'.self::icon($key).'<span class="project-sales-row-title"><strong>'.self::e($label).'</strong><small>'.self::e($subtitle).'</small></span><span class="project-sales-row-action">'.self::e($action).'</span></summary><div class="project-sales-row-body">'.$body.'</div></details>';
    }
    private static function addForm(array $forms,string $key,string $label): string
    {
        return isset($forms[$key])?'<div class="project-sales-form"><h4>'.self::e($label).'</h4>'.$forms[$key].'</div>':'';
    }
    /** Trusted markup arguments originate solely from existing authorized server-side renderers. */
    public static function render(array $entries,array $forms,string $reconciliation,string $invoicesHtml,string $financeLink,?int $invoiceCount=null): string
    {
        $html='<section class="project-panel project-sales-dashboard" id="project-verkoop" aria-label="Verkoop"><div class="project-section-heading"><div><h2>Verkoop</h2><p class="project-muted">Contracten, termijnschema en facturatie · bedragen excl. btw</p></div></div>';
        $contractBody='';$termBody='';$changeBody='';$termCount=0;$changeCount=0;
        foreach($entries as $entry) {
            $contract=$entry['contract'];$value=$entry['value'];$name=self::contractName($contract);
            $html.='<article class="project-sales-contract"><div class="project-section-heading"><h3>Contract '.self::e($name).'</h3><span class="project-workspace-status">'.self::e(self::contractStatus($contract)).'</span></div>'
              .'<div class="project-sales-metrics">'
              .self::metric('Oorspronkelijke contractwaarde',$value['original'],true)
              .self::metric('Actuele contractwaarde',$value['current'],true)
              .self::metric('Goedgekeurd meerwerk',$value['approved_more'])
              .self::metric('Goedgekeurd minderwerk',$value['approved_less'])
              .self::metric('Geplande termijnen',$entry['planned_terms_total']).'</div>';
            if($entry['term_schedule_exceeded']) $html.='<p role="alert"><strong>Let op:</strong> de geplande termijnen overschrijden de actuele contractwaarde.</p>';
            $html.='</article>';
            $contractBody.='<p><strong>'.self::e($name).'</strong> · '.self::e($contract['client_name']??'Opdrachtgever niet vastgelegd').' · '.self::e(self::contractStatus($contract)).'</p>';
            $termCount+=count($entry['terms']);
            $changeCount+=count($entry['changes']);
            if($entry['terms']!==[]) {
                $termBody.='<h4>Contract '.self::e($name).'</h4><div class="project-table-scroll"><table><thead><tr><th>Termijn</th><th>Omschrijving</th><th>Bedrag</th><th>Status</th></tr></thead><tbody>';
                foreach($entry['terms'] as $term) $termBody.='<tr><td>'.(int)$term['term_number'].'</td><td>'.self::e($term['description']).'</td><td>'.self::money((string)$term['amount']).'</td><td>'.self::e($term['status']).'</td></tr>';
                $termBody.='</tbody></table></div>';
            }
            if($entry['changes']!==[]) {
                $changeBody.='<h4>Contract '.self::e($name).'</h4><div class="project-table-scroll"><table><thead><tr><th>Nummer</th><th>Omschrijving</th><th>Soort</th><th>Bedrag</th><th>Status</th></tr></thead><tbody>';
                foreach($entry['changes'] as $change) $changeBody.='<tr><td>'.self::e($change['change_number']).'</td><td>'.self::e($change['description']).'</td><td>'.self::e(match($change['change_type']){'more'=>'Meerwerk','less'=>'Minderwerk',default=>$change['change_type']}).'</td><td>'.self::money((string)$change['amount']).'</td><td>'.self::e($change['status']).'</td></tr>';
                $changeBody.='</tbody></table></div>';
            }
        }
        // Keep source reconciliation and warnings visible, not hidden under details.
        $html.=$reconciliation;
        if($entries===[]) $html.='<p class="project-workspace-empty">Voor dit project zijn nog geen contracten geregistreerd.</p>';
        $html.='<div class="project-sales-rows">';
        $contractSubtitle=count($entries)===1?self::contractName($entries[0]['contract']):count($entries).' contracten';
        $html.=self::row('contract','Contract',$contractSubtitle,isset($forms['contract'])?'Bekijken / nieuw':'Bekijken',($contractBody?:'<p>Geen contracten geregistreerd.</p>').self::addForm($forms,'contract','Nieuw contract'));
        $html.=self::row('term','Termijnschema',$termCount===0?'Nog geen termijnen':$termCount.' termijnen',isset($forms['term'])?'+ Termijn toevoegen':'Bekijken',($termBody?:'<p>Geen termijnen geregistreerd.</p>').self::addForm($forms,'term','Termijn toevoegen'));
        $html.=self::row('change','Meer- en minderwerk',$changeCount===0?'Geen wijzigingen':$changeCount.' wijzigingen',isset($forms['change'])?'+ Toevoegen':'Bekijken',($changeBody?:'<p>Geen wijzigingen geregistreerd.</p>').self::addForm($forms,'change','Meer- of minderwerk'));
        $invoiceSubtitle=$invoiceCount===null?'Beschikbaarheid niet vastgesteld':($invoiceCount===0?'Nog geen facturen':($invoiceCount>=200?'200 of meer facturen':$invoiceCount.($invoiceCount===1?' factuur':' facturen')));
        $html.=self::row('invoice','Verkoopfacturen',$invoiceSubtitle,'Facturen bekijken',$invoicesHtml!==''?$invoicesHtml:'<p>Verkoopfacturen niet beschikbaar voor deze omgeving of dit account.</p>');
        return $html.'</div>'.$financeLink.'</section>';
    }
}
