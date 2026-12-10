<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

/** Presentation only: canonical project, route authorization and feature gates stay with the caller. */
final class OfficeProjectWorkspace
{
    public const PRIMARY = [
        'overzicht'=>'Overzicht', 'werk'=>'Werk', 'werkbegroting'=>'Werkbegroting',
        'arbeid-inzet'=>'Inzet', 'inkoop'=>'Inkoop', 'verkoop'=>'Verkoop',
        'dossier'=>'Dossier', 'vgm'=>'VGM',
    ];

    public const WORK = [
        'werkvoorbereiding'=>'Kickstart', 'wbs-rbs'=>'Werkpakketten', 'planning'=>'Planning',
        'uitvoering'=>'Uitvoering', 'extra-werk'=>'Extra werk', 'oplevering'=>'Oplevering',
    ];

    public static function resolve(string $tab): string
    {
        return match ($tab) {
            'werk', 'kickstart' => 'werkvoorbereiding',
            'werkpakketten' => 'wbs-rbs',
            'inzet' => 'arbeid-inzet',
            'financieel' => 'werkbegroting',
            default => $tab,
        };
    }

    public static function group(string $tab): string
    {
        $tab = self::resolve($tab);
        if (isset(self::WORK[$tab])) return 'werk';
        return $tab === 'gebouwen' ? 'overzicht' : $tab;
    }

    public static function navigation(string $base, string $active, array $available): string
    {
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $link = static function(string $key, string $label, bool $current) use ($base, $escape): string {
            return '<a'.($current?' aria-current="page"':'').' href="'.$escape($base.'&tab='.$key).'">'.$escape($label).'</a>';
        };
        $group = self::group($active);
        $html = '<nav class="office-dossier-nav" aria-label="Projectdossier onderdelen">';
        foreach (self::PRIMARY as $key=>$label) {
            if (isset($available[self::resolve($key)])) $html .= $link($key, $label, $group === $key);
        }
        $html .= '</nav>';
        if ($group === 'werk') {
            $html .= '<nav class="office-dossier-nav project-work-nav" aria-label="Werkonderdelen">';
            foreach (self::WORK as $key=>$label) {
                if (isset($available[$key])) $html .= $link($key, $label, self::resolve($active) === $key);
            }
            $html .= '</nav>';
        }
        return $html;
    }

    /** WBS remains the canonical store; the project leader sees a practical package list. */
    public static function packages(array $nodes,string $base,string $csrf,bool $write,bool $release): string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<div class="project-table-scroll"><table><thead><tr><th>Werkpakket</th><th>Toelichting</th><th>Actie</th></tr></thead><tbody>';
        $options='<option value="">Zelfstandig werkpakket</option>';
        foreach(array_slice($nodes,0,200) as $node) {
            $id=(int)$node['id'];
            $label=$node['code'].' — '.$node['title'];
            $options.='<option value="'.$id.'">'.$e($label).'</option>';
            $html.='<tr><td>'.$e($label).'</td><td>'.$e($node['description']??'').'</td><td>'
              .($release?'<a href="'.$e('/office-test/projecten/werkpakketten?id='.(int)$node['project_id'].'&node='.$id).'">Instructies en OnSite-vrijgave</a>':'—').'</td></tr>';
        }
        $html.='</tbody></table></div>';
        if($nodes===[]) $html.='<p>Nog geen werkpakketten. Maak het eerste pakket aan.</p>';
        if(count($nodes)>200) $html.='<p>De eerste 200 werkpakketten worden getoond. Gebruik de geavanceerde werkstructuur voor overige pakketten.</p>';
        if($write) {
            $html.='<details class="project-dossier-tools"'.($nodes===[]?' open':'').'><summary>+ Werkpakket aanmaken</summary>'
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
