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
        $html.='</tbody></table></div><h3>Campagnekalender</h3>'.self::calendar($s['campaigns']).'<div class="mk-plan-table"><table><thead><tr><th>Campagne</th><th>Periode</th><th>Mediabudget</th><th>Toelichting</th><th>Intake-ID</th></tr></thead><tbody>';
        foreach($s['campaigns'] as $row) {
            $html.='<tr><td>'.$h($row['label']).'</td><td>'.$h($row['start']).' – '.$h($row['end']).'</td><td>'.$h($money($row['cents'])).'</td><td>'.$h($row['note']).'</td><td>'.$h($row['campaign_id']??'Niet gekoppeld').'</td></tr>';
        }
        $html.='</tbody></table></div><p>Totaal campagneallocaties: '.$h($money($s['allocated'])).'. Dit is onderdeel van het mediabudget, geen extra kostenpost.</p>';
        $html.=self::results($s['campaigns'],$options['plan_results']??null);
        foreach(['audience'=>'Doelgroep','goal'=>'Doelstellingen','body'=>'Strategie en uitvoering','plan_kpis'=>'KPI’s en meetafspraken',
            'plan_channels'=>'Kanalen en content','plan_owners'=>'Verantwoordelijkheden','source_reference'=>'Interne bronverwijzing'] as $key=>$label) {
            if(trim($draft[$key])!=='') $html.='<h3>'.$h($label).'</h3><p>'.nl2br($h($draft[$key]),false).'</p>';
        }
        if(isset($options['url'])) {
            $url=$options['url'];
            $html.='<div class="mk-actions"><a href="'.$h($url('marketing/content')).'">Content &amp; SEO</a>'
                .'<a href="'.$h($url('marketing/campagnes')).'">Campagnes &amp; social</a>';
            if($draft['plan_year']!=='') $html.='<a href="'.$h($url('marketing',['jaar'=>$draft['plan_year']])).'">CRM-resultaten planjaar (alle merken)</a>';
            $html.='</div><p class="mk-note">De algemene CRM-resultatenlink omvat alle merken. Campagnemeting hierboven gebruikt uitsluitend de expliciet ingevoerde intake-campagne-ID’s. Finance- en advertentiegegevens zijn nog niet aangesloten.</p>';
        }
        $errors=OfficeMarketingContentDraft::reviewErrors($draft);
        if($errors!==[]) $html.='<h3>Nog aan te vullen vóór beoordeling</h3><ul><li>'.implode('</li><li>',array_map($h,$errors)).'</li></ul>';
        return $html.'</section>';
    }

    private static function calendar(array $campaigns): string
    {
        $h=OfficeMarketingLayout::h(...);
        if($campaigns===[]) return '<p class="mk-empty">Nog geen campagnes gepland.</p>';
        $html='<div class="mk-plan-table"><table class="mk-plan-calendar" aria-label="Campagnes per maand"><thead><tr><th>Campagne</th>';
        foreach(['Jan','Feb','Mrt','Apr','Mei','Jun','Jul','Aug','Sep','Okt','Nov','Dec'] as $month) $html.='<th scope="col">'.$month.'</th>';
        $html.='</tr></thead><tbody>';
        foreach($campaigns as $row) {
            $start=(int)substr($row['start'],5,2);$end=(int)substr($row['end'],5,2);
            $html.='<tr><th scope="row">'.$h($row['label']).'</th>';
            for($month=1;$month<=12;$month++) {
                $active=$month>=$start && $month<=$end;
                $html.='<td'.($active?' class="mk-plan-active"':'').'>'.($active?'●':'–').'</td>';
            }
            $html.='</tr>';
        }
        return $html.'</tbody></table></div><p class="mk-note">● = campagne gepland in deze maand (ook bij een gedeeltelijke maand).</p>';
    }

    private static function results(array $campaigns,?array $data): string
    {
        $h=OfficeMarketingLayout::h(...);
        $html='<h3>Werkelijke campagnegegevens uit CRM-intake</h3>';
        if($data===null) return $html.'<p class="mk-note">Sla het jaarplan op en laat het onafhankelijk goedkeuren om de werkelijke resultaten per gekoppelde campagne te bekijken.</p>';
        $html.='<p class="mk-note">Meetperiode: de geplande ontvangstperiode op basis van de bestaande intake-opslagdatum. Alleen expliciet opgegeven intake-campagne-ID’s, geen herkenning op naam. De ID-toewijzing moet de beheerder controleren. Gekoppelde leads zijn ontdubbeld, zonder junk; deals en gewonnen deals tonen de huidige stand. Eén lead of deal kan bij meerdere campagnes voorkomen; tel deze rijen niet op als unieke klanten. Werkelijke kosten en omzet zijn niet beschikbaar.</p>'
            .'<div class="mk-plan-table"><table aria-label="Werkelijke campagneresultaten"><thead><tr><th>Campagne</th><th>Ontvangen aanvragen</th><th>Geldige gekoppelde leads</th><th>Deals</th><th>Gewonnen deals</th></tr></thead><tbody>';
        foreach($campaigns as $row) {
            $id=$row['campaign_id'];$r=$id===null?null:($data[$id]??null);
            $html.='<tr><th scope="row">'.$h($row['label']).'</th>';
            if($id===null) $html.='<td colspan="4">Niet gekoppeld</td>';
            elseif(!is_array($r)||!($r['available']??false)) $html.='<td colspan="4">Niet beschikbaar</td>';
            else foreach(['requests','leads','deals','won'] as $key) $html.='<td>'.$h($r[$key]??'Niet beschikbaar').'</td>';
            $html.='</tr>';
        }
        return $html.'</tbody></table></div>';
    }
}
