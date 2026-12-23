<?php
declare(strict_types=1);
namespace Brebo\Office\Maintenance;
require_once __DIR__.'/OfficeMaintenanceAdvice.php';
require_once __DIR__.'/OfficeMaintenanceReport.php';
require_once __DIR__.'/OfficeMaintenanceYearMatrix.php';
require_once __DIR__.'/OfficeMaintenanceTwinqExport.php';
require_once __DIR__.'/OfficeMaintenancePlanningBoard.php';
require_once __DIR__.'/OfficeMaintenanceRiskOverview.php';
require_once __DIR__.'/OfficeMaintenancePolicyView.php';

/** Building-scoped, progressively enhanced workbench. Authority is enforced by its endpoint. */
final class OfficeMaintenanceView
{
    private const TABS=['overview'=>'Overzicht','policy'=>'Onderhoudsbeleid','inspection'=>'Inspectie','defects'=>'Gebreken','measures'=>'Maatregelen','planning'=>'Planning','scenarios'=>'Scenario’s','factors'=>'Factoren','allocation'=>'Verdeelsleutels','capitalisation'=>'Kapitalisatie','dmjop'=>'Verduurzaming','subsidies'=>'Subsidies','reports'=>'Rapporten'];
    private const MAIN_TABS=['overview'=>'Overzicht','policy'=>'Onderhoudsbeleid','inspection'=>'Inspectie','planning'=>'Planning','scenarios'=>'Scenario’s','factors'=>'Financieel','reports'=>'Rapportages'];
    private const FINANCE_TABS=['factors'=>'Factoren','allocation'=>'Verdeelsleutels','capitalisation'=>'Kapitalisatie','dmjop'=>'Verduurzaming','subsidies'=>'Subsidies'];
    private static function mainTab(string $tab): string
    {
        if(in_array($tab,['defects','measures'],true))return 'inspection';
        return isset(self::FINANCE_TABS[$tab])?'factors':$tab;
    }
    private static function h(mixed $v):string{return OfficeMaintenanceReport::h(is_scalar($v)||$v===null?$v:'');}
    private static function money(mixed $v,array $c):string{return OfficeMaintenanceReport::money($v,(int)($c['dossier']['settings']['estimate_rounding_euros']??100));}
    private static function decimal(mixed $v):string{return $v===null?'':rtrim(rtrim(number_format((float)$v/100,2,'.',''),'0'),'.');}
    private static function scope(array $c):array{return is_array($c['plan']['scope']??null)?$c['plan']['scope']:[];}
    private static function url(array $c,array $params=[]):string
    {
        $base=['building_id'=>(int)$c['building']['id'],'scenario_id'=>$c['scenario_id']??'basis','scope'=>self::scope($c)];
        if(in_array($params['tab']??'', ['inspection','defects','measures'],true)&&($c['part']??'')!=='')$base['part']=$c['part'];
        return '/office-test/onderhoud?'.http_build_query(array_merge($base,$params));
    }
    private static function hiddenScope(array $c,array $exclude=[]):string{$h='';foreach(self::scope($c) as $key=>$value)if(!in_array($key,$exclude,true)&&is_scalar($value))$h.='<input type="hidden" name="scope['.self::h($key).']" value="'.self::h($value).'">';return $h;}
    public static function periodFields(int $start,int $end,array $scope=[],string $settingsUrl=''):string
    {
        $from=$scope['year_from']??$scope['year']??'';$to=$scope['year_to']??$scope['year']??'';$presetStart=$from!==''?(int)$from:$start;
        $h='<fieldset class="mjop-period" data-mjop-period data-period-start="'.$start.'" data-period-end="'.$end.'"><legend>Periode kiezen</legend><p class="mjop-period-context">Beschikbare planhorizon: <strong>'.$start.'–'.$end.'</strong> · '.($end-$start+1).' jaar.</p><div class="mjop-period-presets" aria-label="Snelle periodekeuze">';
        foreach([5,10,15,20,30,60] as $years){$enabled=$presetStart+$years-1<=$end;$h.='<button class="mjop-period-preset" type="button" data-mjop-period-years="'.$years.'"'.(!$enabled?' disabled title="Deze periode past niet binnen de opgeslagen planhorizon. Breid zo nodig eerst de planinstellingen uit."':'').'>'.$years.' jaar</button>';}
        $settingsLink=$settingsUrl!==''?'<a href="'.self::h($settingsUrl).'">Planinstellingen</a>':'de planinstellingen van de gebouwen';
        $h.='<button class="mjop-period-preset" type="button" data-mjop-period-full>Volledige planperiode</button></div><div class="mjop-period-fields"><label class="mjop-field"><span>Vanaf jaar</span><input type="number" name="scope[year_from]" data-mjop-period-from min="'.$start.'" max="'.$end.'" step="1" value="'.self::h($from).'" placeholder="'.$start.'"></label><label class="mjop-field"><span>Tot en met jaar</span><input type="number" name="scope[year_to]" data-mjop-period-to min="'.$start.'" max="'.$end.'" step="1" value="'.self::h($to).'" placeholder="'.$end.'"></label></div><p class="mjop-period-status" data-mjop-period-status aria-live="polite">'.($from!==''&&$to!==''?'Gekozen periode: '.self::h($from).'–'.self::h($to).'.':'Volledige opgeslagen planperiode geselecteerd.').'</p><p class="mjop-period-help">Vul beide jaren in of laat beide leeg voor het volledige plan. Een preset begint bij het gekozen vanaf-jaar. Langere perioden vragen een ruimere horizon in '.$settingsLink.'; er worden geen jaren stilzwijgend weggelaten.</p></fieldset>';
        return $h;
    }
    private static function form(array $c,string $action,string $id=''):string{return '<form class="mjop-form" method="post" action="'.self::h(self::url($c,['tab'=>$c['tab']??'overview','scenario_id'=>$c['scenario_id']??'basis'])).'"><input type="hidden" name="action" value="'.self::h($action).'"><input type="hidden" name="csrf_token" value="'.self::h($c['csrf']??'').'"><input type="hidden" name="revision" value="'.(int)$c['revision'].'"><input type="hidden" name="entity[id]" value="'.self::h($id).'">';}
    private static function input(string $label,string $name,mixed $value='',string $type='text',string $attrs=''):string{return '<label class="mjop-field"><span>'.self::h($label).'</span><input type="'.self::h($type).'" name="entity['.self::h($name).']" value="'.self::h($value).'" '.$attrs.'></label>';}
    private static function textarea(string $label,string $name,mixed $value='',int $rows=3):string{return '<label class="mjop-field mjop-field-wide"><span>'.self::h($label).'</span><textarea name="entity['.self::h($name).']" rows="'.$rows.'">'.self::h($value).'</textarea></label>';}
    private static function select(string $label,string $name,array $options,mixed $value='',string $attrs=''):string{$h='<label class="mjop-field"><span>'.self::h($label).'</span><select name="entity['.self::h($name).']" '.$attrs.'>';foreach($options as $key=>$v)$h.='<option value="'.self::h($key).'"'.((string)$value===(string)$key?' selected':'').'>'.self::h($v).'</option>';return $h.'</select></label>';}
    private static function check(string $label,string $name,bool $value):string{return '<label class="mjop-check"><input type="checkbox" name="entity['.self::h($name).']" value="1"'.($value?' checked':'').'><span>'.self::h($label).'</span></label>';}
    private static function current(array $c,string $type):array
    {
        $actions=['elements'=>'save_element','defects'=>'save_defect','measures'=>'save_measure','allocation_keys'=>'save_allocation','scenarios'=>'save_scenario','cost_factors'=>'save_factor'];
        $posted=is_array($c['submitted']??null)?$c['submitted']:[];
        $raw=($posted['action']??null)===($actions[$type]??null)&&is_array($posted['entity']??null)?$posted['entity']:null;
        $id=$raw!==null&&is_scalar($raw['id']??'')?(string)($raw['id']??''):(string)($c['edit']??'');$base=[];
        foreach($c['dossier'][$type]??[] as $row)if($row['id']===$id){$base=$row;break;}
        if($raw===null)return $base;
        $raw=self::safeFormData($raw);
        foreach(['condition_verified','mandatory','enabled'] as $checkbox)if(!array_key_exists($checkbox,$raw))$raw[$checkbox]=false;
        return array_replace($base,$raw);
    }
    private static function safeFormData(array $raw):array
    {
        $safe=[];
        foreach($raw as $key=>$value){
            if(in_array($key,['members','measure_overrides'],true)){$safe[$key]=[];if(is_array($value))foreach($value as $row)if(is_array($row))$safe[$key][]=self::safeFormData($row);}
            else $safe[$key]=is_scalar($value)||$value===null?$value:'';
        }
        return $safe;
    }
    private static function settings(array $c):array
    {
        $data=$c['dossier']['settings'];$post=$c['submitted']??[];
        if(is_array($post)&&($post['action']??null)==='save_settings'&&is_array($post['entity']??null)){$raw=self::safeFormData($post['entity']);$raw['include_vat']=$raw['include_vat']??false;return array_replace($data,$raw);}
        return $data;
    }
    private static function amount(array $data,string $field,int $default=0):string
    {
        $suffix=str_ends_with($field,'_cents')?'_euros':'_percent';$key=preg_replace('/_(cents|bps)$/',$suffix,$field);
        return array_key_exists($key,$data)?(is_scalar($data[$key])?(string)$data[$key]:''):self::decimal($data[$field]??$default);
    }
    private static function options(array $rows,string $label='name',string $empty='Maak een keuze'):array{$r=[''=>$empty];foreach($rows as $item)$r[$item['id']]=$item[$label]??$item['id'];return $r;}
    private static function submit(string $text='Opslaan',?string $next=null):string
    {
        $follow=match($next){'defects'=>'Opslaan en naar gebreken','measures'=>'Opslaan en naar maatregelen',default=>null};
        return '<div class="mjop-form-actions"><button class="mjop-button" type="submit">'.self::h($text).'</button>'
            .($follow!==null?'<button class="mjop-button mjop-button-secondary" type="submit" name="next_step" value="'.self::h($next).'">'.self::h($follow).'</button>':'')
            .'<span>Wijzigingen worden met revisie en gebruiker vastgelegd.</span></div><input type="hidden" name="form_complete" value="1"></form>';
    }
    private static function panel(string $title,string $content,string $intro=''):string{return '<section class="mjop-panel"><h2>'.self::h($title).'</h2>'.($intro!==''?'<p class="mjop-muted">'.self::h($intro).'</p>':'').$content.'</section>';}
    private static function itemTable(array $c,array $headers,array $rows,string $type):string
    {
        if($rows===[])return '<p class="mjop-empty">Nog geen '.self::h(['elements'=>'bouwdelen','defects'=>'gebreken','measures'=>'maatregelen','scenarios'=>'scenario’s','allocation_keys'=>'verdeelsleutels','cost_factors'=>'factoren'][$type]??'registraties').' vastgelegd.</p>';
        $h='<div class="mjop-table-wrap"><table class="mjop-table"><thead><tr>';foreach($headers as $v)$h.='<th scope="col">'.self::h($v).'</th>';if($c['can_manage'])$h.='<th scope="col">Beheren</th>';$h.='</tr></thead><tbody>';
        foreach($rows as $row){$id=array_pop($row);$h.='<tr>';foreach($row as $v)$h.='<td>'.nl2br(self::h($v)).'</td>';if($c['can_manage']){$h.='<td><div class="mjop-row-actions"><a href="'.self::h(self::url($c,['tab'=>$c['tab'],'edit'=>$id,'scenario_id'=>$c['scenario_id']??'basis'])).'#mjop-editor">Bewerken</a><form method="post" action="'.self::h(self::url($c,['tab'=>$c['tab']])).'"><input type="hidden" name="action" value="archive_item"><input type="hidden" name="csrf_token" value="'.self::h($c['csrf']).'"><input type="hidden" name="revision" value="'.(int)$c['revision'].'"><input type="hidden" name="entity_type" value="'.self::h($type).'"><input type="hidden" name="entity_id" value="'.self::h($id).'"><button class="mjop-text-button" type="submit">Archiveren</button></form></div></td>';}$h.='</tr>';}return $h.'</tbody></table></div>';
    }

    /** Separate full-width workspace, using the same Office session and theme preference. */
    public static function workspaceAssets():string
    {
        require_once dirname(__DIR__).'/Intake/OfficeBrand.php';
        return \Brebo\Office\Intake\OfficeBrand::icon().'<script src="/office-test/assets/office-theme.js" defer></script>';
    }
    public static function workspaceHeader(?int $buildingId=null):string
    {
        require_once dirname(__DIR__).'/Intake/OfficeTheme.php';
        return '<header class="mjop-app-header"><div class="mjop-app-identity"><span class="mjop-app-brand">CompanyControl Sandbox</span><strong>MJOP</strong><small>TESTOMGEVING</small></div><div class="mjop-app-actions">'
            .($buildingId!==null?'<a href="/office-test/onderhoud">Alle onderhoudsplannen</a><a href="/office-test/gebouwen?id='.$buildingId.'">Gebouwendossier</a>':'<a href="/office-test/gebouwen">Gebouwenregister</a>')
             .'<a href="/office-test/">Naar Office</a>'.\Brebo\Office\Intake\OfficeTheme::controls().\Brebo\Office\Intake\OfficeTheme::accountControls(true).'</div></header>';
    }

    public static function render(array $context):string
    {
        $c=$context;$c['tab']=isset(self::TABS[$c['tab']??''])?$c['tab']:'overview';$d=$c['dossier'];$b=$c['building'];$plan=$c['plan'];
        $h='<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Meerjarenonderhoud · '.self::h($b['building_name']).'</title><link rel="stylesheet" href="/office-test/assets/office-maintenance.css"><script src="/office-test/assets/office-maintenance.js" defer></script>'.self::workspaceAssets().'</head><body class="mjop-body mjop-standalone" data-mjop-standalone="1"><main class="mjop-workbench'.($c['tab']==='planning'?' mjop-planning-mode':'').'">';
        $h.=self::workspaceHeader((int)$b['id']);
        $h.='<div class="mjop-breadcrumb"><a href="/office-test/gebouwen">Gebouwen</a><span>/</span><a href="/office-test/gebouwen?id='.(int)$b['id'].'">'.self::h($b['building_name']).'</a><span>/</span><span>Meerjarenonderhoud</span></div>';
        $period=OfficeMaintenanceReport::periodInfo($plan,$d['settings']);
        $h.='<header class="mjop-hero"><div><p class="mjop-eyebrow">MJOP · MEERJARENONDERHOUD</p><h1>'.self::h($b['building_name']).'</h1><p>'.self::h(trim(($b['street_address']??'').' · '.($b['postal_code']??'').' '.($b['city']??''))).'</p></div><div class="mjop-hero-detail"><span>Revisie '.(int)$c['revision'].' · '.($period['filtered']?'Gekozen periode':'Volledige planperiode').'</span><strong>'.self::h($period['label']).'</strong><span>NEN 2767 · conditieregistratie</span></div></header>';
        if(($c['error']??'')!=='')$h.='<div class="mjop-alert mjop-alert-error" role="alert">'.self::h($c['error']).'</div>';
        if(($c['notice']??'')!=='')$h.='<div class="mjop-alert mjop-alert-success" role="status">'.self::h($c['notice']).'</div>';
        $h.='<nav class="mjop-tabs" aria-label="Onderhoudswerkbank">';foreach(self::MAIN_TABS as $tab=>$label)$h.='<a href="'.self::h(self::url($c,['tab'=>$tab,'scenario_id'=>$c['scenario_id']??'basis'])).'"'.(self::mainTab($c['tab'])===$tab?' aria-current="page"':'').'>'.self::h($label).'</a>';$h.='</nav>';
        if($c['tab']!=='reports') $h.='<div class="mjop-toolbar"><form method="get" action="/office-test/onderhoud"><input type="hidden" name="building_id" value="'.(int)$b['id'].'"><input type="hidden" name="tab" value="'.self::h($c['tab']).'">'.self::hiddenScope($c).'<label>Actief scenario <select name="scenario_id">';foreach($d['scenarios'] as $s)$h.='<option value="'.self::h($s['id']).'"'.((string)$s['id']===(string)($c['scenario_id']??'basis')?' selected':'').'>'.self::h($s['name']).'</option>';$h.='</select></label><button class="mjop-button mjop-button-secondary" type="submit">Toepassen</button></form><a class="mjop-button mjop-button-secondary" href="'.self::h(self::url($c,['view'=>'report','format'=>'pdf','scenario_id'=>$c['scenario_id']??'basis'])).'">Concept als PDF</a></div>';
        if(isset(self::FINANCE_TABS[$c['tab']])){
            $h.='<nav class="mjop-tabs" aria-label="Financieel">';foreach(self::FINANCE_TABS as $tab=>$label)if(!in_array($tab,['dmjop','subsidies'],true)||OfficeMaintenanceDmjop::isDmjop($d))$h.='<a href="'.self::h(self::url($c,['tab'=>$tab])).'"'.($c['tab']===$tab?' aria-current="page"':'').'>'.self::h($label).'</a>';$h.='</nav>';
        }
        if(in_array($c['tab'],['inspection','defects','measures'],true))$h.=self::partWorkspace($c);
        else $h.=match($c['tab']){'policy'=>self::policy($c),'planning'=>self::planning($c),'scenarios'=>self::scenarios($c),'factors'=>self::factors($c),'allocation'=>self::allocation($c),'capitalisation'=>self::capitalisation($c),'dmjop'=>self::dmjop($c),'subsidies'=>self::subsidies($c),'reports'=>self::reports($c),default=>self::overview($c)};
        return $h.'<footer class="mjop-workbench-footer">CompanyControl · Meerjarenonderhoud · NEN-conditieregistratie, planningsbeleid en financiering blijven herleidbaar.</footer></main></body></html>';
    }

    /** Separate read-only source selection; the existing editor and POST remain the only dossier write path. */
    private static function referencePanel(array $c):string
    {
        $lib=$c['reference_library']??null;
        if(!is_array($lib)||!$c['can_manage'])return '';
        if(!($lib['available']??false))return self::panel('Onderhoudsbibliotheken','<p class="mjop-note">'.self::h($lib['message']??'Niet beschikbaar.').'</p>');
        $kind=$lib['kind'];$counts=$lib['counts'];$title=['parts'=>'Bouwdelenbibliotheek','defects'=>'Gebrekenbibliotheek','activities'=>'Activiteitenbibliotheek'][$kind];
        $h='<p class="mjop-note">Private bronreferenties · '.$counts['parts'].' bouwdeelcodes · '.$counts['defects'].' gebreken · '.$counts['activities'].' activiteiten. NEN 2767-2:2008 is een historische bron, geen bevestiging van de actuele norm. Bronwaarden zijn geen inspecteursbeoordeling.</p>'
            .'<form class="mjop-form" method="get" action="/office-test/onderhoud"><input type="hidden" name="building_id" value="'.(int)$c['building']['id'].'"><input type="hidden" name="tab" value="'.self::h($c['tab']).'"><input type="hidden" name="scenario_id" value="'.self::h($c['scenario_id']).'">'.self::hiddenScope($c).'<div class="mjop-form-grid">';
        if($kind!=='parts'){
            $h.='<label class="mjop-field"><span>Bouwdeel in dit gebouw</span><select name="reference_element" required><option value="">Kies bouwdeel</option>';
            foreach($c['dossier']['elements'] as $element)$h.='<option value="'.self::h($element['id']).'"'.($element['id']===$lib['element_id']?' selected':'').'>'.self::h($element['name'].' · '.($element['classification']?:'geen classificatie')).'</option>';
            $h.='</select></label>';
        }
        if($kind==='activities'&&($lib['defect_id']??'')!==''){
            $h.='<input type="hidden" name="reference_defect" value="'.self::h($lib['defect_id']).'"><p class="mjop-note">Gekoppeld gebrek blijft behouden. Open de bibliotheek opnieuw vanuit de matrix om van gebrek of bouwdeel te wisselen.</p>';
        }
        $h.='<label class="mjop-field"><span>Zoek op code of omschrijving</span><input name="reference_q" maxlength="120" value="'.self::h($lib['q']).'"></label></div>';
        if($kind==='activities')$h.='<label class="mjop-check"><input type="checkbox" name="reference_manual" value="1"'.($lib['manual']?' checked':'').'><span>Ook andere broncodes zoeken (minimaal twee tekens; handmatig beoordelen)</span></label>';
        $h.='<div class="mjop-form-actions"><button class="mjop-button mjop-button-secondary" type="submit">Bibliotheek doorzoeken</button></div></form>';
        if($kind!=='parts'&&$lib['element_id']==='')$h.='<p>Kies eerst het fysieke bouwdeel.</p>';
        elseif($kind!=='parts'&&$lib['part']===null)$h.='<p>Geen exacte cataloguscode bij dit bouwdeel. Controleer de classificatie of registreer handmatig.</p>';
        if($kind==='activities')$h.='<p class="mjop-muted">'.$counts['matched_activities'].' activiteiten met exacte codekoppeling; '.$counts['unmatched_activities'].' zonder directe match. Niet automatisch koppelen op omschrijving of gedeeltelijke code.</p>';
        $notice=$lib['selected']!==null?'<p role="status" class="mjop-note">Bron '.self::h($lib['selected']['code']).' overgenomen in een nieuw, bewerkbaar concept hieronder. Controleer ontbrekende waarden en sla bewust op.</p>':'';
        if($lib['rows']){
            $h.='<p>'.count($lib['rows']).' van '.(int)$lib['matching'].' resultaten; verfijn de zoekterm indien nodig.</p><div class="mjop-table-wrap"><table class="mjop-table"><thead><tr><th>Code</th><th>Omschrijving</th><th>Brongegevens</th><th>Actie</th></tr></thead><tbody>';
            foreach($lib['rows'] as $row){
                $detail=match($kind){
                    'parts'=>implode(', ',$row['categories'])?:'Geen gebrekencategorie',
                    'defects'=>'Categorie '.$row['category'].' · ernstcode '.($row['severity']??'—').' · intensiteitcode '.($row['intensity']??'—').' · omvangbron '.($row['extent_raw']??'—'),
                    'activities'=>$row['part_code'].' · '.(($row['manual']??false)?'Handmatige match':'Exacte match').' · cyclus '.($row['cycle']??'—').' · bronwaarde '.($row['rate_raw']??'—').' / '.$row['unit'],
                };
                $params=['tab'=>$c['tab'],'reference_q'=>$lib['q'],'reference_element'=>$lib['element_id'],'reference_defect'=>$lib['defect_id']??'','reference_manual'=>$lib['manual']?'1':'0','reference_pick'=>$row['code']];
                $h.='<tr><td>'.self::h($row['code']).'</td><td>'.self::h($row['description']).'</td><td>'.self::h($detail).'</td><td><a href="'.self::h(self::url($c,$params)).'#mjop-inspection-workspace">Overnemen als concept</a></td></tr>';
            }
            $h.='</tbody></table></div>';
        }elseif($kind==='parts'||$lib['element_id']!=='')$h.='<p>Geen passende bronregels. Wijzig de zoekterm of registreer handmatig.</p>';
        if(($lib['pages']??1)>1){
            $page=$lib['page'];$pages=$lib['pages'];
            $params=['tab'=>$c['tab'],'reference_q'=>$lib['q'],'reference_element'=>$lib['element_id'],'reference_defect'=>$lib['defect_id']??'','reference_manual'=>$lib['manual']?'1':'0'];
            $h.='<nav class="mjop-reference-pages" aria-label="Bronresultaten bladeren">';
            if($page>1)$h.='<a href="'.self::h(self::url($c,$params+['reference_page'=>$page-1])).'">Vorige</a>';
            $h.='<span>Pagina '.$page.' van '.$pages.'</span>';
            if($page<$pages)$h.='<a href="'.self::h(self::url($c,$params+['reference_page'=>$page+1])).'">Volgende</a>';
            $h.='</nav>';
        }
        return $notice.'<details class="mjop-editor"'.($lib['selected']===null&&($lib['q']!==''||$lib['element_id']!=='')?' open':'').'><summary>'.self::h($title).'</summary>'.$h.'</details>';
    }

    private static function policy(array $c):string
    {
        $d=$c['dossier'];$policy=$d['maintenance_policy']??null;
        $h=OfficeMaintenancePolicyView::editor($d,(bool)$c['can_manage']);
        if(!$c['can_manage'])return self::panel('Onderhoudsbeleid',$h);
        $h=self::form($c,'save_policy').$h.self::submit('Beleidsprofiel vastleggen als sjabloon');
        if($policy!==null){
            $options=[];foreach($policy['profiles'] as $hash=>$profile)$options[$hash]=$profile['name'].' · '.substr($hash,0,12);
            $h.=self::form($c,'save_policy').self::select('Opgeslagen versie activeren','template_id',$options,$policy['active']).self::submit('Sjabloon toepassen');
            $h.='<details class="mjop-editor"><summary>Sjablooncode kopiëren</summary><p class="mjop-note">Kopieer dit profiel naar een ander dossier waarvoor je beheerrechten hebt. De code bevat alleen beleidsinstellingen, geen inspectiegegevens.</p><textarea readonly rows="6" aria-label="Sjablooncode">'.self::h(json_encode($policy['profiles'][$policy['active']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)).'</textarea></details>';
        }
        $h.='<details class="mjop-editor"><summary>Sjablooncode importeren</summary>'.self::form($c,'save_policy').self::textarea('Geëxporteerde sjablooncode','template_json','',6).self::submit('Sjabloon importeren en activeren').'</details>';
        return self::panel('Onderhoudsbeleid',$h,'Versies blijven gebonden aan dit gebouw en de bestaande dossierhistorie. Een gewijzigd profiel herschrijft eerdere risicobeoordelingen niet.');
    }

    private static function overview(array $c):string
    {
        $p=$c['plan'];$s=self::settings($c);$h=OfficeMaintenanceReport::summaryCards($p).OfficeMaintenanceReport::warnings($p['warnings']??[]);
        $h.=self::panel('Kosten door de jaren',OfficeMaintenanceReport::costChart($p['years'],'Onderhoudsraming per jaar',(int)($c['dossier']['settings']['estimate_rounding_euros']??100)),'Het gekozen scenario vertaalt maatregelen naar concrete onderhoudslasten.');
        $h.='<div class="mjop-two-col">'.self::panel('Technische conditie',OfficeMaintenanceReport::conditionChart($p['condition']),'Bevestigde inspecteurscores; ontbrekende inspecties blijven zichtbaar.').self::panel('Aan de slag','<ol class="mjop-steps"><li><strong>Inventariseer het gebouw</strong><span>Leg bouwdelen, hoeveelheden en inspectiedekking vast.</span></li><li><strong>Beoordeel en registreer gebreken</strong><span>Ernst, intensiteit, omvang, risico en technische uiterste datum.</span></li><li><strong>Koppel maatregelen</strong><span>Voeg ramingen, uitvoeringsjaren, onderhoudscycli en verdeelsleutels toe.</span></li><li><strong>Vergelijk en rapporteer</strong><span>Kies het scenario, toets het fonds en leg een rapportversie vast.</span></li></ol>').'</div>';
        if(!$c['can_manage'])return $h.'<p class="mjop-note">Dit dossier is beschikbaar met leesrechten.</p>';
        $f=self::form($c,'save_settings').'<div class="mjop-form-grid">'.self::input('Naam onderhoudsplan','title',$s['title'],'text','required maxlength="180"').self::input('Eerste planjaar','start_year',$s['start_year'],'number','required min="1900" max="2200"').self::input('Looptijd (jaren)','horizon',$s['horizon'],'number','required min="1" max="60"').self::input('Prijspeiljaar','price_year',$s['price_year'],'number','required min="1900" max="2260"').self::select('Ramingen afronden op','estimate_rounding_euros',[100=>'€ 100',1000=>'€ 1.000',1=>'Hele euro’s'],$s['estimate_rounding_euros']??100).self::input('Kostenindex per jaar (%)','indexation_percent',self::amount($s,'indexation_bps'),'number','step="0.01" required').self::input('Gebruiksoppervlakte (m²)','area_m2',$s['area_m2']??'','number','min="0" step="0.01"').self::input('Aantal eenheden','unit_count',$s['unit_count']??'','number','min="0" step="1"').self::input('Methodieknorm','norm_part1',$s['norm_part1']??'NEN 2767-1+C1:2019','text','required').self::input('Classificatiestelsel en versie','classification_version',$s['classification_version']??'','text','maxlength="100"').self::input('Catalogusreferentie','norm_part2',$s['norm_part2']??'NEN 2767-2:2025','text','required').'</div>'.self::check('Btw opnemen in onderhoudslasten','include_vat',(bool)$s['include_vat']);
        foreach(['interest_bps','discount_bps','contribution_growth_bps','opening_balance_cents','annual_contribution_cents','minimum_balance_cents'] as $key)$f.='<input type="hidden" name="entity['.self::h($key).']" value="'.self::h($s[$key]).'">';
        $f.=self::submit('Uitgangspunten opslaan');
        return $h.'<details class="mjop-editor" id="mjop-plan-settings"'.($c['revision']===0?' open':'').'><summary>Planinstellingen</summary>'.$f.'</details>';
    }

    private static function conditionRiskOverview(array $c):string
    {
        $r=OfficeMaintenanceRiskOverview::build($c['dossier']);
        $h='<p class="mjop-muted">Gebouwniveau: elk bouwdeel telt één keer, bij het hoogste geregistreerde gebrekrisico. Onbevestigde conditie en ontbrekend risico blijven onbekend. Dit is een beleidsmatrix, geen officiële NEN-conditiematrix.</p>'
            .'<div class="mjop-table-wrap"><table class="mjop-table" aria-label="Conditie en geregistreerd risico"><thead><tr><th scope="col">Bevestigde conditie</th>';
        foreach(OfficeMaintenanceRiskOverview::RISKS as $label)$h.='<th scope="col">'.self::h($label).'</th>';
        $h.='<th scope="col">Totaal</th></tr></thead><tbody>';
        foreach($r['matrix'] as $score=>$row){
            $h.='<tr><th scope="row">'.($score==='unknown'?'Onbevestigd':'<span class="mjop-condition-cell" data-condition="'.(int)$score.'">'.(int)$score.'</span>').'</th>';
            foreach($row as $risk=>$count)$h.='<td>'.($count>0?'<span class="mjop-status'.($risk==='unknown'?'':' mjop-risk-'.self::h($risk)).'">'.(int)$count.'</span>':'0').'</td>';
            $h.='<td>'.array_sum($row).'</td></tr>';
        }
        $h.='</tbody></table></div><h3>Prioriteitenlijst op geregistreerd risico</h3><p class="mjop-muted">Eerst kritiek, hoog, middel en laag; daarbinnen het vroegste vastgelegde technische uiterste jaar. Dit is de werkvolgorde voor beoordeling, niet een automatisch vastgesteld uitvoeringsjaar. Een gekoppelde maatregel betekent nog niet dat deze in het actieve scenario is opgenomen.</p>';
        if(!$r['priorities'])$h.='<p class="mjop-empty">Geen gebreken geregistreerd. Dit is geen bewijs dat het gebouw gebrekenvrij is.</p>';
        else {
            $h.='<div class="mjop-table-wrap"><table class="mjop-table" aria-label="Gebrekenprioriteiten"><thead><tr><th>Bouwdeel</th><th>Gebrek</th><th>Risico</th><th>Uiterlijk jaar</th><th>Opvolging</th></tr></thead><tbody>';
            foreach(array_slice($r['priorities'],0,100) as $row){
                $label=self::h($row['description']);
                if($c['can_manage'])$label='<a href="'.self::h(self::url($c,['tab'=>'inspection','edit'=>'defect:'.$row['defect_id']])).'#mjop-editor">'.$label.'</a>';
                $h.='<tr><td>'.self::h($row['element']).'</td><td>'.$label.'</td><td><span class="mjop-status'.($row['risk']==='unknown'?'':' mjop-risk-'.self::h($row['risk'])).'">'.self::h(OfficeMaintenanceRiskOverview::RISKS[$row['risk']]).'</span></td><td>'.self::h($row['latest_year']??'Niet bepaald').'</td><td>'.($row['has_measure']?'Maatregel gekoppeld':'Nog geen maatregel gekoppeld').'</td></tr>';
            }
            $h.='</tbody></table></div>';
            if(count($r['priorities'])>100)$h.='<p>De eerste 100 van '.count($r['priorities']).' gebreken; het volledige register blijft beschikbaar onder Gebreken.</p>';
        }
        return '<details class="mjop-editor"><summary>Conditie, risico en prioriteit</summary>'.$h.'</details>';
    }

    /** Read-only projection of registered facts; never derives a NEN condition score. */
    private static function inspectionMatrix(array $c):string
    {
        $elements=$c['dossier']['elements'];$defects=[];$measures=[];
        foreach($c['dossier']['defects'] as $r)$defects[$r['element_id']][]=$r;
        foreach($c['dossier']['measures'] as $m)$measures[$m['element_id']][]=$m;
        if($elements===[])return self::panel('Inspectiematrix','<p class="mjop-empty">Nog geen bouwdelen vastgelegd. Voeg hieronder een bouwdeel toe als je beheerrechten hebt.</p>');
        $matrix=OfficeMaintenanceYearMatrix::forPlan($c['dossier'],$c['plan'],$c['building']);
        $planned=[];
        foreach($matrix['groups'] as $group)foreach($group['rows'] as $row)$planned[$row['measure_id']]=$row;
        $rounding=(int)$matrix['estimate_rounding_euros'];
        $vat=$matrix['include_vat']?'incl. btw':'excl. btw';
        $h='<p class="mjop-muted">Planning: '.self::h($matrix['groups'][0]['scenario_name']??$c['scenario_id']??'basis').' · '.self::h($matrix['period']['label']).' · '.self::h($vat).' · '.(isset($matrix['scope']['member_id'])?'Gekozen kostenaandeel':'Gekozen planselectie').'. <a href="'.self::h(self::url($c,['tab'=>'planning'])).'#mjop-planning-board">Open meerjarenplanning</a></p>';
        $h.='<div class="mjop-table-wrap mjop-inspection-matrix-scroll" tabindex="0" role="region" aria-label="Inspectiematrix"><table class="mjop-table mjop-inspection-matrix"><thead><tr>';
        foreach(['Bouwdeel','Locatie / discipline','Hoeveelheid','Inspectiedekking','Conditie','Gebrek','Ernst','Intensiteit','Omvang','Risico','Uiterlijk','Foto','Maatregelen'] as $label)$h.='<th scope="col">'.self::h($label).'</th>';
        $h.='</tr></thead><tbody>';
        foreach($elements as $e){
            $rows=$defects[$e['id']]??[null];
            $verified=($e['condition_verified']??false) && ($e['condition_score']??null)!==null;
            $part=self::h($e['code'].' · '.$e['name']);
            if($c['can_manage'])$part='<a href="'.self::h(self::url($c,['tab'=>'inspection','edit'=>$e['id']])).'#mjop-editor">'.$part.'</a>';
            foreach($rows as $r){
                $h.='<tr><th scope="row">'.$part.'</th><td>'.self::h(($e['zone']??'').' / '.$e['discipline']).'</td><td>'.self::h($e['quantity'].' '.$e['unit']).'</td><td>'.self::h(OfficeMaintenanceReport::coverageLabel($e['inspection_coverage'])).'</td>';
                $h.='<td>'.($verified?'<span class="mjop-condition-cell" data-condition="'.(int)$e['condition_score'].'">'.(int)$e['condition_score'].'</span>':'Niet bevestigd').'</td>';
                if($r===null)$h.='<td>Geen gebrek vastgelegd</td><td>—</td><td>—</td><td>—</td><td>—</td><td>—</td><td>—</td>';
                else{
                    $label=self::h($r['description']);
                    if($c['can_manage'])$label='<a href="'.self::h(self::url($c,['tab'=>'inspection','edit'=>'defect:'.$r['id']])).'#mjop-editor">'.$label.'</a>';
                    $h.='<td>'.$label.'</td><td>'.self::h($r['severity']).'</td><td>'.self::h($r['intensity']).'</td><td>'.self::h(OfficeMaintenanceReport::num($r['extent_percent'],2).'% · klasse '.($r['extent_class']??'—')).'</td><td>'.self::h(OfficeMaintenanceReport::riskLabel($r['risk'])).'<div class="mjop-muted">'.self::h(OfficeMaintenancePolicyView::summary($c['dossier'],$r)).'</div></td><td>'.self::h($r['latest_year']??'—').'</td><td>'.(!empty($r['photo_document_id'])?'<a href="'.self::h(self::url($c,['view'=>'inspection_photo','photo_id'=>$r['photo_document_id']])).'">Foto bekijken</a>':'—').'</td>';
                }
                $linked=$measures[$e['id']]??[];
                $h.='<td>'.count($linked);
                if($c['can_manage']){
                    $h.='<div class="mjop-row-actions"><a href="'.self::h(self::url($c,['tab'=>'inspection','edit'=>'new-defect:'.$e['id']])).'#mjop-editor">+ Gebrek</a>';
                    $target=$r===null?'new-measure:'.$e['id']:'new-measure-for-defect:'.$r['id'];
                    $h.='<a href="'.self::h(self::url($c,['tab'=>'inspection','edit'=>$target])).'#mjop-editor">+ Maatregel</a></div>';
                }
                foreach($linked as $m){
                    if(!($r===null||($m['defect_id']??null)===$r['id']||($r===$rows[0]&&empty($m['defect_id']))))continue;
                    $label=self::h($m['description']);
                    if($c['can_manage'])$label='<a href="'.self::h(self::url($c,['tab'=>'inspection','edit'=>'measure:'.$m['id']])).'#mjop-editor">'.$label.'</a>';
                    $h.='<div><strong>'.$label.'</strong>';
                    $row=$planned[$m['id']]??null;
                    if($row===null)$h.='<div class="mjop-muted">Niet opgenomen in deze planselectie</div>';
                    else{
                        $years=[];
                        foreach($row['occurrence_counts'] as $i=>$count)if($count>0)$years[]=$matrix['years'][$i];
                        $h.='<div class="mjop-muted">Uitvoeringsjaren: '.self::h(implode(', ',$years)).' · Periodesom: '.self::h(OfficeMaintenanceReport::money($row['total_cents'],$rounding)).'</div>';
                    }
                    $h.='</div>';
                }
                $h.='</td></tr>';
            }
        }
        $h.='</tbody></table></div>';
        return self::panel('Inspectiematrix',$h,'Eén regel per geregistreerd gebrek, of per bouwdeel zonder geregistreerd gebrek. De conditie is uitsluitend de bevestigde bouwdeelscore. Maatregelen worden per bouwdeel geteld, maar de ramingen worden slechts bij het bijbehorende gebrek of de eerste bouwdeelregel getoond. Uitvoeringsjaren en periodesommen volgen de geselecteerde planning, niet een nieuwe berekening. Geen gebrek vastgelegd betekent niet dat het bouwdeel gebrekenvrij is.');
    }

    private static function knowledgeRuleForm(array $c,array $k):string
    {
        if(!($c['can_manage']??false)||!($k['can_create']??false)||empty($c['csrf']))return '';
        $retry=($k['retry']??false)===true;
        $activities=$k['activities']??[];
        $posted=$retry?($c['submitted']['knowledge_rule']??[]):($activities['fields']??[]);
        if(!is_array($posted))$posted=[];
        $raw=static fn(string $key):string=>is_string($posted[$key]??null)?$posted[$key]:'';
        $value=static fn(string $key):string=>self::h($raw($key));
        $selected=static fn(string $key,string $option):string=>$raw($key)===$option?' selected':'';
        $f='';
        if(!empty($activities['invalid']))$f.='<p role="status">Activiteit gewijzigd of niet passend. Kies opnieuw.</p>';
        if(!empty($activities['choices'])){
            $f.='<details class="mjop-editor"><summary>MY REV als kennisconcept ('.count($activities['choices']).')</summary>'
                .'<p>Activiteiten met dezelfde bouwdeelcode, een opgegeven eenheid en een bekende cyclus. Controleer de toepassing zelf.</p><ul>';
            foreach($activities['choices'] as $choice){
                $url=self::url($c,['tab'=>'inspection','edit'=>$c['edit'],'knowledge_project'=>$k['project'],
                    'knowledge_domain'=>$k['domain'],'knowledge_activity'=>$choice['token']]);
                $f.='<li><a href="'.self::h($url).'#mjop-rule">'.self::h($choice['code'].' · '.$choice['description']).'</a> · '
                    .self::h($choice['unit']).' · '.(int)$choice['cycle'].' jaar</li>';
            }
            $f.='</ul></details>';
        }
        if(!empty($activities['fields']))$f.='<p class="mjop-note">MY REV overgenomen als invoer. Controleer de cyclus en vul materiaal, type en eventueel de gebrekcode aan. Het prijspeil ontbreekt, daarom is geen tarief ingevuld.</p>';
        $f.='<span id="mjop-rule"></span><details class="mjop-editor"'.($retry||!empty($activities['fields'])?' open':'').'><summary>Nieuwe onderhoudskennis (concept)</summary><p class="mjop-note">Vul een controleerbare bron en toepassingsgegevens in. De regel is pas bruikbaar na goedkeuring in het kennismodel. Geen standaardcyclus of fictieve prijs.</p><form class="mjop-form" method="post" action="'.self::h(self::url($c,['tab'=>'inspection'])).'#mjop-knowledge"><input type="hidden" name="csrf_token" value="'.self::h($c['csrf']).'"><input type="hidden" name="revision" value="'.(int)$c['revision'].'"><input type="hidden" name="scenario_id" value="'.self::h($c['scenario_id']??'basis').'"><input type="hidden" name="knowledge_project" value="'.(int)$k['project'].'"><input type="hidden" name="knowledge_domain" value="'.self::h($k['domain']).'">'.self::hiddenScope($c).'<div class="mjop-form-grid">';
        foreach(['title'=>['Titel',255],'classification'=>['Classificatie (exacte bouwdeelcode)',100],'material'=>['Materiaal',180],'defect_code'=>['Gebrekcode (leeg bij preventief)',100],'unit'=>['Eenheid',30],'source'=>['Bron / document en revisie',1000]] as $key=>[$label,$max]){
            $f.='<label class="mjop-field"><span>'.self::h($label).'</span><input name="knowledge_rule['.$key.']" maxlength="'.$max.'" value="'.$value($key).'"'.($key==='defect_code'?'':' required').'></label>';
        }
        $f.='<label class="mjop-field mjop-field-wide"><span>Maatregelomschrijving</span><textarea required name="knowledge_rule[description]" maxlength="2000" rows="3">'.$value('description').'</textarea></label><label class="mjop-field"><span>Type maatregel</span><select required name="knowledge_rule[kind]"><option value="">Kies</option>';
        foreach(['herstel','vervanging','preventief','verbetering'] as $kind)$f.='<option value="'.$kind.'"'.$selected('kind',$kind).'>'.self::h(ucfirst($kind)).'</option>';
        $f.='</select></label><label class="mjop-field"><span>Cyclus in jaren (0 = eenmalig)</span><input required type="number" min="0" max="100" step="1" name="knowledge_rule[cycle_years]" value="'.$value('cycle_years').'"></label>';
        $f.='<label class="mjop-field"><span>Referentiedatum cyclus</span><select required name="knowledge_rule[cycle_basis]"><option value="">Kies</option><option value="maintenance"'.$selected('cycle_basis','maintenance').'>Laatste onderhoud</option><option value="installation"'.$selected('cycle_basis','installation').'>Plaatsing of vervanging</option></select></label>';
        $f.='<label class="mjop-field"><span>Bouwjaar toegestaan als terugval?</span><select required name="knowledge_rule[building_year_fallback]"><option value="">Kies</option><option value="0"'.$selected('building_year_fallback','0').'>Nee</option><option value="1"'.$selected('building_year_fallback','1').'>Ja, mits gecontroleerd</option></select></label>';
        $f.='<label class="mjop-field"><span>Herkomstsoort bronprijs</span><select name="knowledge_rule[price_kind]"><option value="">Kies bij een prijs</option>';
        foreach(\Brebo\Office\Maintenance\OfficeMaintenanceAdvice::PRICE_KINDS as $option=>$label)$f.='<option value="'.self::h($option).'"'.$selected('price_kind',$option).'>'.self::h($label).'</option>';
        $f.='</select></label>';
        $f.='<label class="mjop-field"><span>Bronprijs excl. btw (optioneel)</span><input name="knowledge_rule[unit_cost_euros]" inputmode="decimal" maxlength="14" value="'.$value('unit_cost_euros').'"></label><label class="mjop-field"><span>Prijspeil bron (bij raming)</span><input type="number" name="knowledge_rule[price_year]" min="1900" max="2260" value="'.$value('price_year').'"></label></div><div class="mjop-form-actions"><button class="mjop-button" type="submit" name="action" value="save_knowledge_rule">Kennisregel als concept opslaan</button></div><input type="hidden" name="form_complete" value="1"></form></details>';
        return $f;
    }

    private static function knowledgeWorkspace(array $c): string
    {
        $k=$c['knowledge_workspace']??null;
        if (!is_array($k)||($k['enabled']??false)!==true) return '';
        $projects=$k['projects']??[];
        $h='<p class="mjop-note">Goedgekeurde projectkennis als naslag bij de inspectie. Geen automatische beoordeling, opslag of AI-overdracht.</p>';
        if (!empty($k['error'])) $h.='<p class="mjop-note" role="status">'.self::h($k['error']).'</p>';
        if ($projects===[]) return self::panel('Kennisbibliotheek',$h.'<p>Geen toegankelijke kennisprojecten bij dit gebouw.</p>');
        $hidden='<input type="hidden" name="building_id" value="'.(int)$c['building']['id'].'"><input type="hidden" name="tab" value="inspection"><input type="hidden" name="scenario_id" value="'.self::h($c['scenario_id']??'basis').'">'.self::hiddenScope($c);
        if (!empty($c['edit'])) $hidden.='<input type="hidden" name="edit" value="'.self::h($c['edit']).'">';
        $h.='<form class="mjop-form" method="get" action="/office-test/onderhoud">'.$hidden.'<div class="mjop-form-grid"><label class="mjop-field"><span>Kennisproject</span><select name="knowledge_project" required><option value="">Kies gekoppeld project</option>';
        foreach($projects as $project) $h.='<option value="'.(int)$project['id'].'"'.(($k['project']??null)===$project['id']?' selected':'').'>'.self::h($project['label']).'</option>';
        $h.='</select></label><label class="mjop-field"><span>Kennisgebied</span><select name="knowledge_domain">';
        foreach(['inspection'=>'Inspectie en advies','construction'=>'Materialen en bouwtechniek'] as $domain=>$label) $h.='<option value="'.$domain.'"'.(($k['domain']??'inspection')===$domain?' selected':'').'>'.$label.'</option>';
        $h.='</select></label></div><div class="mjop-form-actions"><button class="mjop-button mjop-button-secondary" type="submit">Bronnen tonen</button></div></form>';
        if (($k['project']??null)!==null) {
            if(($k['created']??false)&&($k['can_create']??false))$h.='<p class="mjop-note" role="status">Kennisregel als concept opgeslagen; goedkeuring is nog nodig.</p>';
            $reviewUrl='/office-test/beheer/ai-kennis?'.http_build_query(['project_id'=>$k['project'],'domain'=>$k['domain'],'status'=>($k['created']??false)?'draft':'all']);
            $h.='<p><a class="mjop-button mjop-button-secondary" href="'.self::h($reviewUrl).'" target="_blank" rel="noopener">Kennis beoordelen en beheren</a></p>';
            $h.=self::knowledgeRuleForm($c,$k);
            if(!empty($k['price_created']))$h.='<p class="mjop-note" role="status">Materiaalprijs als projectgebonden prijsbewijsconcept opgeslagen. Het betreft een historische kostprijs, geen MJOP-raming; onafhankelijke beoordeling is nog nodig.</p>';
            if(($k['domain']??'')==='construction'&&($k['can_create']??false)){
                $h.='<details class="mjop-editor" id="mjop-material-price-evidence"><summary>Beoordeelde materiaalprijs als prijsbewijs toevoegen</summary>'
                    .'<p class="mjop-note">Zoek in de centrale, beoordeelde materialenprijslijst. De exacte EUR-prijs, eenheid, ingangsdatum, importrevisie en bronhash worden opnieuw op de server gecontroleerd. De kostprijs wordt nooit automatisch een onderhoudsraming.</p>';
                if(!($k['can_read_materials']??false)){
                    $h.='<p class="mjop-note">Voor deze bron is afzonderlijk leesrecht op Materialen nodig.</p>';
                }else{
                    $searchUrl=self::url($c,['tab'=>'inspection','knowledge_project'=>$k['project'],'knowledge_domain'=>'construction','material_browse'=>'1']);
                    $h.='<form class="mjop-form" method="get" action="/office-test/onderhoud">'.self::hiddenScope($c)
                        .'<input type="hidden" name="tab" value="inspection"><input type="hidden" name="knowledge_project" value="'.(int)$k['project'].'">'
                        .'<input type="hidden" name="knowledge_domain" value="construction"><input type="hidden" name="material_browse" value="1">';
                    if(!empty($c['edit']))$h.='<input type="hidden" name="edit" value="'.self::h($c['edit']).'">';
                    $h.='<label class="mjop-field"><span>Zoek leverancier, artikelcode of omschrijving</span><input type="search" name="material_search" maxlength="120" value="'.self::h($k['material_search']??'').'" placeholder="Zoek materiaal…"></label>'
                        .'<div class="mjop-form-actions"><button class="mjop-button mjop-button-secondary" type="submit">Zoek materiaalprijzen</button></div></form>';
                    if(!empty($k['material_error']))$h.='<p class="mjop-note" role="status">'.self::h($k['material_error']).'</p>';
                    $sources=$k['material_sources']??[];
                    if($sources){
                        $h.='<div class="mjop-table-wrap"><table class="mjop-table"><thead><tr><th>Leverancier / artikel</th><th>Omschrijving</th><th>Eenheid</th><th>EUR / EH excl. btw</th><th>Ingangsdatum</th><th>Importrevisie</th><th>Actie</th></tr></thead><tbody>';
                        foreach($sources as $source){
                            $url=self::url($c,['tab'=>'inspection','knowledge_project'=>$k['project'],'knowledge_domain'=>'construction',
                                'material_browse'=>'1','material_search'=>$k['material_search']??'','material_source'=>$source['token']]);
                            $h.='<tr><td>'.self::h($source['supplier'].' · '.$source['article_code']).'</td><td>'.self::h($source['description']).'</td>'
                                .'<td>'.self::h($source['unit']).'</td><td>€ '.self::h(str_replace('.',',',(string)$source['net_price'])).'</td><td>'.self::h($source['valid_from']).'</td><td>'.(int)$source['import_id'].'</td>'
                                .'<td><a class="mjop-button mjop-button-secondary" href="'.self::h($url).'#mjop-material-price-evidence">Selecteer prijsbewijs</a></td></tr>';
                        }
                        $h.='</tbody></table></div><p class="mjop-note">Maximaal 50 actuele beoordeelde EUR-prijzen per zoekopdracht.</p>';
                    }elseif(($k['material_browse']??false)===true)$h.='<p class="mjop-note">Geen passende actuele beoordeelde materiaalprijzen gevonden.</p>';
                    if(is_array($source=$k['material_selected']??null)){
                        $h.='<h3>Geselecteerd prijsbewijs</h3><p><strong>'.self::h($source['supplier'].' · '.$source['article_code']).'</strong> · '.self::h($source['description']).'</p>'
                            .'<p>'.self::h($source['unit']).' · € '.self::h($source['net_price']).' · EUR · geldig vanaf '.self::h($source['valid_from']).'</p>'
                            .'<p class="mjop-note">Bronprijssoort: kostprijs. Deze prijs wordt alleen als bewijs vastgelegd en kan niet rechtstreeks in de MJOP-raming worden overgenomen.</p>';
                        $f=self::form($c,'save_material_price_evidence');
                        $f.='<input type="hidden" name="knowledge_project" value="'.(int)$k['project'].'"><input type="hidden" name="knowledge_domain" value="construction">'
                            .'<input type="hidden" name="material_source_token" value="'.self::h($source['token']).'"><input type="hidden" name="form_complete" value="1">'
                            .'<div class="mjop-form-actions"><button class="mjop-button" type="submit">Prijsbewijs als concept opslaan</button></div></form>';
                        $h.=$f;
                    }
                }
                $h.='</details>';
            }
            if(($k['domain']??'')==='construction'){
                $h.='<details class="mjop-editor" id="mjop-calc-recipe-evidence"'.(($k['calc_browse']??false)||!empty($k['calc_reference_data'])?' open':'').'><summary>Goedgekeurde calculatierecepten als kennisbron</summary>'
                    .'<p class="mjop-note">Kies een exact goedgekeurde offerteversie uit dit project. De receptstructuur, normen en meetbasis worden als bronbewijs vastgelegd. Historische hoeveelheden en bedragen worden niet overgenomen en vormen nooit automatisch een MJOP-raming of onderhoudscyclus.</p>';
                if(!($k['can_read_calc']??false)){
                    $h.='<p class="mjop-note">Er is geen toegankelijke, goedgekeurde Calc-bron voor dit project of de bronfunctie is niet vrijgegeven.</p>';
                }else{
                    $calcHidden=$hidden.'<input type="hidden" name="knowledge_project" value="'.(int)$k['project'].'">'
                        .'<input type="hidden" name="knowledge_domain" value="construction"><input type="hidden" name="calc_browse" value="1">';
                    if(!empty($c['part']))$calcHidden.='<input type="hidden" name="part" value="'.self::h($c['part']).'">';
                    $page=(int)($k['calc_sources']['page']??1);$pages=(int)($k['calc_sources']['pages']??1);
                    $h.='<form class="mjop-form" method="get" action="/office-test/onderhoud#mjop-calc-recipe-evidence">'.$calcHidden
                        .'<label class="mjop-field"><span>Zoek goedgekeurde offerte of calculatie</span><input type="search" name="calc_search" maxlength="120" value="'.self::h($k['calc_search']??'').'" placeholder="Offertenummer of dossier"></label>'
                        .'<div class="mjop-form-actions"><button class="mjop-button mjop-button-secondary" type="submit">Bronversies zoeken</button></div></form>';
                    if(!empty($k['calc_sources']['options'])){
                        $h.='<form class="mjop-form" method="get" action="/office-test/onderhoud#mjop-calc-recipe-evidence">'.$calcHidden
                            .'<input type="hidden" name="calc_search" value="'.self::h($k['calc_search']??'').'"><input type="hidden" name="calc_page" value="'.$page.'">'
                            .'<label class="mjop-field"><span>Exacte goedgekeurde offerteversie</span><select name="calc_reference" required><option value="">Kies een bronversie</option>';
                        foreach($k['calc_sources']['options'] as $option){
                            $h.='<option value="'.self::h($option['selector']).'"'.(($k['calc_reference_data']['selector']??'')===$option['selector']?' selected':'').(!empty($option['unavailable'])?' disabled':'').'>'.self::h($option['label']).'</option>';
                        }
                        $h.='</select></label><div class="mjop-form-actions"><button class="mjop-button mjop-button-secondary" type="submit">Bronversie openen</button></div></form>';
                    }
                    if($pages>1){
                        $params=['tab'=>'inspection','knowledge_project'=>$k['project'],'knowledge_domain'=>'construction','calc_browse'=>'1','calc_search'=>$k['calc_search']??''];
                        if(!empty($c['edit']))$params['edit']=$c['edit'];
                        $h.='<nav class="mjop-form-actions" aria-label="Goedgekeurde bronversies per pagina"><span>Pagina '.$page.' van '.$pages.'</span>';
                        if($page>1)$h.='<a class="mjop-button mjop-button-secondary" href="'.self::h(self::url($c,$params+['calc_page'=>$page-1])).'#mjop-calc-recipe-evidence">Vorige pagina</a>';
                        if($page<min($pages,100000))$h.='<a class="mjop-button mjop-button-secondary" href="'.self::h(self::url($c,$params+['calc_page'=>$page+1])).'#mjop-calc-recipe-evidence">Volgende pagina</a>';
                        $h.='</nav>';
                    }
                    if(!empty($k['calc_error']))$h.='<p class="mjop-note" role="status">'.self::h($k['calc_error']).'</p>';
                    if(($k['calc_browse']??false)===true&&(int)($k['calc_sources']['count']??0)===0)$h.='<p class="mjop-note">Geen goedgekeurde offerteversies met een aantoonbare projectoverdracht gevonden.</p>';
                    if(is_array($reference=$k['calc_reference_data']??null)){
                        $h.='<p><strong>'.self::h($reference['label']).'</strong> · '.self::h($reference['approval']).' · valuta '.self::h($reference['currency']).'</p>';
                        if((int)$reference['unavailable_count']>0)$h.='<p class="mjop-note">Een of meer bronrecepten zijn niet volledig controleerbaar en worden niet aangeboden.</p>';
                        if(($reference['recipes']??[])===[])$h.='<p class="mjop-note">Deze exacte offerteversie bevat geen volledig controleerbare bouwdeelrecepten.</p>';
                        foreach(($reference['recipes']??[]) as $recipe){
                            $recipeUrl=self::url($c,['tab'=>'inspection','knowledge_project'=>$k['project'],'knowledge_domain'=>'construction',
                                'calc_browse'=>'1','calc_search'=>$k['calc_search']??'','calc_page'=>$page,'calc_reference'=>$reference['selector'],'calc_recipe'=>$recipe['instance_id']]+(!empty($c['edit'])?['edit'=>$c['edit']]:[]));
                            $h.='<details class="mjop-section"><summary>'.self::h($recipe['name']).' · '.count($recipe['lines']).' regels · bronmeeteenheid '.self::h($recipe['source_unit']).'</summary>'
                                .'<p class="mjop-note">Receptrevisie '.self::h(substr($recipe['recipe_snapshot_hash'],0,12)).'. Alleen norm- en regelstructuur; geen historische aantallen, tarieven of bedragen.</p>'
                                .'<div class="mjop-table-wrap"><table class="mjop-table"><thead><tr><th>Werkzaamheid</th><th>Eenheid</th><th>Meetbasis × norm</th><th>Normbron</th><th>Tariefcode</th><th>Verlies / verpakking</th><th>Prijsbasis</th></tr></thead><tbody>';
                            foreach($recipe['lines'] as $line){
                                $basis=['source'=>'Bouwdeelhoeveelheid','item'=>'Aantal elementen','perimeter_m'=>'Omtrek (m)','area_m2'=>'Oppervlakte (m²)','line'=>'Benodigd van andere regel'][$line['basis']]??$line['basis'];
                                $h.='<tr><td>'.self::h($line['description']).'</td><td>'.self::h($line['unit']).'</td>'
                                    .'<td>'.self::h($basis).' × '.self::h($line['factor']).'</td><td>'.self::h($line['norm_source']).'</td>'
                                    .'<td>'.self::h($line['rate_code']).'</td><td>'.self::h($line['loss_pct']).'% / '.self::h($line['package_size']).'</td>'
                                    .'<td>'.self::h($line['price_basis']).'</td></tr>';
                            }
                            $h.='</tbody></table></div><p><a class="mjop-button mjop-button-secondary" href="'.self::h($recipeUrl).'#mjop-calc-recipe-evidence">Selecteer recept als kennisbewijs</a></p></details>';
                        }
                    }
                    if(is_array($selectedRecipe=$k['calc_selected']??null)){
                        $recipe=$selectedRecipe['recipe'];$evidence=$selectedRecipe['evidence'];$point=$selectedRecipe['point'];
                        $h.='<h3>Geselecteerd Calc-recept</h3><p><strong>'.self::h($recipe['name']).'</strong> · '.self::h($recipe['source_unit']).' · '.self::h($point['label']).'</p>'
                            .'<p class="mjop-note">Bronofferteversie '.(int)$evidence['quotation_id'].' / '.(int)$evidence['quotation_version']
                            .' · bronhash '.self::h(substr($evidence['quotation_source_sha256'],0,12))
                            .' · recepthash '.self::h(substr($evidence['recipe_snapshot_sha256'],0,12)).'. Geen historische prijs of hoeveelheid wordt opgeslagen.</p>';
                        if($k['can_create']??false){
                            $f=self::form($c,'save_calc_recipe_evidence');
                            $f.='<input type="hidden" name="knowledge_project" value="'.(int)$k['project'].'"><input type="hidden" name="knowledge_domain" value="construction">'
                                .'<input type="hidden" name="calc_reference" value="'.self::h($point['selector']).'">'
                                .'<input type="hidden" name="calc_recipe_id" value="'.self::h($recipe['instance_id']).'">'
                                .'<input type="hidden" name="calc_recipe_hash" value="'.self::h($recipe['recipe_snapshot_hash']).'">'
                                .'<input type="hidden" name="calc_source_hash" value="'.self::h($recipe['reference_source_hash']).'">'
                                .'<input type="hidden" name="form_complete" value="1"><div class="mjop-form-actions">'
                                .'<button class="mjop-button" type="submit">Calc-recept als kennisconcept opslaan</button></div></form>';
                            $h.=$f;
                        }
                    }
                }
                if(!empty($k['calc_created']))$h.='<p class="mjop-note" role="status">Calc-recept als projectgebonden kennisconcept opgeslagen. De bron bevat norm- en regelstructuur, geen actuele MJOP-raming; onafhankelijke beoordeling is nog nodig.</p>';
                $h.='</details>';
            }
            $rows=$k['catalogue']??[];
            $suggestions=array_filter($rows,static fn(array $row):bool=>isset($row['suggestion']));
            if ($suggestions) {
                $h.='<h3>Passende maatregelen</h3><p class="mjop-note">Geselecteerd op bouwdeelcode en eventuele gebrekcode. Controleer materiaal en eenheid voordat je het advies berekent.</p>';
                foreach ($suggestions as $row) {
                    $s=$row['suggestion'];
                    $cycle=$s['cycle_years']===0?'Eenmalig':($s['cycle_years']===1?'Jaarlijks':'Elke '.$s['cycle_years'].' jaar');
                    $priceKind=$s['price_kind']??null;
                    $price=$s['price_year']===null?'Geen bronprijs':match($priceKind){'estimate'=>'Onderhoudsraming · prijspeil '.$s['price_year'],'cost'=>'Historische kostprijs · '.$s['price_year'],'offer'=>'Historische offerteprijs · '.$s['price_year'],'actual'=>'Werkelijke kosten · '.$s['price_year'],default=>'Oude bronprijs niet geclassificeerd'};
                    $token=$row['id'].':'.$row['revision'].':'.$row['sha256'];
                    $url=self::url($c,['tab'=>'inspection','edit'=>$c['edit'],'knowledge_project'=>$k['project'],'knowledge_domain'=>$k['domain'],'knowledge_source'=>$token]);
                    $h.='<article><h4>'.self::h($s['description']).'</h4><p>'.self::h(implode(' · ',[ucfirst($s['kind']),$s['material'],$s['unit'],$cycle,$price])).'</p>'
                        .'<p>'.self::h($row['title']).' · revisie '.(int)$row['revision'].'</p><a class="mjop-button mjop-button-secondary" href="'.self::h($url).'#mjop-advice">Voorstel bekijken</a></article>';
                }
                $h.='<details><summary>Alle goedgekeurde bronnen ('.count($rows).')</summary>';
            } elseif ($rows && !empty($k['suggesting'])) {
                $h.='<p class="mjop-note">Geen passende maatregel gevonden in de getoonde bronnen.</p>';
            }
            if ($rows===[]) $h.='<p class="mjop-note">Geen actuele goedgekeurde bronnen voor deze selectie.</p>';
            else {
                $h.='<div class="mjop-table-wrap"><table class="mjop-table"><thead><tr><th>Bron</th><th>Revisie</th><th>Referentie</th><th>Inzien</th></tr></thead><tbody>';
                foreach($rows as $row) {
                    $token=$row['id'].':'.$row['revision'].':'.$row['sha256'];
                    $url=self::url($c,['tab'=>'inspection','edit'=>$c['edit']??'','knowledge_project'=>$k['project'],'knowledge_domain'=>$k['domain'],'knowledge_source'=>$token]);
                    $h.='<tr><td>'.self::h($row['title']).'</td><td>'.(int)$row['revision'].'</td><td>'.self::h($row['source']).'</td><td><a href="'.self::h($url).'#mjop-knowledge">Bron bekijken</a></td></tr>';
                }
                $h.='</tbody></table></div><p class="mjop-note">Maximaal 100 actuele bronnen per selectie.</p>';
            }
            if ($suggestions) $h.='</details>';
        }
        if (is_array($selected=$k['selected']??null)) {
            $evidence=json_decode((string)$selected['content'],true);
            if(is_array($evidence)&&($evidence['schema']??null)==='mjop_price_evidence_v1'){
                $h.='<h3>Prijsbewijs · '.self::h($selected['title']).'</h3><p>Revisie '.(int)$selected['revision'].' · Bron: '.self::h($selected['source']).'</p>'
                    .OfficeMaintenanceReport::table(['Brongegeven','Vastgelegde waarde'],[
                        ['Leverancier',$evidence['supplier']??''],['Artikelcode',$evidence['article_code']??''],['Omschrijving',$evidence['description']??''],
                        ['Eenheid',$evidence['unit']??''],['Kostprijs excl. btw',($evidence['currency']??'').' '.str_replace('.',',',(string)($evidence['net_price']??''))],
                        ['Geldig vanaf',$evidence['valid_from']??''],['Prijs-ID',$evidence['price_id']??''],['Importrevisie',$evidence['import_id']??''],
                        ['Bronhash',$evidence['source_sha256']??'']])
                    .'<p class="mjop-note">Dit is een goedgekeurd historisch materiaalprijsbewijs, geen onderhoudsraming. Het bedrag wordt niet door de MJOP-adviesfunctie overgenomen.</p>'
                    .'<p class="mjop-note">Kennisbronhash: '.self::h($selected['sha256']).'</p>';
            }elseif(is_array($evidence)&&($evidence['schema']??null)==='mjop_calc_recipe_evidence_v1'){
                $lineRows=[];
                foreach(($evidence['lines']??[]) as $line)$lineRows[]=[
                    $line['description']??'',$line['unit']??'',$line['basis']??'',$line['factor']??'',
                    $line['norm_source']??'',$line['rate_code']??'',$line['loss_pct']??'',$line['package_size']??'',$line['price_basis']??''];
                $h.='<h3>Calc-receptbewijs · '.self::h($selected['title']).'</h3><p>Revisie '.(int)$selected['revision'].' · bron '.self::h($selected['source']).'</p>'
                    .OfficeMaintenanceReport::table(['Werkzaamheid','Eenheid','Meetbasis','Norm','Normbron','Tariefcode','Verlies %','Verpakking','Prijsbasis'],$lineRows)
                    .'<p class="mjop-note">Goedgekeurde calculatiebron; alleen norm- en regelstructuur. Historische hoeveelheden en bedragen zijn niet opgeslagen. Dit is geen MJOP-maatregel, onderhoudscyclus of prijsraming.</p>'
                    .'<p class="mjop-note">Offertebronhash: '.self::h($evidence['quotation_source_sha256']??'').' · recepthash: '.self::h($evidence['recipe_snapshot_sha256']??'').'</p>';
            }else{
                $h.='<h3>'.self::h($selected['title']).'</h3><p>Revisie '.(int)$selected['revision'].' · Bron: '.self::h($selected['source']).'</p><p>'.nl2br(self::h($selected['content'])).'</p><p class="mjop-note">Bronhash: '.self::h($selected['sha256']).'</p>';
            }
        }
        return '<details class="mjop-editor" id="mjop-knowledge"'.(($k['project']??null)!==null||!empty($k['suggesting'])||!empty($k['error'])?' open':'').'><summary>Kennisbibliotheek</summary>'.$h.'</details>';
    }

    private static function adviceWorkspace(array $c):string
    {
        if (!$c['can_manage'] || !preg_match('/^new-measure(?:-for-defect)?:/D',(string)($c['edit']??''))) return '';
        $a=$c['maintenance_advice']??null;
        if (!is_array($a)) return self::panel('Onderhoudsadvies','<p class="mjop-note">Kies in de kennisbibliotheek een actuele goedgekeurde onderhoudsregel voor dit bouwdeel of gebrek.</p>');
        if (!($a['available']??false)) return self::panel('Onderhoudsadvies','<p class="mjop-note">'.self::h($a['message']??'Geen passend advies.').'</p>');
        $k=$c['knowledge_workspace'];$s=$a['source'];
        $hidden=['building_id'=>$c['building']['id'],'tab'=>'inspection','scenario_id'=>$c['scenario_id']??'basis','edit'=>$c['edit'],'knowledge_project'=>$k['project'],'knowledge_domain'=>$k['domain'],'knowledge_source'=>$s['id'].':'.$s['revision'].':'.$s['sha256'],'advice_preview'=>'1','advice_revision'=>(int)$c['revision']];
        $f='<form class="mjop-form" method="get" action="/office-test/onderhoud">'.self::hiddenScope($c);
        foreach($hidden as $key=>$val)$f.='<input type="hidden" name="'.self::h($key).'" value="'.self::h($val).'">';
        $f.='<p><strong>'.self::h($a['description']).'</strong> · '.self::h($a['element_name']).' · Materiaal: '.self::h($a['material']).'</p><p class="mjop-note">Bron: '.self::h($s['reference']).' · revisie '.(int)$s['revision'].' · cyclus '.(int)$a['cycle_years'].' jaar (0 = eenmalig).</p><div class="mjop-form-grid"><label class="mjop-field"><span>Referentiejaar betreft</span><select name="advice_basis"><option value="">Onbekend</option>';
        $options=[$a['cycle_basis']=>$a['cycle_basis']==='maintenance'?'Laatste onderhoud':'Plaatsing of vervanging'];
        if($a['building_year_fallback'])$options['building']='Bouwjaar (expliciete terugval)';
        foreach($options as $key=>$label)$f.='<option value="'.self::h($key).'"'.($a['reference_basis']===$key?' selected':'').'>'.self::h($label).'</option>';
        $f.='</select></label><label class="mjop-field"><span>Bekend referentiejaar</span><input type="number" name="advice_year" min="1900" max="'.(int)date('Y').'" value="'.self::h($a['reference_year']).'"></label></div><label class="mjop-check"><input type="checkbox" name="advice_material_confirm" value="1" required'.($a['calculated']?' checked':'').'><span>Materiaal en toepasselijkheid gecontroleerd</span></label><div class="mjop-form-actions"><button class="mjop-button mjop-button-secondary" type="submit">Bereken conceptadvies</button>'.($a['calculated']?'<button class="mjop-button" type="submit" name="advice_takeover" value="1">Neem over in maatregelconcept</button>':'').'</div></form>';
        if ($a['calculated']) {
            $f.='<h3>Concept – nog niet opgeslagen</h3>'.OfficeMaintenanceReport::table(['Advies','Uitkomst'],[
                ['Voorgesteld uitvoeringsjaar',$a['recommended_year']??'Onbekend'],['Cyclusdatum',$a['cycle_due']??'Onbekend'],
                ['Technisch uiterlijk jaar',$a['technical_latest']??'Niet vastgelegd'],['Bevestigde conditie',$a['condition']??'Onbekend'],
                ['Eenheidsraming excl. btw',$a['unit_cost_cents']!==null?number_format($a['unit_cost_cents']/100,0,',','.').' euro / '.$a['unit']:'Nog te bepalen'],['Prijssoort bron',isset($a['price_kind'])&&isset(OfficeMaintenanceAdvice::PRICE_KINDS[$a['price_kind']])?OfficeMaintenanceAdvice::PRICE_KINDS[$a['price_kind']]:($a['price_year']!==null?'Niet geclassificeerd':'Niet vastgelegd')],['Prijspeil bron',$a['price_year']??'Onbekend']]);
            $f.='<ul>';foreach($a['warnings'] as $warning)$f.='<li>'.self::h($warning).'</li>';$f.='</ul><p class="mjop-note">Neem uitsluitend gecontroleerde waarden over in het bestaande maatregelformulier. Bron-ID '.self::h($s['id']).' · SHA-256 '.self::h($s['sha256']).'.</p>';
        }
        return self::panel('Onderhoudsadvies',$f);
    }

    /** Selection is resolved only against this authenticated dossier; totals remain in the existing plan. */
    /** Complete private code navigation, not a forty-row preview. Physical and reference codes stay distinct. */
    private static function partCatalogue(array $c):string
    {
        if(!$c['can_manage'])return '';
        $parts=$c['reference_parts']??[];
        $lib=$c['reference_library']??null;
        $h='<div class="mjop-catalogue" data-mjop-catalogue><h3>Bouwdelenbibliotheek</h3>';
        if($parts===[]){
            if(is_array($lib)&&($lib['available']??false)&&($lib['kind']??'')==='parts')return self::referencePanel($c);
            return $h.'<p class="mjop-note">'.self::h($lib['message']??'Bronbibliotheken niet beschikbaar. Handmatige registratie blijft beschikbaar.').'</p></div>';
        }
        $groups=[];$labels=[];
        foreach($parts as $row){
            $normal=str_replace('.','',(string)$row['code']);$major=substr($normal,0,2);
            $groups[$major][]=$row;
            if(strlen($normal)===2)$labels[$major]=$row['description'];
        }
        ksort($groups,SORT_NATURAL);
        $h.='<label class="mjop-field"><span>Zoek op code of omschrijving</span><input type="search" data-mjop-catalogue-search maxlength="120" placeholder="Zoek bouwdeel…" autocomplete="off"></label>';
        $h.='<p class="mjop-muted" aria-live="polite" data-mjop-catalogue-count>'.count($parts).' bouwdeelcodes</p><p class="mjop-muted">Historische NEN 2767-2:2008 bron. Selecteer een code om een nieuw bouwdeelconcept te openen.</p>';
        $h.='<div class="mjop-catalogue-scroll" aria-label="Alle bouwdeelgroepen">';
        $selected=(string)($c['reference_defaults']['classification']??'');
        foreach($groups as $major=>$rows){
            $group=(string)$major;$open=$selected!==''&&substr(str_replace('.','',$selected),0,2)===$group;
            $label=$labels[$major]??'';
            $h.='<details class="mjop-catalogue-group" data-mjop-catalogue-group'.($open?' open':'').'><summary>'.self::h($group.($label!==''?' · '.$label:'')).' <span>('.count($rows).')</span></summary>';
            foreach($rows as $row){
                $url=self::url($c,['tab'=>'inspection','part'=>'','reference_pick'=>$row['code']]);
                $h.='<a class="mjop-catalogue-choice" data-mjop-catalogue-row href="'.self::h($url).'#mjop-inspection-workspace"'.($selected===$row['code']?' aria-current="true"':'').'><strong>'.self::h($row['code']).'</strong><span>'.self::h($row['description']).'</span><span class="mjop-catalogue-action">Overnemen als concept</span></a>';
            }
            $h.='</details>';
        }
        $h.='</div>';
        if(is_array($lib)&&!($lib['available']??false)&&$c['tab']==='inspection')$h.='<p class="mjop-note">'.self::h($lib['message']).'</p>';
        return $h.'</div>';
    }

    private static function partWorkspace(array $c):string
    {
        $d=$c['dossier'];$elements=array_column($d['elements'],null,'id');
        $edit=(string)($c['edit']??'');$part=(string)($c['part']??'');
        $postedAction=$c['submitted']['action']??'';
        $active=$c['tab'];
        if($active==='inspection'){
            if($postedAction==='save_defect'||preg_match('/^(?:defect|new-defect):/D',$edit))$active='defects';
            elseif($postedAction==='save_measure'||preg_match('/^(?:measure|new-measure|new-measure-for-defect):/D',$edit))$active='measures';
        }
        if(isset($elements[$edit]))$part=$edit;
        elseif(preg_match('/^(new-defect|new-measure|defect|measure|new-measure-for-defect):(.+)$/D',$edit,$m)){
            if(in_array($m[1],['new-defect','new-measure'],true))$part=$m[2];
            else foreach($d[$m[1]==='measure'?'measures':'defects'] as $row)if($row['id']===$m[2]){$part=$row['element_id'];break;}
        }elseif(in_array($c['tab'],['defects','measures'],true)){
            foreach($d[$c['tab']] as $row)if($row['id']===$edit){$part=$row['element_id'];break;}
        }
        $ref=$c['reference_defaults']['element_id']??$c['reference_library']['element_id']??null;
        if(is_string($ref)&&isset($elements[$ref]))$part=$ref;
        $posted=$c['submitted']['entity']['element_id']??null;
        if(is_string($posted)&&isset($elements[$posted]))$part=$posted;
        $postedId=$c['submitted']['entity']['id']??'';
        if($postedAction==='save_element'&&is_string($postedId)&&isset($elements[$postedId]))$part=$postedId;
        $newPart=$active==='inspection'&&($edit==='new-element'||isset($c['reference_defaults']['classification'])
            ||($postedAction==='save_element'&&$postedId===''));
        if($newPart)$part='';
        elseif(!isset($elements[$part]))$part=(string)array_key_first($elements);
        $c['part']=$part;$e=$elements[$part]??null;
        if($active==='inspection'&&$edit===''&&!$newPart&&$e!==null&&$postedAction==='')$c['edit']=$part;
        if($edit==='new-element')$c['edit']='';
        // Existing direct library routes and validation retries use the same editors and save actions.
        if($c['tab']!=='inspection'&&$e!==null&&$edit===''&&$postedAction===''){
            $c['matrix_defaults']=['element_id'=>$part];
            if($active==='measures'&&isset($c['reference_library']['defect_id']))$c['matrix_defaults']['defect_id']=$c['reference_library']['defect_id'];
        }

        $h='<div class="mjop-part-workspace mjop-inspection-workspace" id="mjop-inspection-workspace" data-mjop-part-workspace><aside class="mjop-panel mjop-part-list"><h2>Bouwdelen</h2>'.self::partCatalogue($c).'<h3 class="mjop-inventory-heading">In dit gebouw</h3><nav aria-label="Bouwdelen selecteren">';
        foreach($elements as $id=>$row){
            $h.='<a class="mjop-part-choice" href="'.self::h(self::url($c,['tab'=>'inspection','part'=>$id])).'#mjop-inspection-workspace"'.($id===$part?' aria-current="true"':'').'><strong>'.self::h($row['code'].' · '.$row['name']).'</strong><span>'.self::h($row['zone']??'').' · '.self::h(($row['condition_verified']??false)?'Conditie '.$row['condition_score']:'Conditie niet bevestigd').'</span></a>';
        }
        if(!$elements)$h.='<p class="mjop-muted">Nog geen bouwdelen geïnventariseerd.</p>';
        $h.='</nav>';
        if($c['can_manage'])$h.='<p><a href="'.self::h(self::url($c,['tab'=>'inspection','part'=>'','edit'=>'new-element'])).'#mjop-inspection-workspace">+ Bouwdeel handmatig toevoegen</a></p>';
        $h.='</aside><section class="mjop-inspection-steps" data-mjop-selected-part="'.self::h($part).'">';
        $h.='<h2>'.self::h($e===null?($c['reference_defaults']['name']??'Nieuw bouwdeel'):$e['code'].' · '.$e['name']).'</h2>';
        if($e!==null)$h.='<p class="mjop-muted">'.self::h(($e['zone']??'').' / '.$e['discipline'].' · '.$e['quantity'].' '.$e['unit']).'</p>';
        $defects=[];$measures=['repair'=>[],'planned'=>[]];
        if($e!==null){
            foreach($d['defects'] as $r)if($r['element_id']===$part)$defects[]=$r;
            foreach($d['measures'] as $m)if($m['element_id']===$part)$measures[!empty($m['defect_id'])||($m['kind']??'')==='herstel'?'repair':'planned'][]=$m;
        }
        $step=static fn(string $id,string $label):string=>'<details class="mjop-editor mjop-inspection-step" name="mjop-inspection-step" data-mjop-step="'.$id.'"'.($active===$id?' open':'').'><summary>'.$label.'</summary>';
        $h.=$step('inspection','1. Inventarisatie en inspectie');
        if($e!==null){
            $h.='<p><strong>'.self::h(($e['condition_verified']??false)?'Conditie '.$e['condition_score'].' / 6':'Conditie niet bevestigd').'</strong> · '.self::h(OfficeMaintenanceReport::coverageLabel($e['inspection_coverage'])).'</p>';
            if($c['can_manage']&&$active!=='inspection')$h.='<p><a href="'.self::h(self::url($c,['tab'=>'inspection','edit'=>$part])).'#mjop-editor">Conditie / bouwdeel bewerken</a></p>';
        }
        if($active==='inspection'){
            if(isset($c['reference_defaults']['classification']))$h.='<p class="mjop-note" role="status">Broncode '.self::h($c['reference_defaults']['classification']).' overgenomen in een bewerkbaar concept. Vul de fysieke bouwdeelcode en inspectiegegevens in en sla bewust op.</p>';
            $h.=self::inspection($c);
        }
        if($e!==null&&$c['can_manage'])$h.='<p class="mjop-row-actions"><a class="mjop-button mjop-button-secondary" href="'.self::h(self::url($c,['tab'=>'defects','reference_element'=>$part])).'#mjop-inspection-workspace">Verder naar gebreken</a></p>';
        $h.='</details>'.$step('defects','2. Gebreken · '.count($defects));
        $h.='<h3>Gebreken, foto’s en risico</h3>';
        if($e===null)$h.='<p class="mjop-note">Sla eerst het geïnventariseerde bouwdeel op.</p>';
        else{
            if(!$defects)$h.='<p class="mjop-muted">Geen gebrek vastgelegd; dit is geen bewijs dat het bouwdeel gebrekenvrij is.</p>';
            foreach($defects as $r){
                $h.='<article class="mjop-part-defect"><h4>'.self::h($r['description']).'</h4><p>'.self::h($r['severity'].' / '.$r['intensity'].' · '.OfficeMaintenanceReport::num($r['extent_percent'],2).'% · '.OfficeMaintenanceReport::riskLabel($r['risk'])).'</p><p><strong>'.self::h(OfficeMaintenancePolicyView::summary($d,$r)).'</strong> · Technisch uiterlijk '.self::h($r['latest_year']??'niet bepaald').'</p>';
                if(!empty($r['photo_document_id'])){$photo=self::h(self::url($c,['view'=>'inspection_photo','photo_id'=>$r['photo_document_id']]));$h.='<a href="'.$photo.'"><img class="mjop-part-photo" loading="lazy" src="'.$photo.'" alt="'.self::h(($r['photo_caption']??'')?:'Gekoppelde inspectiefoto').'"></a>';}
                if($c['can_manage'])$h.='<div class="mjop-row-actions"><a href="'.self::h(self::url($c,['tab'=>'inspection','edit'=>'defect:'.$r['id']])).'#mjop-editor">Gebrek bewerken</a><a href="'.self::h(self::url($c,['tab'=>'inspection','edit'=>'new-measure-for-defect:'.$r['id']])).'#mjop-editor">+ Gekoppelde maatregel</a></div>';
                $h.='</article>';
            }
            if($c['can_manage'])$h.='<p><a href="'.self::h(self::url($c,['tab'=>'defects','reference_element'=>$part])).'">+ Gebrek uit bibliotheek / handmatig</a></p>';
            if($active==='defects'){
                $h.=self::referencePanel(array_replace($c,['tab'=>'defects']));
                $h.=$c['tab']==='inspection'?self::inspection($c):self::defects($c);
            }
            if($c['can_manage'])$h.='<p><a class="mjop-button mjop-button-secondary" href="'.self::h(self::url($c,['tab'=>'measures','reference_element'=>$part])).'#mjop-inspection-workspace">Verder naar maatregelen (ook zonder gebrek)</a></p>';
        }
        $h.='</details>'.$step('measures','3. Maatregelen · '.(count($measures['repair'])+count($measures['planned'])));
        $h.='<h3>Maatregelen en planjaren</h3>';
        if($e===null)$h.='<p class="mjop-note">Sla eerst het geïnventariseerde bouwdeel op.</p>';
        else{
            $years=[];foreach($c['plan']['occurrences'] as $row)if($row['element_id']===$part)$years[$row['measure_id']][]=$row['year'];
            foreach(['repair'=>'Herstel en gebrekgerichte maatregelen','planned'=>'Planmatige maatregelen en vervangingen'] as $type=>$label){
                $h.='<h4>'.self::h($label).'</h4>';
                if(!$measures[$type])$h.='<p class="mjop-muted">Nog geen maatregelen vastgelegd.</p>';
                foreach($measures[$type] as $m){
                    $h.='<article class="mjop-part-defect"><h4>'.self::h($m['description']).'</h4><p>Technisch eerste jaar '.self::h($m['first_year']).' · Uiterlijk '.self::h($m['latest_year']??'niet bepaald').' · '.self::h($m['quantity'].' '.$m['unit']).' × '.self::h(self::money($m['unit_cost_cents'],$c)).' · '.self::h(($m['cycle_years']??0)>0?'Iedere '.$m['cycle_years'].' jaar':'Eenmalig').'</p><p>Gekozen planning: '.self::h(isset($years[$m['id']])?implode(', ',array_unique($years[$m['id']])):'Niet opgenomen in deze selectie').'</p>';
                    if(($m['notes']??'')!=='')$h.='<p>'.self::h($m['notes']).'</p>';
                    if($c['can_manage'])$h.='<a href="'.self::h(self::url($c,['tab'=>'inspection','edit'=>'measure:'.$m['id']])).'#mjop-editor">Maatregel bewerken</a>';
                    $h.='</article>';
                }
            }
            if($c['can_manage'])$h.='<p><a href="'.self::h(self::url($c,['tab'=>'measures','reference_element'=>$part])).'">+ Planmatige maatregel (zonder gebrek)</a></p>';
            if($active==='measures'){
                $h.=self::referencePanel(array_replace($c,['tab'=>'measures']));
                $h.=$c['tab']==='inspection'?self::inspection($c):self::measures($c);
            }
            $h.='<p><a class="mjop-button mjop-button-secondary" href="'.self::h(self::url($c,['tab'=>'planning'])).'">Bekijk meerjarenplanning</a></p>';
        }
        return $h.'</details>'.self::inspectionManagement($c).'</section></div>';
    }

    /** Building-wide overview and administration stay accessible but outside the three working steps. */
    private static function inspectionManagement(array $c):string
    {
        $c['tab']='inspection';
        $h='<details class="mjop-editor mjop-inspection-management"><summary>Volledige inspectiematrix en risico-overzicht</summary>'.self::conditionRiskOverview($c).self::inspectionMatrix($c).'</details>';
        if(!$c['can_manage'])return $h;
        $rows=[];foreach($c['dossier']['elements'] as $e)$rows[]=[$e['code'].' · '.$e['name'],($e['zone']??'').' / '.$e['discipline'],$e['quantity'].' '.$e['unit'],OfficeMaintenanceReport::coverageLabel($e['inspection_coverage']),($e['condition_verified']??false)?(string)$e['condition_score']:'Niet bevestigd',$e['inspection_date']??'',$e['id']];
        return $h.'<details class="mjop-editor mjop-inspection-management"><summary>Bouwdelen beheren en archiveren</summary>'.self::itemTable($c,['Bouwdeel','Locatie / discipline','Hoeveelheid','Inspectiedekking','Conditie','Inspectiedatum'],$rows,'elements').'</details>';
    }

    private static function inspection(array $c):string
    {
        $h=self::knowledgeWorkspace($c).'<div id="mjop-advice">'.self::adviceWorkspace($c).'</div>';
        $photos=$c['photos']??[];
        if($photos!==[]){
            $p='<form class="mjop-form" method="get" action="/office-test/onderhoud"><input type="hidden" name="building_id" value="'.(int)$c['building']['id'].'"><input type="hidden" name="view" value="inspection_photo"><div class="mjop-form-grid"><label class="mjop-field"><span>Gebouwfoto</span><select name="photo_id" required><option value="">Selecteer een foto</option>';
            foreach($photos as $photo)$p.='<option value="'.(int)$photo['id'].'">'.self::h($photo['title']??$photo['filename']??('Gebouwfoto '.$photo['id'])).'</option>';
            $p.='</select></label></div><div class="mjop-form-actions"><button class="mjop-button mjop-button-secondary" type="submit">Foto bekijken</button></div></form>';
            $h.='<details class="mjop-editor"><summary>Foto’s uit het gebouwendossier bekijken</summary>'.$p.'<p class="mjop-note">Bekijk ook foto’s die nog niet aan een gebrek gekoppeld zijn. Bij foto-inzage blijft de foto binnen Office.</p></details>';
        }
        if(!$c['can_manage'])return $h;
        if(($c['photo_ai_enabled']??false)===true && $photos!==[]){
            $a=self::form($c,'suggest_photo').'<div class="mjop-form-grid"><label class="mjop-field"><span>Foto voor analyse</span><select name="photo_id" required><option value="">Selecteer een foto</option>';
            foreach($photos as $photo)$a.='<option value="'.(int)$photo['id'].'">'.self::h($photo['title']??$photo['filename']??('Gebouwfoto '.$photo['id'])).'</option>';
            $a.='</select></label></div><p class="mjop-note">Een verkleinde foto zonder bestandsmetadata wordt voor deze opdracht naar de centrale AI-provider verzonden. Gebruik alleen een geschikte foto zonder herkenbare personen of vertrouwelijke gegevens. Beoordeel de uitkomst zelf; niets wordt automatisch opgeslagen.</p><label class="mjop-check"><input type="checkbox" name="photo_ai_confirm" value="1" required><span>Ik bevestig dat deze foto voor AI-analyse mag worden verwerkt.</span></label><div class="mjop-form-actions"><button class="mjop-button" type="submit">Foto analyseren</button></div></form>';
            $h.='<details class="mjop-editor"'.(!empty($c['photo_proposal'])?' open':'').'><summary>AI-vooropname</summary>'.$a.'</details>';
        }
        if(is_array($c['photo_proposal']??null)){
            $proposal=$c['photo_proposal'];$source=$proposal['source'];$observation=$proposal['observation'];
            $p='<p class="mjop-note">Concept – menselijke beoordeling verplicht. Bronfoto <a href="'.self::h(self::url($c,['view'=>'inspection_photo','photo_id'=>$source['photoId']])).'">#'.self::h($source['photoId']).'</a> · dossierrevisie '.self::h($source['revision']).' · bronhash '.self::h($source['originalSha256']).'.</p><p>'.self::h($observation['summary']).'</p>';
            if($observation['observations']===[])$p.='<p class="mjop-note">Geen bruikbare waarnemingen voorgesteld; dit betekent niet dat het bouwdeel gebrekenvrij is.</p>';
            foreach($observation['observations'] as $row){
                $p.='<h3>'.self::h($row['building_part']).'</h3><p>'.self::h($row['visible_evidence']).'</p><p><strong>Mogelijk gebrek:</strong> '.self::h($row['possible_defect']??'Onbekend').'</p><p><strong>Vervolg:</strong> '.self::h($row['suggested_follow_up']??'Nog te beoordelen').'</p>';
            }
            if($observation['limitations']!==[]){$p.='<h3>Beperkingen</h3><ul>';foreach($observation['limitations'] as $text)$p.='<li>'.self::h($text).'</li>';$p.='</ul>';}
            $p.='<p>Neem uitsluitend gecontroleerde bevindingen over in het bestaande bouwdeel- en gebrekformulier. Conditie, hoeveelheden, ramingen en planjaren blijven afzonderlijke inspecteursbeslissingen.</p>';
            $h.=self::panel('AI-voorstel ter beoordeling',$p);
        }
        $edit=(string)($c['edit']??'');
        $posted=$c['submitted']['action']??'';
        $mode=match($posted){'save_defect'=>'defect','save_measure'=>'measure',default=>''};
        if($mode===''&&preg_match('/^(defect|measure|new-defect|new-measure|new-measure-for-defect):(.+)$/D',$edit,$match)){
            $mode=$match[1];$id=$match[2];
            $type=match($mode){'defect','new-measure-for-defect'=>'defects','measure'=>'measures',default=>'elements'};
            $row=null;foreach($c['dossier'][$type] as $item)if((string)$item['id']===$id){$row=$item;break;}
            if($row===null)return $h.self::panel('Registratie niet gevonden','<p class="mjop-note">Selecteer opnieuw een regel in de matrix.</p>');
            $c['edit']=in_array($mode,['defect','measure'],true)?$id:'';
            if(str_starts_with($mode,'new-'))$c['matrix_defaults']=$mode==='new-measure-for-defect'?['element_id'=>$row['element_id'],'defect_id'=>$row['id']]:['element_id'=>$row['id']];
            if(in_array($mode,['new-measure','new-measure-for-defect'],true) && is_array($c['advice_draft_fields']??null)){
                $c['matrix_defaults']=array_replace($c['matrix_defaults'],$c['advice_draft_fields']);
                $h.='<p class="mjop-note" role="status">Conceptadvies overgenomen. Controleer en vul ontbrekende waarden in; er is niets opgeslagen. Een verstreken adviesjaar blijft in de toelichting staan en moet bewust worden ingepland.</p>';
            }
        }
        if($mode!==''){
            $h.='<p><a href="'.self::h(self::url($c,['tab'=>'inspection'])).'">Terug naar bouwdeelregistratie</a>';
            if($mode==='new-defect'||$mode==='new-measure'||$mode==='new-measure-for-defect'){
                $targetTab=$mode==='new-defect'?'defects':'measures';
                $params=['tab'=>$targetTab,'reference_element'=>$c['matrix_defaults']['element_id']];
                if($mode==='new-measure-for-defect')$params['reference_defect']=$c['matrix_defaults']['defect_id'];
                $h.=' · <a href="'.self::h(self::url($c,$params)).'">Kies uit de bronbibliotheek</a>';
            }
            $h.='</p>';
            return $h.(in_array($mode,['defect','new-defect'],true)?self::defects($c,true):self::measures($c,true));
        }
        $e=array_replace($c['reference_defaults']??[],self::current($c,'elements'));$f=self::form($c,'save_element',$e['id']??'').'<fieldset class="mjop-inspection-group"><legend>Bouwdeel en locatie</legend><div class="mjop-form-grid">';
        $f.='<label class="mjop-field mjop-field-wide"><span>Koppel bestaand bouwdeel uit gebouwendossier</span><select name="entity[source_element_id]" data-mjop-source><option value="">Zelf registreren binnen dit gebouw</option>';
        foreach($c['source_elements']??[] as $source)$f.='<option value="'.(int)$source['id'].'"'.((string)($e['source_element_id']??'')===(string)$source['id']?' selected':'').' data-name="'.self::h($source['description']??$source['name']??'').'" data-code="'.self::h($source['element_code']??$source['code']??'').'" data-quantity="'.self::h($source['quantity']??'').'" data-unit="'.self::h($source['unit']??'').'" data-classification="'.self::h($source['classification_code']??'').'">'.self::h(($source['element_code']??'').' · '.($source['description']??$source['name']??'Bouwdeel')).'</option>';$f.='</select></label>';
        $zoneOptions=[''=>'Geen gebouwzone gekoppeld'];foreach($c['zones']??[] as $z)$zoneOptions[$z['id']]=$z['zone_name']??$z['name']??$z['title']??$z['zone_code']??('Zone '.$z['id']);
        $f.=self::input('Bouwdeelcode','code',$e['code']??'','text','required maxlength="100"').self::input('Bouwdeelomschrijving','name',$e['name']??'','text','required maxlength="255"').self::input('Classificatiecode (bijv. NL-SfB)','classification',$e['classification']??'','text','maxlength="60"').self::input('Discipline','discipline',$e['discipline']??'Bouwkundig','text','required maxlength="120"').self::select('Gebouwzone','zone_id',$zoneOptions,$e['zone_id']??'').self::input('Locatie / zonebenaming','zone',$e['zone']??'','text','maxlength="180"').'</div></fieldset><fieldset class="mjop-inspection-group"><legend>Hoeveelheid en waarde</legend><div class="mjop-form-grid">'.self::input('Hoeveelheid','quantity',$e['quantity']??1,'number','required min="0" step="0.0001"').self::input('Eenheid','unit',$e['unit']??'st','text','required maxlength="30"').self::input('Vervangingswaarde (€)','replacement_cost_euros',self::amount($e,'replacement_cost_cents',0),'number','required min="0" step="any"').'</div></fieldset><fieldset class="mjop-inspection-group"><legend>Inspectie en conditie</legend><div class="mjop-form-grid">'.self::select('Inspectiedekking','inspection_coverage',['not_inspected'=>'Niet geïnspecteerd','partial'=>'Gedeeltelijk geïnspecteerd','inspected'=>'Geïnspecteerd'],$e['inspection_coverage']??'not_inspected').self::select('Door inspecteur bepaalde conditie','condition_score',[''=>'Nog niet beoordeeld',1=>'1 · Uitstekend',2=>'2 · Goed',3=>'3 · Redelijk',4=>'4 · Matig',5=>'5 · Slecht',6=>'6 · Zeer slecht'],$e['condition_score']??'').self::input('Inspectiedatum','inspection_date',$e['inspection_date']??'','date').self::input('Inspecteur / beoordelaar','inspector',$e['inspector']??'','text','maxlength="180"').self::input('Norm- en beoordelingsbron','norm_reference',$e['norm_reference']??'','text','maxlength="500"').self::textarea('Opmerkingen en beperkingen','remarks',$e['remarks']??'').'</div>'.self::check('Conditie door inspecteur gecontroleerd en bevestigd','condition_verified',(bool)($e['condition_verified']??false)).'<p class="mjop-note">Bevestiging vraagt een volledige inspectie, inspectiedatum, inspecteur en bron. Niet geïnspecteerde bouwdelen krijgen geen conditiescore.</p></fieldset>'.self::submit(($e['id']??'')===''?'Bouwdeel toevoegen':'Bouwdeel bijwerken','defects');
        return '<section class="mjop-panel" id="mjop-editor"><h2>'.(($e['id']??'')===''?'Bouwdeel toevoegen':'Bouwdeel bewerken').'</h2>'.$f.'</section>'.$h;
    }

    private static function defects(array $c,bool $editorOnly=false):string
    {
        $map=array_column($c['dossier']['elements'],'name','id');$rows=[];foreach($c['dossier']['defects'] as $r)$rows[]=[$map[$r['element_id']]??$r['element_id'],$r['description'],$r['severity'].' / '.$r['intensity'],OfficeMaintenanceReport::num($r['extent_percent'],2).'% · klasse '.($r['extent_class']??'—'),OfficeMaintenanceReport::riskLabel($r['risk']),$r['latest_year']??'—',$r['id']];$h=$editorOnly?'':'<details class="mjop-editor"><summary>Volledig gebrekenregister beheren</summary>'.self::panel('Gebrekenregister',self::itemTable($c,['Bouwdeel','Gebrek','Ernst / intensiteit','Omvang','Risico','Uiterlijk'],$rows,'defects'),'Ernst, intensiteit en omvang beschrijven het gebrek. Het afzonderlijke risico bepaalt mede hoe snel een maatregel nodig is.').'</details>';if(!$c['can_manage'])return $h;if($map===[])return $h.'<p class="mjop-note">Voeg eerst een bouwdeel toe onder Inspectie.</p>';
        $e=array_replace($c['reference_defaults']??[],$c['matrix_defaults']??[],self::current($c,'defects'));$photos=[''=>'Geen foto gekoppeld'];foreach($c['photos']??[] as $photo)$photos[$photo['id']]=$photo['title']??$photo['filename']??('Gebouwfoto '.$photo['id']);if(!empty($e['photo_document_id'])&&!isset($photos[$e['photo_document_id']]))$photos[$e['photo_document_id']]='Eerder gekoppelde gebouwfoto';$f=self::form($c,'save_defect',$e['id']??'').'<fieldset class="mjop-inspection-group"><legend>Bouwdeel en gebrek</legend><div class="mjop-form-grid">'.self::select('Bouwdeel','element_id',self::options($c['dossier']['elements']),$e['element_id']??'','required').self::input('Gebrek- / catalogusreferentie','code',$e['code']??'','text','maxlength="100"').self::textarea('Omschrijving van het gebrek','description',$e['description']??'').'</div></fieldset><fieldset class="mjop-inspection-group"><legend>Ernst, intensiteit en omvang</legend><div class="mjop-form-grid">'.self::select('Ernst','severity',[''=>'Beoordelen','gering'=>'Gering','serieus'=>'Serieus','ernstig'=>'Ernstig'],$e['severity']??'gering','required').self::select('Intensiteit','intensity',[''=>'Beoordelen','begin'=>'Beginstadium','gevorderd'=>'Gevorderd stadium','eind'=>'Eindstadium'],$e['intensity']??'begin','required').self::input('Omvang binnen dit bouwdeel (%)','extent_percent',$e['extent_percent']??0,'number','required min="0" max="100" step="0.01"').self::input('Gebrekkige hoeveelheid (optioneel)','observed_quantity',$e['observed_quantity']??'','number','min="0" step="0.0001"').self::input('Referentiehoeveelheid van hetzelfde bouwdeel','reference_quantity',$e['reference_quantity']??'','number','min="0.000001" step="0.0001"').self::select('Omvangklasse volgens bron','extent_class',[''=>'Nog niet vastgelegd',1=>'Klasse 1',2=>'Klasse 2',3=>'Klasse 3',4=>'Klasse 4',5=>'Klasse 5'],$e['extent_class']??'').'</div></fieldset><fieldset class="mjop-inspection-group"><legend>Risico en uitvoeringsjaar</legend><div class="mjop-form-grid">'.self::select('Risico bij uitstel','risk',[''=>'Beoordelen','low'=>'Laag','medium'=>'Middel','high'=>'Hoog','critical'=>'Kritiek'],$e['risk']??'low','required').self::input('Technisch uiterste uitvoeringsjaar','latest_year',$e['latest_year']??'','number','min="1900" max="2260"').'</div></fieldset><fieldset class="mjop-inspection-group"><legend>Foto en onderbouwing</legend><div class="mjop-form-grid">'.self::select('Foto uit het gebouwendossier','photo_document_id',$photos,$e['photo_document_id']??'').self::input('Bijschrift bij de foto','photo_caption',$e['photo_caption']??'','text','maxlength="500"').self::textarea('Onderbouwing, meetwijze en vervolgschade','notes',$e['notes']??'').'</div></fieldset>'.OfficeMaintenancePolicyView::assessmentFields($c['dossier'],$e).self::submit(($e['id']??'')===''?'Gebrek toevoegen':'Gebrek bijwerken','measures');return $h.'<section class="mjop-panel" id="mjop-editor"><h2>'.(($e['id']??'')===''?'Gebrek toevoegen':'Gebrek bewerken').'</h2>'.$f.'</section>';
    }

    private static function measures(array $c,bool $editorOnly=false):string
    {
        $d=$c['dossier'];$map=array_column($d['elements'],'name','id');$rows=[];foreach($d['measures'] as $r)$rows[]=[$map[$r['element_id']]??$r['element_id'],$r['description'],$r['quantity'].' '.$r['unit'],self::money($r['unit_cost_cents'],$c),$r['first_year'],($r['cycle_years']??0)>0?'Iedere '.$r['cycle_years'].' jaar':'Eenmalig',($r['mandatory']??false)?'Verplicht':'Vrij planbaar',$r['id']];$h=$editorOnly?'':'<details class="mjop-editor"><summary>Volledig maatregelenregister beheren</summary>'.self::panel('Onderhoudsmaatregelen',self::itemTable($c,['Bouwdeel','Maatregel','Hoeveelheid','Eenheidsprijs','Eerste jaar','Cyclus','Randvoorwaarde'],$rows,'measures'),'Kosten op prijspeil, technische uiterste jaren en cycli vormen de basis voor alle scenario’s.').'</details>';if(!$c['can_manage'])return $h;if($map===[])return $h.'<p class="mjop-note">Voeg eerst een bouwdeel toe onder Inspectie.</p>';
        $e=array_replace($c['reference_defaults']??[],$c['matrix_defaults']??[],self::current($c,'measures'));$f=self::form($c,'save_measure',$e['id']??'').'<div class="mjop-form-grid">'.self::select('Bouwdeel','element_id',self::options($d['elements']),$e['element_id']??'','required').self::select('Gekoppeld gebrek','defect_id',self::options($d['defects'],'description','Geen gebrek: preventief / verbetering'),$e['defect_id']??'').self::textarea('Maatregelomschrijving','description',$e['description']??'').self::select('Soort maatregel','kind',[''=>'Kies maatregelsoort','herstel'=>'Herstel','vervanging'=>'Vervanging','preventief'=>'Preventief onderhoud','verbetering'=>'Verbetering'],$e['kind']??'herstel','required').self::input('Hoeveelheid','quantity',$e['quantity']??1,'number','required min="0" step="0.0001"').self::input('Eenheid','unit',$e['unit']??'st','text','required maxlength="30"').self::input('Eenheidsraming exclusief btw (€)','unit_cost_euros',self::amount($e,'unit_cost_cents',0),'number','required min="0" step="any"').self::input('Btw-tarief (%)','vat_percent',self::amount($e,'vat_bps',2100),'number','required min="0" max="100" step="0.01"').self::input('Eerste uitvoeringsjaar','first_year',$e['first_year']??$d['settings']['start_year'],'number','required min="1900" max="2260"').self::input('Cyclus in jaren (0 = eenmalig)','cycle_years',$e['cycle_years']??0,'number','required min="0" max="100"').self::input('Technisch uiterlijk jaar','latest_year',$e['latest_year']??'','number','min="1900" max="2260"').self::select('Verdeelsleutel','allocation_key_id',self::options($d['allocation_keys'],'name','Nog niet toegerekend'),$e['allocation_key_id']??'').self::input('Ramingsbron / kengetal / prijspeil','source',$e['source']??'','text','maxlength="500"').self::textarea('Toelichting en afbakening','notes',$e['notes']??'').'</div>'.self::check('Verplichte maatregel: niet uitschakelen of later plannen','mandatory',(bool)($e['mandatory']??false)).self::submit(($e['id']??'')===''?'Maatregel toevoegen':'Maatregel bijwerken');return $h.'<section class="mjop-panel" id="mjop-editor"><h2>'.(($e['id']??'')===''?'Maatregel toevoegen':'Maatregel bewerken').'</h2>'.$f.'</section>';
    }

    private static function optimizationWorkspace(array $c):string
    {
        $d=$c['dossier'];$plan=$c['plan'];$rounding=(int)$d['settings']['estimate_rounding_euros'];$rows=[];$forms='';
        foreach($d['measures'] as $m){
            $p=OfficeMaintenanceScheduleAdvice::proposal($d,$m);$record=$m['year_advice']??null;
            $rows[]=[$m['description'],$m['first_year'],$p['advised_year']??'—',$p['latest_year']??$m['latest_year']??'—',
                $record===null?($p===null?'Nog geen complete beleids-/inspectiegrondslag':'Concept'): (OfficeMaintenanceScheduleAdvice::current($d,$m)?'Vastgelegd':'Herbeoordeling nodig'),
                $p['explanation']??'Handmatig technisch advies blijft leidend.'];
            if($p!==null&&$c['can_manage']){
                $forms.='<details class="mjop-editor"><summary>'.self::h($m['description']).' – advies '.$p['advised_year'].'</summary><p>'.self::h($p['explanation']).'</p>'.self::form($c,'save_year_advice')
                    .'<input type="hidden" name="entity[measure_id]" value="'.self::h($m['id']).'"><input type="hidden" name="entity[source_hash]" value="'.self::h($p['source_hash']).'">'
                    .self::input('Technisch adviesjaar vastleggen','accepted_year',$p['advised_year'],'number','min="1900" max="2260" required')
                    .self::textarea('Motivatie bij afwijking','reason','').self::submit('Technisch planjaar bevestigen').'</details>';
            }
        }
        $h=self::panel('Onderbouwde technische planjaren',OfficeMaintenanceReport::table(['Maatregel','Huidig basisjaar','Beleidsadvies','Uiterlijk','Status','Onderbouwing'],$rows).$forms,
            'Het advies is een voorstel uit vooraf vastgelegde beleidstermijnen, bevestigde conditie en actuele RI/PRI. De inspecteur bevestigt het jaar. De technische basis blijft bij optimalisatie ongewijzigd.');
        $o=$plan['scenario']['optimization']??null;
        if($o!==null){
            $active=$plan['optimization_active']??false;
            $detail=[];$names=array_column($d['measures'],'description','id');
            foreach($o['members'] as $m)$detail[]=[$names[$m['measure_id']]??$m['measure_id'],$m['basis_year'],$o['year'],OfficeMaintenanceReport::money($m['scaffold_cents']+$m['site_cents'],1),OfficeMaintenanceReport::money($m['combined_scaffold_cents']+$m['combined_site_cents'],1),OfficeMaintenanceReport::money($m['saving_cents'],1)];
            $base=array_sum(array_column($o['members'],'base_cents'));$saving=$o['saving_cents'];
            $costText=$active?'<p>Afzonderlijke uitvoeringsramingen: '.self::h(OfficeMaintenanceReport::money($base,1)).' · gecombineerd: '.self::h(OfficeMaintenanceReport::money($base-$saving,1)).' · '.self::h(OfficeMaintenanceReport::num(100*$saving/$base,1)).'% directe besparing vóór factoren, index en btw.</p>':'';
            if($active&&self::scope($c)===[]){foreach($c['comparison'] as $comparison)if($comparison['id']==='basis'){$costText.='<p>Verschil volledige planhorizon ten opzichte van technische basis: '.self::h(OfficeMaintenanceReport::money($comparison['summary']['total_cents']-$plan['summary']['total_cents'],1)).'. Inclusief jaarverschuiving, herhalingen, index en gekozen btw.</p>';break;}}
            $h.=self::panel('Clusterbesluit',$costText.OfficeMaintenanceReport::table(['Maatregel','Basisjaar','Clusterjaar','Afzonderlijk gedeeld','Gecombineerd gedeeld','Direct voordeel'],$detail).'<p>'.self::h($o['reason']).'</p><p>'.self::h($o['cycle_reason']).'</p><p>Bron: '.self::h($o['source']).' · prijspeil '.$o['price_year'].'</p><p><strong>'.($active?'Directe uitvoeringsbesparing vóór factoren, index en btw: '.self::h(OfficeMaintenanceReport::money($o['saving_cents'],1)):'Niet actief – bron gewijzigd').'</strong></p><p class="mjop-note">Een clusterbedrag betreft het gehele gebouwcluster, niet een gefilterde periode of kostendrager. Vergelijk ook de scenariojaarlasten en herhalingen.</p>');
        }
        if(!$c['can_manage']||count($d['measures'])<2)return $h;
        $candidates=OfficeMaintenanceOptimization::candidates($d);$seed=null;$candidateRows='';
        foreach($candidates as $candidate){
            if($candidate['id']===($c['cluster_candidate']??''))$seed=$candidate;
            $candidateRows.='<article class="mjop-part-defect"><h3>'.self::h($candidate['zone'].' · '.$candidate['year']).'</h3><p>'.self::h(implode(' · ',array_map(static fn($m)=>$m['description'].' ('.$m['year'].')',$candidate['members']))).'</p><a href="'.self::h(self::url($c,['tab'=>'planning','cluster_candidate'=>$candidate['id']])).'#mjop-cluster-form">Gezamenlijke kosten onderzoeken</a></article>';
        }
        if($candidateRows!=='')$h.=self::panel('Automatisch gevonden combinatiekansen',$candidateRows,'Voorstel: bekende uitvoeringszone, bevestigde conditie, ramingsbron en basisjaren maximaal twee jaar uit elkaar. Vervroeg naar het vroegste basisjaar. Geen geschatte besparing zonder kosteninvoer.');
        $options=self::options($d['measures'],'description','Geen maatregel');
        $f=self::form($c,'save_optimization').'<div class="mjop-form-grid">'.self::input('Naam clusterscenario','name',$seed===null?'':$seed['zone'].' · '.$seed['year'],'text','required maxlength="150"').self::input('Gezamenlijk uitvoeringsjaar','year',$seed['year']??$d['settings']['start_year'],'number','required min="1900" max="2260"').self::input('Ramingsbron gedeelde kosten','source','','text','required maxlength="500"').'</div>';
        $f.='<p class="mjop-note">Selecteer 2–6 maatregelen uit dezelfde uitvoeringszone. Vul uitsluitend de steiger- en bouwplaatskosten in die aantoonbaar al in de bestaande afzonderlijke ramingen zitten. Geef per regel nul op wanneer een kostenpost niet geldt. Besparing wordt alleen bij de eerste gecombineerde uitvoering verwerkt.</p><div class="mjop-table-wrap"><table class="mjop-table"><thead><tr><th>Maatregel</th><th>Afzonderlijke steigerkosten (€)</th><th>Afzonderlijke bouwplaatskosten (€)</th></tr></thead><tbody>';
        for($i=0;$i<6;$i++){
            $pre='entity[members]['.$i.']';$f.='<tr><td><select aria-label="Maatregel '.($i+1).'" name="'.$pre.'[measure_id]">';foreach($options as $id=>$label)$f.='<option value="'.self::h($id).'"'.($id===($seed['measure_ids'][$i]??'')?' selected':'').'>'.self::h($label).'</option>';
            $f.='</select></td><td><input aria-label="Afzonderlijke steigerkosten '.($i+1).'" type="number" min="0" step="0.01" name="'.$pre.'[scaffold_euros]" value="0"></td><td><input aria-label="Afzonderlijke bouwplaatskosten '.($i+1).'" type="number" min="0" step="0.01" name="'.$pre.'[site_euros]" value="0"></td></tr>';
        }
        $f.='</tbody></table></div><div class="mjop-form-grid">'.self::input('Gecombineerde steigerkosten (€)','combined_scaffold_euros','','number','required min="0" step="0.01"').self::input('Gecombineerde bouwplaatskosten (€)','combined_site_euros','','number','required min="0" step="0.01"').self::textarea('Motivatie, bereikbaarheid en technisch verantwoord verschuiven','reason','').self::textarea('Gevolgen voor restlevensduur en toekomstige onderhoudscycli','cycle_reason','').'</div>'.self::submit('Bevestig afzonderlijk optimalisatiescenario');
        return $h.'<div id="mjop-cluster-form">'.self::panel('Maatregelen clusteren',$f,'Het technisch basisscenario wordt niet aangepast. Kritieke of achterstallige maatregelen worden geweigerd. De huidige versie maakt één cluster per alternatief scenario.').'</div>';
    }

    private static function planning(array $c):string
    {
        $p=$c['plan'];
        $matrix=OfficeMaintenanceYearMatrix::forPlan($c['dossier'],$p,$c['building']);
        $f='<form class="mjop-form" method="get" action="/office-test/onderhoud"><input type="hidden" name="building_id" value="'.(int)$c['building']['id'].'"><input type="hidden" name="tab" value="planning"><input type="hidden" name="scenario_id" value="'.self::h($c['scenario_id']??'basis').'">'.self::hiddenScope($c,['year','year_from','year_to']).self::periodFields((int)$c['dossier']['settings']['start_year'],(int)$c['dossier']['settings']['start_year']+(int)$c['dossier']['settings']['horizon']-1,self::scope($c),self::url($c,['tab'=>'overview']).'#mjop-plan-settings').'<div class="mjop-form-actions"><button class="mjop-button" type="submit">Periode toepassen</button><span>De selectie verandert het opgeslagen onderhoudsplan niet.</span></div></form>';
        $h=self::panel('Tijdlijn instellen',$f).OfficeMaintenanceReport::warnings($p['warnings']??[]);
        $h.=OfficeMaintenancePlanningBoard::render($matrix,$c);
        $h.='<details class="mjop-editor"'.(!empty($c['cluster_candidate'])||isset($p['scenario']['optimization'])?' open':'').'><summary>Technisch planjaaradvies en optimalisatie</summary>'.self::optimizationWorkspace($c).'</details>';
        $h.=self::panel('Jaarplanning',OfficeMaintenanceReport::costChart($p['years'],'Onderhoudsraming per jaar',(int)($c['dossier']['settings']['estimate_rounding_euros']??100)));
        $rows=[];
        foreach($p['years'] as $r)$rows[]=[$r['year'],self::money($r['base_cents'],$c),self::money($r['indexed_cents'],$c),self::money($r['vat_cents'],$c),self::money($r['total_cents'],$c),self::money($r['budget_excess_cents'],$c)];
        $h.=self::panel('Kosten per planjaar',OfficeMaintenanceReport::table(['Jaar','Prijspeil','Geïndexeerd excl. btw','Btw','Totale kosten','Boven scenariobudget'],$rows));
        $map=array_column($c['dossier']['elements'],'name','id');$rows=[];
        foreach($p['occurrences'] as $r)$rows[]=[$r['year'],$map[$r['element_id']]??$r['element_id'],$r['description'],$r['kind'],self::money($r['total_cents'],$c)];
        return $h.self::panel('Werkzaamheden per jaar',OfficeMaintenanceReport::table(['Jaar','Bouwdeel','Maatregel','Soort','Kosten'],$rows));
    }

    private static function scenarios(array $c):string
    {
        $rows=[];foreach($c['comparison']??[] as $r)$rows[]=[$r['name'],self::money($r['summary']['total_cents'],$c),self::money($r['summary']['average_annual_cents'],$c),($r['summary']['peak_year']??'—').' · '.self::money($r['summary']['peak_cents'],$c),OfficeMaintenanceReport::contribution($r['summary']['required_annual_contribution_cents'],(int)($c['dossier']['settings']['estimate_rounding_euros']??100)),count($r['warnings']??[]),$r['id']];$h=self::panel('Scenario’s vergelijken',self::itemTable($c,['Scenario','Totale kosten','Gemiddeld / jaar','Kostenpiek','Vaste jaarstorting','Signalen'],$rows,'scenarios'),'Vergelijk timing, maatregelkeuzes en financiële gevolgen op dezelfde inspectiegegevens. Kritieke gebreken, verplichte maatregelen en technische uiterste jaren blijven leidend.');if(OfficeMaintenanceDmjop::isDmjop($c['dossier'])){
            $energyRows=[];foreach($c['comparison']??[] as $r){$p=$r['dmjop']['energy']??null;$energyRows[]=[$r['name'],$p!==null&&$p['status']==='assessed'?OfficeMaintenanceReport::num($p['saving_percent'],2).' %':'Niet vastgesteld',$p!==null?$p['evidence']['baseline_year'].' / '.$p['evidence']['baseline_source']:'—'];}
            $fundRows=[];foreach($c['comparison']??[] as $r){$t=$r['dmjop']['funding']['totals']??[];$fundRows[]=[$r['name'],($t['assessed_count']??0)>0?self::money($t['gross_cents'],$c):'Niet onderzocht',($t['assessed_count']??0)>0?self::money($t['awarded_cents'],$c):'—',($t['assessed_count']??0)>0?self::money($t['potential_cents']+$t['applied_cents'],$c):'—',($t['assessed_count']??0)>0?self::money($t['net_extra_conditional_cents'],$c):'—'];}
            $h.=self::panel('DMJOP-subsidievergelijking',OfficeMaintenanceReport::table(['Scenario','Onderzochte investeringen','Toegekend','Voorwaardelijk','Voorwaardelijke netto meerinvestering'],$fundRows).'<p><a href="'.self::h(self::url($c,['tab'=>'subsidies'])).'">RVO-regelingen en subsidies</a></p>','Alleen vastgelegde eerste uitvoeringen; vergelijk dezelfde maatregelen en prijs-/btw-basis. Geen fiscaal voordeel afgetrokken.');
            $h.=self::panel('DMJOP-energievergelijking',OfficeMaintenanceReport::table(['Scenario','Energiebesparing','Nulmeting (jaar / bron)'],$energyRows).'<p><a href="'.self::h(self::url($c,['tab'=>'dmjop'])).'">Verduurzaming en afschrijving</a></p>','Vergelijk uitsluitend resultaten met dezelfde nulmeting en energieafbakening.');
        }
        if(!$c['can_manage'])return $h;
        $e=self::current($c,'scenarios');$f=self::form($c,'save_scenario',$e['id']??'').'<input type="hidden" name="expected_override_count" value="'.count($c['dossier']['measures']).'"><div class="mjop-form-grid">'.self::input('Scenarionaam','name',$e['name']??'','text','required maxlength="180"').self::select('Planningsstrategie','mode',['basis'=>'Technische basis','risk'=>'Risicogestuurd vervroegen','balanced'=>'Kosten spreiden','sustainable'=>'Verbeteringsscenario','custom'=>'Eigen scenario'],$e['mode']??'custom').self::input('Jaarbudget (€; 0 = geen grens)','annual_budget_euros',self::amount($e,'annual_budget_cents',0),'number','required min="0" step="any"').self::input('Verschuiving in jaren','year_shift',$e['year_shift']??0,'number','required min="-20" max="20"').self::textarea('Scenariotoelichting','description',$e['description']??'').'</div><p class="mjop-note">Verbetering levert alleen een ander kostenbeeld op als maatregelen of kostenfactoren expliciet veranderen. Er worden geen energiebesparingen verondersteld.</p>';
        $overrides=array_column($e['measure_overrides']??[],null,'measure_id');$f.='<details class="mjop-editor"><summary>Afwijkingen per maatregel</summary><div class="mjop-table-wrap"><table class="mjop-table"><thead><tr><th>Maatregel</th><th>Opnemen</th><th>Uitvoeringsjaar</th><th>Kostenfactor (%)</th></tr></thead><tbody>';
        foreach($c['dossier']['measures'] as $i=>$m){$o=$overrides[$m['id']]??[];$prefix='entity[measure_overrides]['.$i.']';$f.='<tr><td>'.self::h($m['description']).'<input type="hidden" name="'.$prefix.'[measure_id]" value="'.self::h($m['id']).'"></td><td><input type="hidden" name="'.$prefix.'[enabled]" value="0"><label><input type="checkbox" name="'.$prefix.'[enabled]" value="1"'.(($o['enabled']??true)?' checked':'').'> Ja</label></td><td><input aria-label="Uitvoeringsjaar '.self::h($m['description']).'" type="number" min="1900" max="2260" name="'.$prefix.'[year]" value="'.self::h($o['year']??'').'" placeholder="Volg strategie"></td><td><input aria-label="Kostenfactor '.self::h($m['description']).'" type="number" min="0" max="1000" step="0.01" name="'.$prefix.'[cost_factor_percent]" value="'.self::amount($o,'cost_factor_bps',10000).'"></td></tr>';}
        $f.='</tbody></table></div></details>'.self::submit(($e['id']??'')===''?'Scenario toevoegen':'Scenario bijwerken');return $h.'<section class="mjop-panel" id="mjop-editor"><h2>'.(($e['id']??'')===''?'Eigen scenario toevoegen':'Scenario bewerken').'</h2>'.$f.'</section>';
    }

    private static function dmjop(array $c):string
    {
        $d=$c['dossier'];$id=$c['scenario_id']??'basis';
        if(!OfficeMaintenanceDmjop::isDmjop($d))return self::panel('Verduurzaming','<p>Activeer een DMJOP-profiel onder Onderhoudsbeleid.</p>');
        if(self::scope($c)!==[])return self::panel('Verduurzaming','<p>De energie- en investeringsgegevens betreffen het gehele gebouw.</p><a href="'.self::h(self::url($c,['tab'=>'dmjop','scope'=>[]])).'">Volledig gebouw openen</a>');
        $data=$c['plan']['dmjop']??null;
        $h=self::panel('Energieprestatie en afschrijving',OfficeMaintenanceReport::table(['Onderwerp','Vastlegging'],OfficeMaintenanceReport::dmjopRows($data)).OfficeMaintenanceReport::table(['Maatregel','Jaar','Beginboekwaarde','Afschrijving','Eindboekwaarde'],OfficeMaintenanceReport::dmjopAssetRows($data)), 'Een apart, onderbouwd investeringsbeeld. Afschrijving is geen tweede onderhoudsuitgave of reservering. Energiebesparing wordt uitsluitend als percentage gerapporteerd.');
        if($id==='basis')return $h.'<p class="mjop-note">Selecteer bovenaan een alternatief scenario om een verduurzamingsbeoordeling vast te leggen.</p>';
        if(!$c['can_manage'])return $h;
        $e=$d['dmjop_energy'][$id]??[];
        $hidden='<input type="hidden" name="entity[scenario_id]" value="'.self::h($id).'"><input type="hidden" name="entity[source_hash]" value="'.self::h(OfficeMaintenanceDmjop::sourceHash(OfficeMaintenanceInput::validate($d),$id)).'">';
        $f=self::form($c,'save_dmjop_energy').$hidden.'<div class="mjop-form-grid">'
            .self::input('Jaar nulmeting','baseline_year',$e['baseline_year']??'','number','required min="1900" max="2260"')
            .self::input('Jaar gecombineerd energiemodel','model_year',$e['model_year']??'','number','required min="1900" max="2260"')
            .self::input('Jaarverbruik nulmeting (kWh)','baseline_kwh',$e['baseline_kwh']??'','number','required min="1" step="1"')
            .self::input('Jaarverbruik na maatregelen (kWh)','modeled_kwh',$e['modeled_kwh']??'','number','required min="0" step="1"')
            .self::input('Bron nulmeting','baseline_source',$e['baseline_source']??'','text','required maxlength="500"')
            .self::input('Bron gecombineerd model','model_source',$e['model_source']??'','text','required maxlength="500"')
            .self::input('Onzekerheidsmarge (procentpunten)','uncertainty_percent',isset($e['uncertainty_bps'])?self::decimal($e['uncertainty_bps']):'','number','required min="0" max="100" step="0.01"')
            .self::textarea('Gelijke energieafbakening, gebruik en klimaat','boundary',$e['boundary']??'')
            .self::textarea('Rekenmethodiek en uitgangspunten','method',$e['method']??'')
            .self::textarea('Samenhang van maatregelen in gecombineerd model','interaction',$e['interaction']??'').'</div>'
            .self::submit('Energiebeoordeling vastleggen');
        $h.=self::panel('Gecombineerde energiebeoordeling',$f,'Gebruik een onderbouwde berekening voor alle maatregelen samen. Geen optelling van losse percentages of energiebesparing in euro’s.');
        $first=[];foreach($c['plan']['occurrences'] as $row)if(!isset($first[$row['measure_id']]))$first[$row['measure_id']]=$row['year'];
        $opts=[''=>'Kies maatregel'];foreach($d['measures'] as $m)if(isset($first[$m['id']]))$opts[$m['id']]=$m['description'].' · '.$first[$m['id']];
        if(count($opts)===1)return $h;
        $a=self::form($c,'save_dmjop_asset').$hidden.'<div class="mjop-form-grid">'
            .self::select('Investering gekoppeld aan maatregel','measure_id',$opts,'','required')
            .self::select('Afschrijvingsbeleid','method',['straight_line'=>'Lineair, volledig jaar'],'straight_line','required')
            .self::input('Eerste uitvoeringsjaar','start_year','','number','required min="1900" max="2200"')
            .self::input('Afschrijvingsgrondslag (€)','acquisition_euros','','number','required min="0" step="0.01"')
            .self::input('Restwaarde (€)','residual_euros','','number','required min="0" step="0.01"')
            .self::input('Economische levensduur (jaar)','economic_life_years','','number','required min="1" max="100"')
            .self::input('Technische levensduur (jaar)','technical_life_years','','number','required min="1" max="100"')
            .self::textarea('Bron grondslag en opdrachtgeverbeleid','source','').'</div>'.self::submit('Afschrijvingsbeleid vastleggen');
        return $h.self::panel('Investering en afschrijving',$a,'Een registratie per maatregel en scenario. Kies dezelfde maatregel om de registratie te herzien; eerdere revisies blijven bewaard. Geen automatische subsidieaftrek.');
    }

    private static function subsidies(array $c):string
    {
        $d=$c['dossier'];$id=$c['scenario_id']??'basis';
        if(!OfficeMaintenanceDmjop::isDmjop($d))return self::panel('Subsidies','<p>Activeer een DMJOP-profiel onder Onderhoudsbeleid.</p>');
        $catalog=OfficeMaintenanceSubsidies::catalog();$options=[''=>'Kies regeling'];$links='';
        foreach($catalog as $key=>$r){
            $links.='<li><a href="'.self::h($r['url']).'" target="_blank" rel="noopener noreferrer">'.self::h($r['name']).'</a> · '.self::h($r['target']).' · bronpagina gecontroleerd door RVO: '.self::h($r['source_date']).'</li>';
            if($r['type']!=='advice')$options[$key]=$r['name'];
        }
        $h=self::panel('RVO-regelingen','<ul>'.$links.'</ul>','Bronwijzer '.OfficeMaintenanceSubsidies::CATALOG_REVISION.'; controleer de actuele regeling en het aanvraagjaar. SVVE-advies betreft advieskosten buiten de uitvoeringsraming; EIA is geen cashsubsidie.');
        if(self::scope($c)!==[])return $h.self::panel('Investeringsbeeld','<p>Subsidies worden uitsluitend bij het volledige gebouw getoond.</p><a href="'.self::h(self::url($c,['tab'=>'subsidies','scope'=>[]])).'">Volledig gebouw openen</a>');
        $data=$c['plan']['dmjop']['funding']??null;
        $h.=self::panel('Netto investering en meerinvestering',OfficeMaintenanceReport::table(['Onderwerp','Bedrag / status'],OfficeMaintenanceReport::fundingTotals($data)), 'Alleen de geregistreerde eerste uitvoeringen, op uitvoeringsjaarprijs en gekozen btw-basis. Potentieel en aangevraagd blijven voorwaardelijk. Geen verandering van kasstromen, reservering of afschrijving.');
        $h.=self::panel('Subsidiebeoordelingen',OfficeMaintenanceReport::table(['Onderwerp','Vastlegging'],OfficeMaintenanceReport::fundingRows($data)),'Controleer termijnen en cumulatie vóór besluitvorming. Verouderde grondslag telt niet mee.');
        if($id==='basis')return $h.'<p class="mjop-note">Kies een alternatief DMJOP-scenario voor beoordeling.</p>';
        if(!$c['can_manage'])return $h;
        $first=[];foreach($c['plan']['occurrences'] as $row)if(!isset($first[$row['measure_id']]))$first[$row['measure_id']]=$row;
        $measures=[''=>'Kies maatregel'];foreach($d['measures'] as $m)if(isset($first[$m['id']])&&$first[$m['id']]['total_cents']>0)$measures[$m['id']]=$m['description'].' · '.$first[$m['id']]['year'].' · '.self::money($first[$m['id']]['total_cents'],$c);
        if(count($measures)===1)return $h;
        $recordId=$c['edit']??'';$r=$d['dmjop_funding'][$id][$recordId]??[];
        $editLinks='';foreach($d['dmjop_funding'][$id]??[] as $mid=>$record)if(isset($measures[$mid]))$editLinks.='<li><a href="'.self::h(self::url($c,['tab'=>'subsidies','edit'=>$mid])).'#mjop-funding-form">'.self::h($measures[$mid]).' – herzien</a></li>';
        if($editLinks!=='')$h.='<ul>'.$editLinks.'</ul>';
        $v=static fn(string $k)=>isset($r[$k])?self::decimal($r[$k]):'';
        $f=self::form($c,'save_dmjop_funding').'<input type="hidden" name="entity[scenario_id]" value="'.self::h($id).'"><input type="hidden" name="entity[source_hash]" value="'.self::h(OfficeMaintenanceDmjop::sourceHash(OfficeMaintenanceInput::validate($d),$id)).'"><div class="mjop-form-grid">'
            .self::select('Maatregel en eerste uitvoeringsjaar','measure_id',$measures,$recordId,'required')
            .self::select('Regeling','scheme',$options,$r['scheme']??'','required')
            .self::input('Regelingsjaar','rule_year',$r['rule_year']??'','number','required min="1900" max="2260"')
            .self::input('Peildatum broncontrole','reviewed_on',$r['reviewed_on']??'','date','required')
            .self::input('Uiterste aanvraag-/meldingsdatum','deadline',$r['deadline']??'','date','required')
            .self::input('Exacte officiële RVO-bron','source_url',$r['source_url']??'','url','required maxlength="1000"')
            .self::textarea('Bronrevisie, openstelling en beschikbaar budget','source_revision',$r['source_revision']??'')
            .self::textarea('Aanvrager, technische en overige voorwaarden','eligibility',$r['eligibility']??'')
            .self::textarea('Cumulatiecontrole en afbakening kosten','combination',$r['combination']??'')
            .self::textarea('Motivatie planjaar en aanvraagmoment','timing_reason',$r['timing_reason']??'')
            .self::input('Regulier alternatief (€; zelfde scope, prijs en btw)','regular_euros',$v('regular_cents'),'number','required min="0" step="0.01"')
            .self::textarea('Bron regulier alternatief','regular_source',$r['regular_source']??'')
            .self::input('Subsidiabele grondslag (€)','eligible_euros',$v('eligible_cents'),'number','required min="0.01" step="0.01"')
            .self::select('Berekeningswijze','calculation_method',['fixed'=>'Vast bedrag','percentage'=>'Percentage grondslag','unit'=>'Bedrag per eenheid'],$r['calculation_method']??'fixed','required')
            .self::input('Maximum (€) volgens bron / grondslag','cap_euros',$v('cap_cents'),'number','required min="0.01" step="0.01"')
            .self::input('Vast bedrag (€; alleen vast)','fixed_euros',$v('fixed_cents'),'number','min="0.01" step="0.01"')
            .self::input('Percentage (alleen percentage)','rate_percent',$v('rate_bps'),'number','min="0.01" max="100" step="0.01"')
            .self::input('Tarief per eenheid (€; alleen eenheid)','unit_rate_euros',$v('unit_rate_cents'),'number','min="0.01" step="0.01"')
            .self::input('Subsidiabele hoeveelheid (alleen eenheid)','eligible_quantity',$v('eligible_quantity_hundredths'),'number','min="0.01" step="0.01"')
            .self::input('Eenheid (bijv. m²; alleen eenheid)','unit_label',$r['unit_label']??'')
            .self::textarea('Berekeningsbron, hoeveelheid, tarieven en maximum','calculation_source',$r['calculation_source']??'')
            .self::select('Status','status',['potential'=>'Potentieel','applied'=>'Aangevraagd / gemeld','awarded'=>'Toegekend / EIA-verklaring','received'=>'Volledig ontvangen (alleen subsidie)','rejected'=>'Afgewezen / ingetrokken'],$r['status']??'potential')
            .self::input('Toegekend bedrag / verklaarde fiscale aftrek (€)','awarded_euros',$v('awarded_cents')?:'0','number','required min="0" step="0.01"')
            .self::input('Werkelijk ontvangen subsidie (€)','received_euros',$v('received_cents')?:'0','number','required min="0" step="0.01"')
            .self::input('Aanvraag-/meldingsreferentie','application_ref',$r['application_ref']??'')
            .self::input('Beschikking / EIA-verklaring / afwijzing','decision_ref',$r['decision_ref']??'')
            .self::input('Ontvangstbewijs','receipt_ref',$r['receipt_ref']??'').'</div>'
            .self::submit('Subsidiebeoordeling vastleggen');
        return $h.'<section class="mjop-panel" id="mjop-funding-form"><h2>Subsidie en investeringsvergelijking vastleggen</h2><p>Vul een controleerbare berekening in. Per maatregel is één regeling toegestaan; herziening vervangt de actieve beoordeling, niet de historie. Het bedrag bij EIA is de aftrek van fiscale winst, niet de belastingbesparing. De technische planjaren worden niet aangepast.</p>'.$f.'</section>';
    }

    private static function factors(array $c):string
    {
        $d=$c['dossier'];$rows=[];$targets=['plan'=>'Hele onderhoudsplan'];
        foreach($d['measures'] as $m)$targets['measure:'.$m['id']]='Maatregel · '.$m['description'];
        foreach($d['scenarios'] as $scenario)$targets['scenario:'.$scenario['id']]='Scenario · '.$scenario['name'];
        foreach($d['cost_factors']??[] as $factor){$ref=$factor['scope']==='plan'?'plan':$factor['scope'].':'.$factor['target_id'];$adjustment=($factor['factor_bps']-10000)/100;$rows[]=[$factor['name'],$targets[$ref]??$ref,($adjustment>0?'+':'').OfficeMaintenanceReport::num($adjustment,2).' % · × '.OfficeMaintenanceReport::num($factor['factor_bps']/10000,4),$factor['enabled']?'Actief':'Uitgeschakeld',$factor['notes'],$factor['id']];}
        $h=self::panel('Factoren op de raming',self::itemTable($c,['Factor','Toepassing','Opslag / korting','Status','Onderbouwing'],$rows,'cost_factors'),'Basisraming × toepasselijke factoren = aangepaste raming. Factoren worden met elkaar vermenigvuldigd. Indexering en btw volgen daarna één keer per uitvoeringsjaar.');
        $h.=self::panel('Opbouw van de gekozen raming',OfficeMaintenanceReport::table(['Maatregel / ramingsbron','Basisraming','Gecombineerde factor','Na factoren'],OfficeMaintenanceReport::factorBreakdownRows($d,$c['plan'])),'De uitsplitsing volgt het gekozen scenario en rapportniveau. Hoeveelheden en technische uiterste jaren blijven gelijk. Budgetspreiding plant op basis van de aangepaste raming.');
        if(!$c['can_manage'])return $h;
        $e=self::current($c,'cost_factors');$ref=$e['target_ref']??(($e['scope']??'plan')==='plan'?'plan':$e['scope'].':'.($e['target_id']??''));$adjustment=$e['adjustment_percent']??self::decimal(($e['factor_bps']??10000)-10000);
        $f=self::form($c,'save_factor',$e['id']??'').'<div class="mjop-form-grid">'.self::input('Naam factor','name',$e['name']??'','text','required maxlength="150" placeholder="Bijvoorbeeld bereikbaarheid"').self::select('Toepassen op','target_ref',$targets,$ref,'required').self::input('Opslag of korting (%)','adjustment_percent',$adjustment,'number','required min="-99.99" max="900" step="0.01"').self::textarea('Onderbouwing en afbakening','notes',$e['notes']??'').'</div>'.self::check('Factor toepassen','enabled',(bool)($e['enabled']??true)).'<p class="mjop-note">+15% betekent ×1,15; −10% betekent ×0,90. Bijvoorbeeld: €10.000 ×1,15 ×1,10 = een raming van €12.650 vóór indexering en btw. Leg een opslag één keer vast: in een factor of in de eenheidsraming.</p>'.self::submit(($e['id']??'')===''?'Factor toevoegen':'Factor bijwerken');
        return $h.'<section class="mjop-panel" id="mjop-editor"><h2>'.(($e['id']??'')===''?'Factor toevoegen':'Factor bewerken').'</h2>'.$f.'</section>';
    }

    private static function allocation(array $c):string
    {
        $rows=[];foreach($c['dossier']['allocation_keys'] as $r)$rows[]=[$r['name'],count($r['members']),implode(' · ',array_map(static fn(array $m):string=>$m['name'].' ('.$m['weight'].')',$r['members'])),$r['id']];$h=self::panel('Verdeelsleutels',self::itemTable($c,['Verdeelsleutel','Deelnemers','Gewichten'],$rows,'allocation_keys'),'Gebruik breukdelen, vierkante meters of andere positieve gewichten. De verhoudingen worden per maatregel genormaliseerd; de toegerekende bedragen sluiten aan op de raming. De weergave kan afrondingsverschillen tonen.');$rows=[];foreach($c['plan']['allocations']??[] as $r)$rows[]=[$r['key_name'],$r['name'],self::money($r['cents'],$c)];$h.=self::panel('Kosten per kostendrager',OfficeMaintenanceReport::table(['Sleutel','Kostendrager','Kosten gekozen periode'],$rows).'<p class="mjop-note">Nog niet toegerekend: '.self::h(self::money($c['plan']['unallocated_cents']??0,$c)).'</p>');$annual=[];foreach($c['plan']['allocation_years']??[] as $r)$annual[]=[$r['year'],$r['key_name'],$r['name'],self::money($r['cents'],$c)];$h.=self::panel('Jaarplanning per kostendrager',OfficeMaintenanceReport::table(['Jaar','Verdeelsleutel','Kostendrager','Jaarlast'],$annual),'De jaarlast volgt het werkelijk geplande onderhoud en de gekozen gewichten. Dit is een kostenverdeling; het fonds wordt afzonderlijk op gebouwniveau berekend.');if(!$c['can_manage'])return $h;
        $e=self::current($c,'allocation_keys');$members=$e['members']??[];$members[]=['id'=>'','name'=>'','weight'=>''];$f=self::form($c,'save_allocation',$e['id']??'').self::input('Naam verdeelsleutel','name',$e['name']??'','text','required maxlength="180"').'<div class="mjop-table-wrap"><table class="mjop-table"><thead><tr><th>Kostendrager</th><th>Gewicht</th><th></th></tr></thead><tbody data-mjop-members>';
        foreach($members as $i=>$m)$f.=self::memberRow((string)$i,$m);$f.='</tbody></table></div><template data-mjop-member-template>'.self::memberRow('__index__',['id'=>'','name'=>'','weight'=>'']).'</template><button class="mjop-button mjop-button-secondary" type="button" data-mjop-add-member>Kostendrager toevoegen</button>'.self::submit(($e['id']??'')===''?'Verdeelsleutel toevoegen':'Verdeelsleutel bijwerken');return $h.'<section class="mjop-panel" id="mjop-editor"><h2>'.(($e['id']??'')===''?'Verdeelsleutel toevoegen':'Verdeelsleutel bewerken').'</h2>'.$f.'</section>';
    }
    private static function memberRow(string $i,array $m):string{$prefix='entity[members]['.$i.']';return '<tr><td><input type="hidden" name="'.$prefix.'[id]" value="'.self::h($m['id']).'"><input aria-label="Naam kostendrager" name="'.$prefix.'[name]" value="'.self::h($m['name']).'" maxlength="180"></td><td><input aria-label="Gewicht kostendrager" name="'.$prefix.'[weight]" type="number" min="0.000001" step="0.000001" value="'.self::h($m['weight']).'"></td><td><button class="mjop-text-button" type="button" data-mjop-remove-member>Rij verwijderen</button></td></tr>';}

    private static function capitalisation(array $c):string
    {
        $p=$c['plan'];$s=self::settings($c);$h=OfficeMaintenanceReport::summaryCards($p).self::panel('Fondsontwikkeling',OfficeMaintenanceReport::fundChart($p),'Het saldo volgt beginreserve, rente, jaarlijkse storting en onderhoudsuitgaven.');$rows=[];foreach($p['years'] as $r)$rows[]=[$r['year'],self::money($r['opening_balance_cents'],$c),self::money($r['contribution_cents'],$c),self::money($r['interest_cents'],$c),self::money($r['total_cents'],$c),self::money($r['closing_balance_cents'],$c)];$h.=self::panel('Kapitalisatiestaat',OfficeMaintenanceReport::table(['Jaar','Beginreserve','Storting','Rente','Onderhoud','Eindreserve'],$rows));if(!$c['can_manage'])return $h;
        $f=self::form($c,'save_settings').'<div class="mjop-form-grid">'.self::input('Beginreserve (€)','opening_balance_euros',self::amount($s,'opening_balance_cents'),'number','required min="0" step="any"').self::input('Jaarlijkse storting (€)','annual_contribution_euros',self::amount($s,'annual_contribution_cents'),'number','required min="0" step="any"').self::input('Minimumsaldo (€)','minimum_balance_euros',self::amount($s,'minimum_balance_cents'),'number','required min="0" step="any"').self::input('Fondsrente per jaar (%)','interest_percent',self::amount($s,'interest_bps'),'number','required step="0.01"').self::input('Groei jaarstorting (%)','contribution_growth_percent',self::amount($s,'contribution_growth_bps'),'number','required step="0.01"').self::input('Discontovoet (%)','discount_percent',self::amount($s,'discount_bps'),'number','required step="0.01"').'</div><p class="mjop-note">Rente over het openingssaldo; storting en onderhoudsuitgaven aan het einde van het jaar. Contante waarde gebruikt de afzonderlijke discontovoet. Een gemiddeld jaarbedrag kan ontoereikend zijn bij een vroege kostenpiek.</p>';
        foreach($c['dossier']['settings'] as $key=>$value)if(!in_array($key,['opening_balance_cents','annual_contribution_cents','minimum_balance_cents','interest_bps','contribution_growth_bps','discount_bps'],true))$f.='<input type="hidden" name="entity['.self::h($key).']" value="'.self::h(is_bool($value)?(int)$value:$value).'">';return $h.self::panel('Financieringsuitgangspunten',$f.self::submit('Fondsinstellingen opslaan'));
    }

    private static function reportTextEditor(array $c):string
    {
        $editor=$c['report_text_editor']??null;
        if(!$c['can_manage']||!is_array($editor))return '';
        $f='<p class="mjop-note">De automatisch gegenereerde feiten blijven zichtbaar en ongewijzigd. Vul per hoofdstuk eigen toelichting in. Bekijk of download het concept vóór vastlegging. Niet-vastgelegde tekst blijft alleen in dit formulier.</p>';
        $f.='<form class="mjop-form" method="post" action="'.self::h(self::url($c,['tab'=>'reports','edit'=>'report-text'])).'"><input type="hidden" name="csrf_token" value="'.self::h($c['csrf']).'"><input type="hidden" name="revision" value="'.(int)$c['revision'].'"><input type="hidden" name="scenario_id" value="'.self::h($c['scenario_id']).'"><input type="hidden" name="report_text_context" value="'.self::h($editor['context']).'">'.self::hiddenScope($c);
        $ai=($c['report_text_ai_enabled']??false)===true;
        if($ai)$f.='<label class="mjop-check"><input type="checkbox" name="report_text_ai_confirm" value="1"><span>Toestemming: alleen de geselecteerde hoofdstuktekst naar de AI-provider sturen; controleer op persoonsgegevens en vertrouwelijke informatie.</span></label>';
        foreach(OfficeMaintenanceReport::TEXT_CHAPTERS as $key=>$label){
            $f.='<fieldset class="mjop-inspection-group"><legend>'.self::h($label).'</legend><p class="mjop-note">'.self::h($editor['narrative'][$key]).'</p><label class="mjop-field mjop-field-wide"><span>Toelichting inspecteur</span><textarea name="report_text['.self::h($key).']" rows="5" maxlength="3000">'.self::h($editor['chapters'][$key]??'').'</textarea></label>';
            if($ai)$f.='<button class="mjop-button mjop-button-secondary" type="submit" name="action" value="suggest_report_text:'.self::h($key).'">AI-tekstvoorstel</button>';
            $proposal=$editor['proposal']??null;
            if($ai&&is_array($proposal)&&($proposal['chapter']??null)===$key)$f.='<p class="mjop-note"><strong>AI-concept — nog niet overgenomen.</strong> Controleer en kopieer desgewenst naar de toelichting hierboven.</p><label class="mjop-field mjop-field-wide"><span>Voorgestelde formulering</span><textarea rows="5" readonly>'.self::h($proposal['text']).'</textarea></label>';
            $f.='</fieldset>';
        }
        $f.='<label class="mjop-check"><input type="checkbox" name="report_text_reviewed" value="1"><span>De toelichtingen zijn inhoudelijk gecontroleerd en passen bij deze rapportselectie.</span></label><div class="mjop-form-actions"><button class="mjop-button mjop-button-secondary" type="submit" name="action" value="preview_edited_html" formtarget="_blank">Concept bekijken</button><button class="mjop-button mjop-button-secondary" type="submit" name="action" value="preview_edited_pdf" formtarget="_blank">Concept-PDF</button><button class="mjop-button" type="submit" name="action" value="issue_edited_report">Rapport met tekst vastleggen</button></div><input type="hidden" name="form_complete" value="1"></form>';
        return self::panel('Rapporttekstredacteur',$f);
    }

    private static function reports(array $c):string
    {
        if(is_array($c['approval_context']??null)){
            require_once __DIR__.'/OfficeMaintenanceReportApproval.php';
            $a=$c['approval_context'];
            $url=self::url($c,['tab'=>'reports','approval_report'=>$a['report'],'approval_revision'=>$a['revision']]);
            $pdf=self::url($c,['tab'=>'reports','report'=>$a['report'],'format'=>'pdf']);
            return self::panel('Onafhankelijke rapportgoedkeuring',
                '<p><a href="'.self::h(self::url($c,['tab'=>'reports'])).'">Terug naar rapportages</a></p>'
                .OfficeMaintenanceReportApproval::render($a,$url,$pdf,$c['csrf']??''));
        }
        $d=$c['dossier'];$zones=[];$disc=[];foreach($d['elements'] as $e){if(($e['zone']??'')!=='')$zones[$e['zone']]=$e['zone'];if(($e['discipline']??'')!=='')$disc[$e['discipline']]=$e['discipline'];}
        $keys=self::options($d['allocation_keys'],'name','Alle verdeelsleutels');
        $scope=self::scope($c);
        $scopeFields=static function()use($c,$d,$zones,$disc,$keys,$scope):string {
            $h='<div class="mjop-form-grid">';
            foreach(['zone'=>['Zone',[''=>'Alle zones']+$zones],'element_id'=>['Bouwdeel',self::options($d['elements'],'name','Alle bouwdelen')],'discipline'=>['Discipline',[''=>'Alle disciplines']+$disc],'allocation_key_id'=>['Verdeelsleutel',$keys]] as $key=>[$label,$options]) {
                $h.='<label class="mjop-field"><span>'.self::h($label).'</span><select name="scope['.$key.']"'.($key==='allocation_key_id'?' data-mjop-scope-key':'').'>';
                foreach($options as $value=>$name)$h.='<option value="'.self::h($value).'"'.((string)($scope[$key]??'')===(string)$value?' selected':'').'>'.self::h($name).'</option>';
                $h.='</select></label>';
            }
            $h.='<label class="mjop-field"><span>Kostendrager (kies eerst de verdeelsleutel)</span><select name="scope[member_id]" data-mjop-scope-member'.(($scope['allocation_key_id']??'')===''?' disabled':'').'><option value="">Alle kostendragers</option>';
            foreach($d['allocation_keys'] as $key)foreach($key['members'] as $member){$available=($scope['allocation_key_id']??'')===$key['id'];$h.='<option value="'.self::h($member['id']).'" data-allocation-key="'.self::h($key['id']).'"'.(!$available?' hidden disabled':'').($available&&($scope['member_id']??'')===$member['id']?' selected':'').'>'.self::h($member['name']).'</option>';}
            $h.='</select></label></div>'.self::periodFields((int)$d['settings']['start_year'],(int)$d['settings']['start_year']+(int)$d['settings']['horizon']-1,$scope,self::url($c,['tab'=>'overview']).'#mjop-plan-settings');
            return $h;
        };
        $scenarioField='<label class="mjop-field"><span>Scenario</span><select name="scenario_id">';foreach($d['scenarios'] as $s)$scenarioField.='<option value="'.self::h($s['id']).'"'.($s['id']===($c['scenario_id']??'basis')?' selected':'').'>'.self::h($s['name']).'</option>';$scenarioField.='</select></label>';
        // One selection for all report actions. Managers submit POST with CSRF;
        // preview/download actions redirect to the existing read-only GET route.
        // Readers keep the original GET route without any write credentials.
        $manage=(bool)$c['can_manage'];
        $f=$manage
            ? '<form class="mjop-form mjop-report-form" method="post" action="'.self::h(self::url($c,['tab'=>'reports'])).'"><input type="hidden" name="csrf_token" value="'.self::h($c['csrf']).'"><input type="hidden" name="revision" value="'.(int)$c['revision'].'">'
            : '<form class="mjop-form mjop-report-form" method="get" action="/office-test/onderhoud"><input type="hidden" name="building_id" value="'.(int)$c['building']['id'].'"><input type="hidden" name="view" value="report">';
        $f.='<div class="mjop-report-layout"><div class="mjop-report-settings"><h3>Rapportinstellingen</h3>'.$scenarioField.$scopeFields().'</div>';
        $period=OfficeMaintenanceReport::periodInfo($c['plan'],$d['settings']);
        $f.='<aside class="mjop-report-preview" aria-label="Voorbeeld actieve selectie"><h3>Rapportvoorbeeld</h3><div class="mjop-preview-paper"><p class="mjop-preview-brand">CompanyControl · Meerjarenonderhoud</p><h4>'.self::h($c['building']['building_name']).'</h4><p>'.self::h($period['label']).' · '.self::h($c['plan']['scenario']['name']??$c['scenario_id']).'</p>'.OfficeMaintenanceReport::costChart($c['plan']['years'],'Onderhoudsraming per jaar',(int)($d['settings']['estimate_rounding_euros']??100)).'<p>Conditie · Maatregelen · Kostenraming</p><p>Automatisch geschreven inleiding, technische beoordeling, bevindingen, onderhoudsstrategie, financiële samenvatting en vervolgadvies op basis van de gekozen gegevens.</p></div><p class="mjop-muted">Voorbeeld van de laatst geladen selectie. Kies Rapport bekijken voor het actuele rapport met de ingevulde filters.</p></aside></div>';
        $f.='<div class="mjop-form-actions mjop-report-actions">';
        foreach(['html'=>'Rapport bekijken','pdf'=>'PDF downloaden','csv'=>'Planning als CSV'] as $format=>$label){
            $f.='<button type="submit" class="mjop-button'.($format==='html'?'':' mjop-button-secondary').'" name="'.($manage?'action':'format').'" value="'.($manage?'preview_'.$format:$format).'">'.self::h($label).'</button>';
        }
        if($manage)$f.='<button type="submit" class="mjop-button mjop-button-secondary" name="action" value="edit_report_text">Rapportteksten bewerken</button><button type="submit" class="mjop-button mjop-button-secondary" name="action" value="issue_report">Rapportversie vastleggen</button>';
        $f.='</div>';
        if($manage)$f.='<p class="mjop-muted mjop-report-retention">Een vastgelegde versie bewaart de gekozen selectie, bronrevisie, berekeningen en uitgangspunten. Latere dossierwijzigingen veranderen dit rapport niet.</p>';
        $f.='<input type="hidden" name="form_complete" value="1"></form>';
        $h=self::panel('Rapport samenstellen',$f,'Kies één selectie voor bekijken, downloaden of vastleggen. De rapportage bevat conditie, maatregelen, planning, kostenverdeling en financiële uitgangspunten.').self::reportTextEditor($c);
        if ($c['can_manage']) {
            // Twinq is a read-only, explicit export: no guessed objectcode or
            // Hobs IDs, and no silent allocation of measures to a fund.
            $posted = is_array($c['submitted'] ?? null) ? $c['submitted'] : [];
            $selectedDefault = is_string($posted['twinq_fund_default'] ?? null)
                ? $posted['twinq_fund_default'] : '';
            $chosenFunds = is_array($posted['twinq_funds'] ?? null) ? $posted['twinq_funds'] : [];
            $tw = '<form class="mjop-form" method="post" action="'
                .self::h(self::url($c,['tab'=>'reports'])).'">'
                .'<input type="hidden" name="action" value="export_twinq">'
                .'<input type="hidden" name="csrf_token" value="'.self::h($c['csrf']).'">'
                .'<input type="hidden" name="revision" value="'.(int)$c['revision'].'">'
                .'<div class="mjop-form-grid">'
                .'<label class="mjop-field"><span>Twinq-objectcode</span><input type="text" name="twinq_objectcode" '
                .'maxlength="60" pattern="[A-Za-z0-9._-]+" required placeholder="Code uit Twinq" value="'
                .self::h(is_string($posted['twinq_objectcode'] ?? null) ? $posted['twinq_objectcode'] : '')
                .'"></label>'
                .'<label class="mjop-field"><span>Standaard kostenfonds voor maatregelen</span>'
                .'<select name="twinq_fund_default" required><option value="">Kies het fonds</option>';
            foreach (\Brebo\Office\Maintenance\OfficeMaintenanceTwinqExport::FUNDS as $fund) {
                $tw .= '<option value="'.self::h($fund).'"'
                    .($selectedDefault === $fund ? ' selected' : '')
                    .'>'.self::h($fund).'</option>';
            }
            $tw .= '</select></label></div>'
                .'<details class="mjop-editor"><summary>Fonds per maatregel aanpassen (optioneel)</summary>'
                .'<p class="mjop-note">Alleen afwijkingen van het standaardfonds selecteren. Dit wordt '
                .'uitsluitend voor deze download toegepast; het MJOP verandert niet.</p>'
                .'<div class="mjop-form-grid">';
            $byElement = array_column($d['elements'], 'name', 'id');
            foreach ($d['measures'] as $m) {
                $id = (string)$m['id'];
                $choice = is_string($chosenFunds[$id] ?? null) ? $chosenFunds[$id] : '';
                $tw .= '<label class="mjop-field"><span>'
                    .self::h(($byElement[$m['element_id']] ?? 'Bouwdeel').' · '.$m['description'])
                    .'</span><select name="twinq_funds['.self::h($id).']">'
                    .'<option value="">Standaardfonds</option>';
                foreach (\Brebo\Office\Maintenance\OfficeMaintenanceTwinqExport::FUNDS as $fund) {
                    $tw .= '<option value="'.self::h($fund).'"'
                        .($choice === $fund ? ' selected' : '').'>'.self::h($fund).'</option>';
                }
                $tw .= '</select></label>';
            }
            $tw .= '</div></details><div class="mjop-form-actions">'
                .'<button class="mjop-button" type="submit">Twinq XML downloaden</button></div></form>';
            $h .= '<details class="mjop-editor mjop-export-panel"'.(($posted['action']??'')==='export_twinq'?' open':'').'><summary>Exporteren naar Twinq · volledig gebouw</summary>'.self::panel('Twinq XML', $tw,
                'Exporteert alle vastgelegde onderhoudsmaatregelen, ook na de zichtbare planhorizon. '
                .'Startjaren, cycli, hoeveelheden en eenheidsramingen worden overgenomen. '
                .'De totaalprijs wordt inclusief het geregistreerde btw-tarief berekend. '
                .'Scenariofactoren, indexering en fondsverdelingen uit CompanyControl worden niet stilzwijgend '
                .'naar Twinq vertaald. Alleen 9% en 21% btw worden ondersteund. '
                .'Ontbrekende NL-SfB-codes en eenheidsramingen blokkeren de export totdat ze zijn gecontroleerd.').'</details>';
        }
        $reports=$c['reports']??[];$rows=[];foreach($reports as $r){$id=$r['report_id']??$r['id'];$rows[]=[(string)$id,$r['created_at']??$r['generated_at']??'','Revisie '.($r['dossier_revision']??$r['revision']??''),$r['scenario_id']??'',$r['dossier_revision']??$r['revision']??0,$id];}
        $h.='<section class="mjop-panel"><h2>Vastgelegde rapporten</h2><p class="mjop-note">'.(($c['pdf_archive_enabled']??false)?'Nieuwe rapportvastleggingen krijgen ook een bevroren PDF in het gebouwendossier.':'PDF-archivering is nog niet ingeschakeld. De bestaande momentopnamen blijven beschikbaar.').' Vastleggen is geen externe goedkeuring of verzending.</p>';if($rows===[])$h.='<p class="mjop-empty">Nog geen rapportversie vastgelegd.</p>';else{$h.='<div class="mjop-table-wrap"><table class="mjop-table"><thead><tr><th>Referentie</th><th>Datum</th><th>Bron</th><th>Scenario</th><th>Openen</th></tr></thead><tbody>';foreach($rows as $r){$id=array_pop($r);$revision=array_pop($r);$h.='<tr>';foreach($r as $v)$h.='<td>'.self::h($v).'</td>';$h.='<td><a href="'.self::h(self::url($c,['report'=>$id,'format'=>'html'])).'">Bekijken</a> · <a href="'.self::h(self::url($c,['report'=>$id,'format'=>'pdf'])).'">PDF</a>'.(($c['approval_enabled']??false)?' · <a href="'.self::h(self::url($c,['tab'=>'reports','approval_report'=>$id,'approval_revision'=>$revision])).'">Beoordeling</a>':'').'</td></tr>';}$h.='</tbody></table></div>';}$h.='</section>';
        $rows=[];foreach($c['history']??[] as $r)$rows[]=[$r['revision']??'',$r['created_at']??$r['recorded_at']??'',$r['action']??'',$r['actor_operator_id']??$r['actor_id']??$r['operator_id']??$r['created_by_operator_id']??''];return $h.'<details class="mjop-editor"><summary>Wijzigingshistorie</summary>'.OfficeMaintenanceReport::table(['Revisie','Datum','Wijziging','Gebruiker'],$rows).'</details>';
    }
}
