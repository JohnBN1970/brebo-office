<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

/** Presentation only: canonical project, route authorization and feature gates stay with the caller. */
final class OfficeProjectWorkspace
{
    public const PRIMARY = [
        'overzicht'=>'Overzicht', 'werkvoorbereiding'=>'Werkvoorbereiding',
        'uitvoering'=>'Uitvoering', 'arbeid-inzet'=>'Arbeid', 'finance'=>'Finance', 'dossier'=>'Dossier',
    ];

    public const SECTIONS = [
        'werkvoorbereiding'=>[
            'werkvoorbereiding'=>'Projectinrichting / kick-off', 'gebouwen'=>'Gebouwen',
            'planning'=>'Basisplanning', 'inkoop'=>'Inkoop',
            'wbs-rbs'=>'Werkpakketten en instructies', 'vgm'=>'Veiligheid',
        ],
        'uitvoering'=>[
            'uitvoering'=>'Werkplanning en voortgang',
            'extra-werk'=>'Meer- en minderwerk', 'oplevering'=>'Oplevering',
        ],
        'finance'=>['werkbegroting'=>'Werkbegroting', 'verkoop'=>'Opdracht en facturatie'],
    ];

    public static function resolve(string $tab): string
    {
        return match ($tab) {
            'werk', 'kickstart' => 'werkvoorbereiding',
            'werkpakketten' => 'wbs-rbs',
            'inzet', 'arbeid' => 'arbeid-inzet',
            'financieel', 'finance' => 'werkbegroting',
            default => $tab,
        };
    }

    public static function group(string $tab): string
    {
        $tab = self::resolve($tab);
        foreach (self::SECTIONS as $group => $sections) {
            if (isset($sections[$tab])) return $group;
        }
        return $tab;
    }

    /** Fixed icon/label pairs, matching the agreed project card design. */
    private const DESCRIPTIONS = [
        'overzicht'=>'Tijd, informatie en geld','finance'=>'Kosten en resultaat','gebouwen'=>'Projectlocaties','werk'=>'Planning en uitvoering',
        'werkbegroting'=>'Budgetbewaking','arbeid-inzet'=>'Personeel en uren',
        'inkoop'=>'Bestellen en leveren','verkoop'=>'Opdracht en facturatie',
        'dossier'=>'Informatie en communicatie','vgm'=>'Veiligheid en gezondheid',
        'werkvoorbereiding'=>'Project uitvoeringsgereed maken','wbs-rbs'=>'Voorbereiden en vrijgeven',
        'planning'=>'Werkzaamheden inplannen','uitvoering'=>'Voortgang en meldingen',
        'extra-werk'=>'Afwijkende werkzaamheden','oplevering'=>'Controle en afronding',
    ];
    private const ICONS = [
        'overzicht'=>'M3 3h7v7H3z M14 3h7v4h-7z M3 14h7v7H3z M14 11h7v10h-7z',
        'werk'=>'M14 6 18 2l4 4-4 4M13 7l4 4-9 10a2.1 2.1 0 0 1-3-3L14 8M2 5l4-3 5 5',
        'werkbegroting'=>'M6 3h12v18H6z M9 7h6v3H9z M9 14h1 M14 14h1 M9 17h1 M14 17h1',
        'arbeid-inzet'=>'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8 M22 21v-2a4 4 0 0 0-3-3.87 M16 3.13a4 4 0 0 1 0 7.75',
        'inkoop'=>'M2 3h2l3 13h12l3-10H5 M9 21h.01 M19 21h.01',
        'verkoop'=>'M3 6h18v15H3z M3 6l12-3h4v3 M21 12h-6v4h6 M17 14h.01',
        'dossier'=>'M3 7V4h7l3 3h8v3 M3 7h10 M3 7v13h16l3-10H7l-4 10',
        'vgm'=>'M12 2 3 6v6c0 5 5 9 9 10 4-1 9-5 9-10V6z M8 12l3 3 5-6',
        'werkvoorbereiding'=>'M5 19l-2 2 M7 17l-3-3 4-5 4-1 4-4 5-1-1 5-4 4-1 4-5 4z M14 10h.01 M8 19l-2 3 M5 16l-3 2',
        'wbs-rbs'=>'M12 2 3 7v10l9 5 9-5V7z M3 7l9 5 9-5 M12 12v10 M7.5 4.5l9 5v4',
        'planning'=>'M3 5h18v16H3z M7 2v6 M17 2v6 M3 10h18 M7 14h2 M12 14h2 M7 18h2 M12 18h2',
        'uitvoering'=>'M14 6 18 2l4 4-4 4 M13 7l4 4-9 10a2.1 2.1 0 0 1-3-3L14 8 M2 5l4-3 5 5',
        'extra-werk'=>'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20 M12 7v10 M7 12h10',
        'oplevering'=>'M8 3H5v19h14V3h-3 M8 2h8v4H8z M8 13l3 3 5-6',
        'gebouw'=>'M3 22V7h8V2h10v20 M1 22h22 M7 11h.01 M7 15h.01 M15 6h2 M15 10h2 M15 14h2 M15 18h2',
    ];

    private static function icon(string $key): string
    {
        return '<svg class="project-workspace-icon" aria-hidden="true" focusable="false" width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="'.self::ICONS[match ($key) { 'finance'=>'werkbegroting', 'gebouwen'=>'gebouw', default=>$key }].'"/></svg>';
    }

    /** Header uses only the currently authorized canonical project values. */
    public static function heading(string $title,string $code,int $id,string $status,?string $award=null): string
    {
        $e=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $meta='Project '.$id.($code!==''?' · '.$e($code):'').($award!==null&&$award!==''?' · '.$e($award):'');
        return '<div id="project-gegevens" class="project-workspace-heading"><div class="project-workspace-heading-icon">'.self::icon('gebouw').'</div>'
            .'<div class="project-workspace-heading-text"><h1>'.$e($title).'</h1><p>'.$meta.'</p></div>'
            .'<span class="project-workspace-status" aria-label="Projectstatus">'.$e($status).'</span></div>';
    }

    public static function phaseChevron(string $status): string
    {
        require_once dirname(__DIR__).'/Intake/OfficePhaseChevronView.php';
        return \Brebo\Office\Intake\OfficePhaseChevronView::project($status);
    }

    /** Project report overlay: geometry is data, CSS lives in office-project.css. */
    public static function reportMarker(int $id,int $x,int $y,string $status): string
    {
        if ($id < 1 || $x < 0 || $x > 1000000 || $y < 0 || $y > 1000000) return '';
        $cx=number_format($x/10000,4,'.','').'%';
        $cy=number_format($y/10000,4,'.','').'%';
        $class=match($status) {'accepted'=>'accepted','recheck'=>'recheck',default=>'open'};
        $radius=max(12,4+strlen((string)$id)*4);
        return '<svg class="project-report-markers" aria-hidden="true" focusable="false" width="100%" height="100%">'
            .'<circle class="project-report-marker-'.$class.'" cx="'.$cx.'" cy="'.$cy.'" r="'.$radius.'"/>'
            .'<text x="'.$cx.'" y="'.$cy.'" dy=".35em">'.$id.'</text></svg>';
    }

    public static function navigation(string $base, string $active, array $available): string
    {
        $e=static fn(string $value):string=>htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $link=static function(string $key,string $label,bool $current)use($base,$e):string {
            return '<a class="project-workspace-tile"'.($current?' aria-current="page"':'').' href="'.$e($base.'&tab='.$key).'">'
                .self::icon($key).'<span class="project-workspace-tile-label">'.$e($label).'</span>'
                .'<small class="project-workspace-tile-description">'.$e(self::DESCRIPTIONS[$key]).'</small></a>';
        };
        $group=self::group($active);
        $html='<nav class="office-dossier-nav project-workspace-nav" aria-label="Projectdossier onderdelen">';
        foreach(self::PRIMARY as $key=>$label) {
            if(isset($available[self::resolve($key)])) $html.=$link($key,$label,$group===$key);
        }
        $html.='</nav>';
        if(isset(self::SECTIONS[$group])) {
            $html.='<nav class="office-dossier-nav project-work-nav project-workspace-nav" aria-label="'.$e(self::PRIMARY[$group]).' onderdelen">';
            foreach(self::SECTIONS[$group] as $key=>$label) {
                if(isset($available[$key])) $html.=$link($key,$label,self::resolve($active)===$key);
            }
            $html.='</nav>';
        }
        return $html;
    }

    /** These counts refer to accessible registrations; never imply final release. */
    public static function handoverSummary(int $total,int $open,int $review,int $accepted,int $blocking): string
    {
        $html='<div class="project-handover-metrics" aria-label="Toegankelijke restpunten">';
        foreach(['Restpunten'=>$total,'Open / herstel'=>$open,'Hercontrole'=>$review,'Akkoord'=>$accepted,'Blokkades'=>$blocking] as $label=>$value) {
            $html.='<div class="project-handover-metric"><small>'.$label.'</small><strong>'.max(0,$value).'</strong></div>';
        }
        return $html.'</div>';
    }

    /** WBS remains the canonical store; the project leader sees a practical package list. */
    public static function packages(array $nodes,string $base,string $csrf,bool $write,bool $release): string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='';
        $cards='';
        $options='<option value="">Zelfstandig werkpakket</option>';
        foreach(array_slice($nodes,0,200) as $node) {
            $id=(int)$node['id'];
            $label=$node['code'].' — '.$node['title'];
            $options.='<option value="'.$id.'">'.$e($label).'</option>';
            $description=trim((string)($node['description']??''));
            $cards.='<article class="project-package-card"><div class="project-package-card-head">'.self::icon('wbs-rbs')
              .'<div><small>'.$e($node['code']).'</small><h3>'.$e($node['title']).'</h3></div></div>'
              .'<p class="project-package-description">'.($description!==''?nl2br($e($description),false):'Nog geen werkomschrijving.').'</p>';
            if ($release) $cards.='<a class="project-workspace-action" href="'.$e('/office-test/projecten/werkpakketten?id='.(int)$node['project_id'].'&node='.$id).'">Instructies en OnSite-vrijgave</a>';
            if ($write && isset($node['revision'])) {
                $cards.='<details class="project-dossier-tools"><summary>Werkpakket bewerken</summary>'
                  .'<form class="office-dossier-form" method="post" action="'.$e($base.'&tab=wbs-rbs').'">'
                  .'<input type="hidden" name="csrf" value="'.$e($csrf).'"><input type="hidden" name="breakdown_action" value="update_wbs">'
                  .'<input type="hidden" name="node_id" value="'.$id.'"><input type="hidden" name="revision" value="'.(int)$node['revision'].'">'
                  .'<label>Naam werkzaamheden<input name="title" maxlength="200" required value="'.$e($node['title']).'"></label>'
                  .'<label>Werkomschrijving<textarea name="description" rows="4" maxlength="16000">'.$e($node['description']??'').'</textarea></label>'
                  .'<p class="project-muted">Bij een wijziging moet een eerdere OnSite-vrijgave opnieuw worden bevestigd.</p>'
                  .'<button type="submit">Wijzigingen opslaan</button></form></details>';
            }
            $cards.='</article>';
        }
        if($nodes===[]) $html.='<p class="project-workspace-empty">Nog geen werkpakketten.'.($write?' Maak het eerste pakket aan.':'').'</p>';
        else $html.='<div class="project-package-grid">'.$cards.'</div>';
        if(count($nodes)>200) $html.='<p>De eerste 200 werkpakketten worden getoond. Gebruik de geavanceerde werkstructuur voor overige pakketten.</p>';
        if($write) {
            $html.='<details class="project-dossier-tools project-package-create"'.($nodes===[]?' open':'').'><summary>+ Werkpakket aanmaken</summary>'
              .'<form class="office-dossier-form" method="post" action="'.$e($base.'&tab=wbs-rbs').'">'
              .'<input type="hidden" name="csrf" value="'.$e($csrf).'"><input type="hidden" name="breakdown_action" value="create_wbs">'
              .'<label>Naam werkzaamheden<input name="title" maxlength="200" required></label>'
              .'<label>Werkomschrijving<textarea name="description" rows="4" maxlength="16000"></textarea></label>'
              .'<details><summary>Optioneel: code en onderverdeling</summary><label>Code (automatisch indien leeg)<input name="code" maxlength="64"></label>'
              .'<label>Onderdeel van<select name="parent_id">'.$options.'</select></label></details>'
              .'<button type="submit">Werkpakket opslaan</button></form></details>';
        }
        return $html;
    }

    public static function purchaseInvoices(array $data): string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<section class="project-panel"><h3>Inkoopfacturen bij dit project</h3><p class="project-muted">Alleen toegankelijke facturen; bedragen zijn het aandeel van dit project excl. btw. Concepten zijn geen geboekte kosten.</p>';
        foreach(['drafts'=>'Conceptfacturen','postings'=>'Geboekte facturen en tegenboekingen'] as $key=>$label) {
            $rows=$data[$key];
            $html.='<h4>'.$label.'</h4>';
            if($rows===[]) {$html.='<p>Geen registraties gevonden.</p>';continue;}
            $html.='<div class="project-table-scroll"><table><thead><tr><th>Factuur</th><th>Datum</th><th>Projectaandeel</th><th>Status</th></tr></thead><tbody>';
            foreach(array_slice($rows,0,200) as $row) {
                $draft=$key==='drafts';
                $url='/office-test/finance/administratie?tab=purchases&'.($draft?'purchase=':'posting=').(int)$row['id'];
                $ref=$draft?$row['supplier_name'].' / '.$row['invoice_number']:$row['document_ref'];
                $amount=$draft?(float)$row['project_net']:(int)$row['project_net_cents']/100;
                $currency=$draft?(string)$row['currency']:'EUR';
                $state=$draft?'Concept':($row['status']==='booked'?'Geboekt':'Tegengeboekt');
                $html.='<tr><td><a href="'.$e($url).'">'.$e($ref).'</a></td><td>'.$e($draft?$row['invoice_date']:$row['booking_date']).'</td><td>'.$e($currency.' '.number_format($amount,2,',','.')).'</td><td>'.$e($state).'</td></tr>';
            }
            $html.='</tbody></table></div>';
            if(count($rows)>200)$html.='<p>De eerste 200 regels worden getoond; het centrale inkoopregister bevat de overige registraties.</p>';
        }
        return $html.'</section>';
    }

    public static function salesInvoices(array $rows): string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<section class="project-panel"><h3>Verkoopfacturen bij dit project</h3>';
        if($rows===[]) return $html.'<p>Geen verkoopfacturen gevonden.</p></section>';
        $states=['draft'=>'Concept','sent'=>'Verzonden','paid'=>'Betaald','dispatching'=>'Verzending bezig','reconciliation_required'=>'Verzendcontrole vereist'];
        $html.='<div class="project-table-scroll"><table><thead><tr><th>Factuur</th><th>Datum</th><th>Excl. btw</th><th>Status</th></tr></thead><tbody>';
        foreach($rows as $row) {
            $url='/office-test/finance/verkoop?id='.(int)$row['id'];
            $html.='<tr><td><a href="'.$e($url).'">'.$e(($row['invoice_number']??'')!==''?$row['invoice_number']:('Concept #'.$row['id'])).'</a></td><td>'.$e($row['invoice_date']).'</td><td>€ '.$e(number_format((int)$row['net_cents']/100,2,',','.')).'</td><td>'.$e($states[$row['status']]??$row['status']).'</td></tr>';
        }
        $html.='</tbody></table></div>';
        if(count($rows)===200) $html.='<p>De eerste 200 facturen worden getoond.</p>';
        return $html.'</section>';
    }
}
