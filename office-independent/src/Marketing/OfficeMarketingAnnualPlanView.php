<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

final class OfficeMarketingAnnualPlanView
{
    /** Render only already authorized, validated data. No external publication or remote requests. */
    public static function render(array $draft, array $options=[]): string
    {
        $s=OfficeMarketingAnnualPlan::summary($draft);
        $h=OfficeMarketingLayout::h(...); $money=OfficeMarketingAnnualPlan::euro(...);
        $html='<section class="mk-panel" aria-label="Intern jaarplan"><h2>'.$h($draft['plan_brand']).' · '.$h($draft['plan_year']).'</h2>'
            .'<p class="mk-note">Intern jaarplan. Alle bedragen zijn gepland, exclusief btw. Geen werkelijke kosten, advertentieactivatie of publicatie.</p>'
            .'<div class="mk-kpis">';
        foreach (['total'=>'Jaarbegroting','work'=>'Werkzaamheden','media'=>'Media','unallocated'=>'Nog te alloceren media'] as $key=>$label) {
            $html.='<article class="mk-kpi" data-plan-metric="'.$key.'"><span class="mk-kpi-label">'.$h($label).'</span>'
                .'<strong class="mk-kpi-value">'.$h($money($s[$key])).'</strong></article>';
        }
        $html.='</div>';
        if ($s['unallocated']<0) $html.='<p class="mk-notice mk-error" role="alert">Campagneallocaties overschrijden het mediabudget.</p>';
        $html.='<h3>Begrotingsregels</h3><div class="mk-plan-table"><table><thead><tr><th>Soort</th><th>Omschrijving</th><th>Gepland</th></tr></thead><tbody>';
        foreach($s['budget'] as $row) $html.='<tr><td>'.$h($row['category']).'</td><td>'.$h($row['label']).'</td><td>'.$h($money($row['cents'])).'</td></tr>';
        $html.='</tbody></table></div><h3>Campagnekalender</h3><div class="mk-plan-table"><table><thead><tr><th>Campagne</th><th>Periode</th><th>Mediabudget</th><th>Toelichting</th></tr></thead><tbody>';
        foreach($s['campaigns'] as $row) {
            $html.='<tr><td>'.$h($row['label']).'</td><td>'.$h($row['start']).' – '.$h($row['end']).'</td><td>'.$h($money($row['cents'])).'</td><td>'.$h($row['note']).'</td></tr>';
        }
        $html.='</tbody></table></div><p>Totaal campagneallocaties: '.$h($money($s['allocated'])).'. Dit is onderdeel van het mediabudget, geen extra kostenpost.</p>';
        foreach(['audience'=>'Doelgroep','goal'=>'Doelstellingen','body'=>'Strategie en uitvoering','plan_kpis'=>'KPI’s en meetafspraken',
            'plan_channels'=>'Kanalen en content','plan_owners'=>'Verantwoordelijkheden','source_reference'=>'Interne bronverwijzing'] as $key=>$label) {
            if(trim($draft[$key])!=='') $html.='<h3>'.$h($label).'</h3><p>'.nl2br($h($draft[$key]),false).'</p>';
        }
        if(isset($options['url'])) {
            $url=$options['url'];
            $html.='<div class="mk-actions"><a href="'.$h($url('marketing/content')).'">Content &amp; SEO</a>'
                .'<a href="'.$h($url('marketing/campagnes')).'">Campagnes &amp; social</a>';
            if($draft['plan_year']!=='') $html.='<a href="'.$h($url('marketing',['jaar'=>$draft['plan_year']])).'">CRM-resultaten planjaar (alle merken)</a>';
            $html.='</div><p class="mk-note">Resultaten zijn nog niet automatisch per merk of plan toegewezen. Werkelijke kosten en conversies volgen via afzonderlijke koppelingen.</p>';
        }
        $errors=OfficeMarketingContentDraft::reviewErrors($draft);
        if($errors!==[]) $html.='<h3>Nog aan te vullen vóór beoordeling</h3><ul><li>'.implode('</li><li>',array_map($h,$errors)).'</li></ul>';
        return $html.'</section>';
    }
}
