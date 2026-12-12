<?php
declare(strict_types=1);
namespace Brebo\Office\Maintenance;
require_once __DIR__.'/OfficeMaintenancePolicy.php';

require_once dirname(__DIR__).'/Documents/OfficePdfWriter.php';
require_once __DIR__.'/OfficeMaintenanceYearMatrix.php';
require_once __DIR__.'/OfficeMaintenancePhotos.php';

use Brebo\Office\Documents\OfficePdfWriter;

/** Presentation of one immutable calculation snapshot; never recomputes figures. */
final class OfficeMaintenanceReport
{
    public static function h(mixed $value):string {return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    public static function money(mixed $cents,int $rounding=100):string {return $cents===null?'—':'€ '.self::matrixAmount((int)$cents,$rounding);}
    public static function contribution(mixed $cents,int $rounding=100):string {$step=in_array($rounding,[1,100,1000],true)?$rounding:100;return $cents===null?'—':self::money((int)(ceil((float)$cents/(100*$step))*100*$step),$step);}
    public static function percentage(mixed $bps):string {return number_format((float)$bps/100,2,',','.').' %';}
    public static function num(mixed $number,int $decimals=0):string {return number_format((float)$number,$decimals,',','.');}

    public static function periodInfo(array $plan,array $settings=[]):array
    {
        $settings=$plan['settings']??$settings;$visible=array_column($plan['years']??[],'year');$period=$plan['period']??[];$scope=$plan['scope']??[];
        $start=(int)($settings['start_year']??($visible[0]??0));$end=$start+(int)($settings['horizon']??max(1,count($visible)))-1;
        $from=(int)($period['from']??$scope['year_from']??$scope['year']??($visible[0]??$start));$to=(int)($period['to']??$scope['year_to']??$scope['year']??($visible[count($visible)-1]??$end));$count=max(0,$to-$from+1);
        return ['from'=>$from,'to'=>$to,'years'=>$count,'filtered'=>(bool)($period['filtered']??(isset($scope['year'])||isset($scope['year_from'])||isset($scope['year_to']))),'label'=>$from.'–'.$to.' ('.$count.' jaar)','full_label'=>$start.'–'.$end.' ('.max(0,$end-$start+1).' jaar)'];
    }

    public static function scopeLabel(array $scope,array $elements=[],array $labels=[]):string
    {
        $parts=[];
        foreach (['zone'=>'Zone','element_id'=>'Bouwdeel','discipline'=>'Discipline','year'=>'Jaar','allocation_key_id'=>'Verdeelsleutel','member_id'=>'Kostendrager'] as $key=>$label) {
            if (isset($scope[$key]) && (string)$scope[$key]!=='') {$value=(string)($labels[$key]??$scope[$key]);if($key==='element_id')foreach($elements as $e)if((string)$e['id']===$value){$value=trim(($e['code']??'').' · '.($e['name']??$value));break;}$parts[]=$label.': '.$value;}
        }
        if(isset($scope['year_from'],$scope['year_to']))$parts[]='Periode: '.$scope['year_from'].'–'.$scope['year_to'];
        return $parts===[]?'Volledig gebouw':implode(' · ',$parts);
    }

    public static function selectedElements(array $snapshot):array
    {
        $scope=$snapshot['scope']??[];$allowed=isset($snapshot['plan']['selected_element_ids'])?array_fill_keys($snapshot['plan']['selected_element_ids'],true):null;if($allowed===null&&isset($scope['allocation_key_id'])){$allowed=[];foreach($snapshot['dossier']['measures']??[] as $measure)if(($measure['allocation_key_id']??null)===$scope['allocation_key_id'])$allowed[$measure['element_id']]=true;}
        return array_values(array_filter($snapshot['dossier']['elements']??[],static function(array $e)use($scope,$allowed):bool {
            if($allowed!==null&&!isset($allowed[$e['id']]))return false;
            foreach (['zone','discipline'] as $field) if (isset($scope[$field]) && (string)$scope[$field]!=='' && (string)($e[$field]??'')!==(string)$scope[$field]) return false;
            if (isset($scope['element_id']) && (string)$scope['element_id']!=='' && (string)$e['id']!==(string)$scope['element_id']) return false;
            return true;
        }));
    }

    /** Only frozen, hash-checked JPEG bytes are displayed; no original is read here. */
    private static function defectPhoto(array $snapshot,array $defect):?array
    {
        $documentId=$defect['photo_document_id']??null;if($documentId===null)return null;
        foreach($snapshot['photos']??[] as $photo){if(!is_array($photo)||(string)($photo['defect_id']??'')!==(string)$defect['id']||(string)($photo['document_id']??'')!==(string)$documentId)continue;$bytes=OfficeMaintenancePhotos::decode($photo);$caption=(string)($photo['caption']??$defect['photo_caption']??$defect['description']);return ['bytes'=>$bytes,'caption'=>$caption,'width'=>$bytes!==null?(int)$photo['width']:0,'height'=>$bytes!==null?(int)$photo['height']:0,'document_id'=>$documentId,'message'=>$bytes!==null?'':(($photo['status']??'')==='unavailable'?(string)($photo['message']??'De gekoppelde foto kon niet worden opgenomen.'):'De bewaarde afbeelding kon niet worden gecontroleerd en wordt niet weergegeven.')];}
        return ['bytes'=>null,'caption'=>(string)($defect['photo_caption']??$defect['description']),'document_id'=>$documentId,'message'=>'In deze rapportversie is alleen de fotoreferentie bewaard; het beeld is niet ingebed.'];
    }

    private static function defectPhotoHtml(array $snapshot,array $defect):string
    {
        $photo=self::defectPhoto($snapshot,$defect);if($photo===null)return '';
        if($photo['bytes']===null)return '<p class="mjop-photo-unavailable">'.self::h($photo['message']).'</p>';
        return '<figure class="mjop-defect-photo"><img src="data:image/jpeg;base64,'.base64_encode($photo['bytes']).'" width="'.$photo['width'].'" height="'.$photo['height'].'" alt="'.self::h('Gebrekfoto: '.$photo['caption']).'" loading="lazy"><figcaption>'.self::h($photo['caption']).'<small>Gebrek '.self::h(($defect['code']??'')!==''?$defect['code']:$defect['id']).' · gebouwfoto '.self::h($photo['document_id']).' · beeld opgenomen in deze rapportversie</small></figcaption></figure>';
    }

    public static function costChart(array $years,string $label='Onderhoudsraming per jaar',int $rounding=100):string
    {
        $rounding=$rounding;$money=static fn(mixed $value):string=>self::money($value,$rounding);
        if ($years===[]) return '<p class="mjop-empty">Geen planningsjaren beschikbaar.</p>';
        $known=array_values(array_filter($years,static fn(array $row):bool=>($row['total_cents']??null)!==null));
        if($known===[])return '<p class="mjop-empty">Geen onderzochte kosten beschikbaar voor deze periode. Onbekende jaren zijn geen nulraming.</p>';
        $hasUnknown=count($known)!==count($years);$max=max(1,...array_map(static fn(array $y):int=>(int)$y['total_cents'],$known));
        $left=76;$top=22;$width=834;$height=198;$step=$width/count($years);
        $svg='<svg class="mjop-chart" viewBox="0 0 940 270" role="img" aria-label="'.self::h($label).'"><title>'.self::h($label).'</title><desc>Jaarlijkse geïndexeerde onderhoudskosten. Gearceerd of n.o. betekent niet onderzocht, geen nulraming. De bijbehorende tabel bevat alle bedragen.</desc><defs><pattern id="mjop-cost-unknown" width="6" height="6" patternUnits="userSpaceOnUse"><path class="mjop-unknown-hatch" d="M -1 1 L 1 -1 M 0 6 L 6 0 M 5 7 L 7 5"/></pattern></defs>';
        for($i=0;$i<=4;$i++) {$y=$top+$height-$height*$i/4;$svg.='<line class="mjop-gridline" x1="'.$left.'" y1="'.$y.'" x2="910" y2="'.$y.'"/><text class="mjop-chart-label" x="65" y="'.($y+4).'" text-anchor="end">'.self::h(self::compactMoney($max*$i/4)).'</text>';}
        foreach ($years as $i=>$row) {
            $x=$left+$i*$step+$step*.16;$w=max(1,$step*.68);
            if(($row['total_cents']??null)===null){$svg.='<rect class="mjop-unknown-bar" x="'.round($x,2).'" y="'.($top+$height-12).'" width="'.round($w,2).'" height="12"><title>'.(int)$row['year'].': niet onderzocht</title></rect>';if($step>=28)$svg.='<text class="mjop-chart-label" x="'.round($left+($i+.5)*$step,2).'" y="'.($top+$height-20).'" text-anchor="middle">n.o.</text>';}
            else{$value=(int)$row['total_cents'];$h=$height*$value/$max;$svg.='<rect class="mjop-cost-bar" x="'.round($x,2).'" y="'.round($top+$height-$h,2).'" width="'.round($w,2).'" height="'.round($h,2).'"><title>'.(int)$row['year'].': '.self::h($money($value)).'</title></rect>';}
            if($i%max(1,(int)ceil(count($years)/12))===0 || $i===count($years)-1) $svg.='<text class="mjop-chart-label" x="'.round($left+($i+.5)*$step,2).'" y="244" text-anchor="middle">'.(int)$row['year'].'</text>';
        }
        return $svg.'</svg>'.($hasUnknown?'<p class="mjop-chart-caption">Gearceerd / n.o. = niet onderzocht; onbekende jaren zijn geen nulraming.</p>':'');
    }

    public static function fundChart(array $plan):string
    {
        $rounding=(int)($plan['settings']['estimate_rounding_euros']??100);$money=static fn(mixed $value):string=>self::money($value,$rounding);
        if (($plan['fund_scope']??'whole_building')!=='whole_building') return '<p class="mjop-note">Fondsberekening is beschikbaar op gebouwniveau voor de volledige planperiode. Deze selectie toont uitsluitend de geselecteerde kosten; de beginreserve wordt niet opnieuw gestart bij een gekozen vanaf-jaar.</p>';
        $years=$plan['years']??[];
        if($years===[]) return '<p class="mjop-empty">Nog geen fondsontwikkeling beschikbaar.</p>';
        $minimum=(int)($plan['settings']['minimum_balance_cents']??0);
        $values=array_map(static fn(array $r):int=>(int)($r['closing_balance_cents']??0),$years);
        $lo=min(0,...$values);$hi=max(1,$minimum,...$values);$range=$hi-$lo;
        $x=76;$top=22;$w=834;$h=198;
        $fy=static fn(float $v):float=>$top+$h-($v-$lo)/$range*$h;
        $svg='<svg class="mjop-chart" viewBox="0 0 940 270" role="img" aria-label="Reservefonds per jaar"><title>Reservefonds per jaar</title><desc>Saldo na storting, rente en uitgaven. Negatieve saldi betekenen een financieringstekort.</desc>';
        for($i=0;$i<=4;$i++) {$v=$lo+$range*$i/4;$y=$fy($v);$svg.='<line class="mjop-gridline" x1="76" y1="'.round($y,2).'" x2="910" y2="'.round($y,2).'"/><text class="mjop-chart-label" x="65" y="'.round($y+4,2).'" text-anchor="end">'.self::h(self::compactMoney($v)).'</text>';}
        $svg.='<line class="mjop-minimum-line" x1="76" y1="'.round($fy($minimum),2).'" x2="910" y2="'.round($fy($minimum),2).'"/>';
        $points=[];
        foreach($years as $i=>$row){$px=$x+$w*($i+.5)/count($years);$py=$fy((int)($row['closing_balance_cents']??0));$points[]=round($px,2).','.round($py,2);}
        $svg.='<polyline class="mjop-fund-line" points="'.implode(' ',$points).'"/>';
        foreach($years as $i=>$row){$px=$x+$w*($i+.5)/count($years);$v=(int)($row['closing_balance_cents']??0);$py=$fy($v);$svg.='<circle class="'.($v<$minimum?'mjop-shortfall-dot':'mjop-fund-dot').'" cx="'.round($px,2).'" cy="'.round($py,2).'" r="3"><title>'.(int)$row['year'].': '.self::h($money($v)).'</title></circle>';if($i%max(1,(int)ceil(count($years)/12))===0||$i===count($years)-1)$svg.='<text class="mjop-chart-label" x="'.round($px,2).'" y="244" text-anchor="middle">'.(int)$row['year'].'</text>';}
        return $svg.'</svg><p class="mjop-chart-caption"><span class="mjop-legend-fund">Fonds na onderhoud</span><span class="mjop-legend-minimum">Minimumsaldo '.self::h($money($minimum)).'</span></p>';
    }

    public static function conditionChart(array $condition):string
    {
        $labels=[1=>'Uitstekend',2=>'Goed',3=>'Redelijk',4=>'Matig',5=>'Slecht',6=>'Zeer slecht'];
        $counts=$condition['distribution']??[];$max=max(1,(int)($condition['unassessed_count']??0),...array_map('intval',array_values($counts)));
        $svg='<svg class="mjop-condition-chart" viewBox="0 0 620 280" role="img" aria-label="Conditieverdeling 1 tot en met 6 en niet beoordeeld"><title>Conditieverdeling</title><desc>Alleen bevestigde inspecteurscores. Niet beoordeelde bouwdelen zijn afzonderlijk opgenomen; er wordt geen gemiddelde NEN-conditie berekend.</desc>';
        foreach($labels+[7=>'Niet beoordeeld'] as $i=>$label){$n=$i===7?(int)($condition['unassessed_count']??0):(int)($counts[$i]??0);$y=14+($i-1)*37;$svg.='<text class="mjop-chart-label" x="0" y="'.($y+18).'">'.($i<7?$i.' · ':'').self::h($label).'</text><rect class="mjop-condition-'.$i.'" x="155" y="'.$y.'" width="'.round(405*$n/$max,2).'" height="25" rx="4"/><text class="mjop-chart-label" x="575" y="'.($y+18).'">'.$n.'</text>';}
        return $svg.'</svg>';
    }

    public static function summaryCards(array $plan):string
    {
        $rounding=(int)($plan['settings']['estimate_rounding_euros']??100);$money=static fn(mixed $value):string=>self::money($value,$rounding);
        $s=$plan['summary'];$period=self::periodInfo($plan);$cards=[[$period['filtered']?'Kosten gekozen periode':'Totale onderhoudskosten',$money($s['total_cents']),$period['label']],['Gemiddeld per jaar',$money($s['average_annual_cents']),'Uitgaven / '.$period['years'].' geselecteerde planjaren'],['Kostenpiek · '.($s['peak_year']??'—'),$money($s['peak_cents']),'Hoogste jaarlast binnen '.$period['from'].'–'.$period['to']],['Benodigde vaste jaarstorting',self::contribution($s['required_annual_contribution_cents'],$rounding),($plan['fund_scope']??'whole_building')==='whole_building'?'Naar boven afgerond; minimumsaldo op jaarultimo':'Alleen voor het volledige gebouw en plan']];
        $html='<div class="mjop-metrics">';foreach($cards as [$title,$value,$hint])$html.='<article class="mjop-metric"><span>'.self::h($title).'</span><strong>'.self::h($value).'</strong><small>'.self::h($hint).'</small></article>';return $html.'</div>';
    }

    public static function warnings(array $warnings):string
    {
        if($warnings===[])return '';
        $html='<aside class="mjop-alert" role="status"><h3>Aandachtspunten bij deze planning</h3><ul>';foreach(self::displayWarnings($warnings) as $w)$html.='<li>'.self::h($w['message']??'').'</li>';return $html.'</ul></aside>';
    }

    /** Compact annual fund signals for presentation without changing the saved calculation. */
    private static function displayWarnings(array $warnings):array
    {
        $display=[];$groupIndex=null;$years=[];$messages=[];$unknownYear=false;
        foreach($warnings as $warning){
            if(($warning['code']??'')!=='funding_shortfall'){$display[]=$warning;continue;}
            if($groupIndex===null){$groupIndex=count($display);$display[]=$warning;}
            $message=trim((string)($warning['message']??''));if($message!=='')$messages[$message]=true;
            $year=$warning['year']??null;
            if((is_int($year)||(is_string($year)&&preg_match('/^[0-9]{4}$/D',$year)))&&(int)$year>=1000&&(int)$year<=9999)$years[(int)$year]=true;
            else $unknownYear=true;
        }
        if($groupIndex===null)return $warnings;
        $years=array_keys($years);sort($years,SORT_NUMERIC);$ranges=[];$from=null;$to=null;
        foreach($years as $year){
            if($from===null){$from=$to=$year;continue;}
            if($year===$to+1){$to=$year;continue;}
            $ranges[]=$from===$to?(string)$from:$from.'–'.$to;$from=$to=$year;
        }
        if($from!==null)$ranges[]=$from===$to?(string)$from:$from.'–'.$to;
        $message=$messages===[]?'De reserve ligt onder het ingestelde minimum.':implode(' ',array_keys($messages));
        if($ranges!==[])$message.=' Betrokken '.(count($years)===1?'jaar':'jaren').': '.implode(', ',$ranges).'.';
        if($unknownYear)$message.=$ranges===[]?' De betrokken jaren zijn niet vastgelegd.':' Bij een deel van de meldingen is het jaar niet vastgelegd.';
        $display[$groupIndex]['message']=$message;$display[$groupIndex]['years']=$years;unset($display[$groupIndex]['year']);
        return $display;
    }

    public static function table(array $headers,array $rows,string $empty='Nog geen gegevens vastgelegd.'):string
    {
        if($rows===[])return '<p class="mjop-empty">'.self::h($empty).'</p>';
        $h='<div class="mjop-table-wrap"><table class="mjop-table"><thead><tr>';foreach($headers as $v)$h.='<th scope="col">'.self::h($v).'</th>';$h.='</tr></thead><tbody>';foreach($rows as $row){$h.='<tr>';foreach($row as $v)$h.='<td>'.nl2br(self::h($v)).'</td>';$h.='</tr>';}return $h.'</tbody></table></div>';
    }

    public static function factorRows(array $dossier,array $plan):array
    {
        $measures=array_column($dossier['measures']??[],'description','id');$scenarios=array_column($dossier['scenarios']??[],'name','id');$used=[];
        foreach($plan['occurrences']??[] as $occurrence)foreach($occurrence['applied_cost_factors']??[] as $factor)$used[$factor['id']]=true;
        $rows=[];
        foreach($dossier['cost_factors']??[] as $factor){
            $target=match($factor['scope']){'measure'=>'Maatregel: '.($measures[$factor['target_id']]??$factor['target_id']),'scenario'=>'Scenario: '.($scenarios[$factor['target_id']]??$factor['target_id']),default=>'Hele onderhoudsplan'};
            $adjustment=($factor['factor_bps']-10000)/100;
            $rows[]=[$factor['name'],$target,'× '.self::num($factor['factor_bps']/10000,4).' ('.($adjustment>0?'+':'').self::num($adjustment,2).' %)',!$factor['enabled']?'Uitgeschakeld':(isset($used[$factor['id']])?'Toegepast':'Buiten deze selectie'),$factor['notes']];
        }
        return $rows;
    }

    public static function factorBreakdownRows(array $dossier,array $plan):array
    {
        $rounding=(int)($dossier['settings']['estimate_rounding_euros']??100);$measures=array_column($dossier['measures']??[],null,'id');$seen=[];$rows=[];
        foreach($plan['occurrences']??[] as $occurrence){
            $key=$occurrence['measure_id'].'|'.($occurrence['base_before_factors_cents']??null).'|'.$occurrence['base_ex_vat_cents'];if(isset($seen[$key]))continue;$seen[$key]=true;
            $measure=$measures[$occurrence['measure_id']]??[];$source=trim((string)($measure['source']??''));$factor=(float)($occurrence['combined_cost_factor']??($occurrence['cost_factor_bps']??10000)/10000);
            $rows[]=[$occurrence['description']."\nBron: ".($source!==''?$source:'nog vast te leggen'),self::money($occurrence['base_before_factors_cents']??null,$rounding),'× '.self::num($factor,4),self::money($occurrence['base_ex_vat_cents'],$rounding)];
        }
        return $rows;
    }

    private static function policyRows(array $snapshot):array
    {
        $policy=$snapshot['dossier']['maintenance_policy']??null;
        if(!is_array($policy))return [];
        $profile=$policy['profiles'][$policy['active']];$rows=[['Beleidsprofiel',$profile['name'].' · '.strtoupper($profile['plan_type']).' · versie '.substr($policy['active'],0,12)]];
        foreach(OfficeMaintenancePolicy::ASPECTS as $key=>$name){$n=$profile['starts'][$key];$rows[]=[$name,'Hoog '.$n.' · Gemiddeld '.($n+1).' · Laag '.($n+2)];}
        $rows[]=['PRI per RI 1–9',implode(' / ',$profile['pri'])];
        $rows[]=['Grondslag','Opdrachtgeversbeleid. Geen automatische NEN-conditiescore of wijziging van technische termijnen.'];
        return $rows;
    }
    private static function decisionRows(array $snapshot):array
    {
        $d=$snapshot['dossier'];$p=$snapshot['plan'];$included=array_fill_keys(array_column($p['occurrences'],'measure_id'),true);$rows=[];
        foreach($d['measures'] as $m)if(isset($included[$m['id']],$m['year_advice'])){
            $a=$m['year_advice'];
            $rows[]=[$m['description'],'Technisch advies '.$a['advised_year'].'; bevestigd '.$a['accepted_year'].'. '.$a['explanation'].' Bron: '.$a['source'].($a['reason']!==''?' Afwijking: '.$a['reason']:'').(!OfficeMaintenanceScheduleAdvice::current($d,$m)?' HERBEOORDELING NODIG.':'')];
        }
        $o=$p['scenario']['optimization']??null;
        if(is_array($o)&&($p['optimization_active']??false)){
            $names=array_column($d['measures'],'description','id');
            foreach($o['members'] as $m)if(isset($included[$m['measure_id']]))$rows[]=[$names[$m['measure_id']]??'Maatregel','Basis '.$m['basis_year'].' → '.$o['year'].'. '.$o['reason'].' '.$o['cycle_reason'].(($snapshot['scope']??[])===[]?' Gedeelde steiger/bouwplaats afzonderlijk '.self::money($m['scaffold_cents']+$m['site_cents'],1).', gecombineerd '.self::money($m['combined_scaffold_cents']+$m['combined_site_cents'],1).'; besparing vóór factoren/index/btw: '.self::money($m['saving_cents'],1):'')];
        }
        return $rows;
    }
    private static function policyDefectRows(array $d,array $defect):array
    {
        if(!isset($d['maintenance_policy']))return [];
        $a=$defect['policy_assessment']??null;
        if(!is_array($a))return [['RI/PRI','Niet beoordeeld']];
        $rows=[['RI / PRI','Definitief '.($a['ri']??'—').' / '.($a['pri']??'—').' · berekend '.($a['computed_ri']??'—').' / '.($a['computed_pri']??'—')],['Beleidsversie',substr($a['profile_hash'],0,12).($a['profile_hash']!==$d['maintenance_policy']['active']?' · eerdere versie; herbeoordeling nodig':'')]];
        foreach(OfficeMaintenancePolicy::ASPECTS as $key=>$label)$rows[]=[$label,['high'=>'Hoog','medium'=>'Gemiddeld','low'=>'Laag','none'=>'Niet van toepassing'][$a['effects'][$key]]??'Onbekend'];
        if($a['reason']!=='')$rows[]=['Motivatie afwijking',$a['reason']];
        return $rows;
    }
    public static function assumptions(array $snapshot):array
    {
        $s=$snapshot['plan']['settings']??$snapshot['dossier']['settings'];$period=self::periodInfo($snapshot['plan'],$s);
        return array_merge([
            ['Normmethodiek',$s['norm_part1']??'NEN 2767-1+C1:2019'],
            ['Gebrekencatalogusreferentie',$s['norm_part2']??'NEN 2767-2:2025'],
            ['Conditiebepaling','Door inspecteur vastgestelde score, met datum en bron. Geen automatische normberekening.'],
            ['Planningsbeleid','CompanyControl: maatregelen, risico, uiterste uitvoeringsjaar en scenario-instellingen.'],
            ['Selectie',self::scopeLabel($snapshot['scope']??[],$snapshot['dossier']['elements']??[],$snapshot['plan']['scope_labels']??[])],
            ['Kostenbereik',isset($snapshot['scope']['member_id'])?'Toegerekend onderhoudsaandeel van '.($snapshot['plan']['scope_labels']['member_id']??'de gekozen kostendrager').'; fysieke bouwdelen en maatregelen blijven de onderliggende technische context.':'Geplande kosten van de geselecteerde bouwdelen en maatregelen.'],
            ['Gekozen rapportperiode',$period['label'].($period['filtered']?'; kosten en jaargemiddelden hebben uitsluitend betrekking op deze selectie.':'; volledige opgeslagen planperiode.')],
            ['Volledige planhorizon',$period['full_label'].'; de periodekeuze wijzigt het opgeslagen onderhoudsplan niet.'],
            ['Prijspeil',(string)($s['price_year']??'')],
            ['Ramingen en afronding','Indicatieve onderhoudsramingen, afgerond op € '.self::num($s['estimate_rounding_euros']??100).'; kengetallen per m² en eenheid op hele euro’s. Door afronding kunnen zichtbare regels afwijken van de getoonde som. Een weergegeven nul kan door afronding ontstaan.'],
            ['Factoren','Basisraming × scenariofactor × toepasselijke benoemde factoren; vervolgens kostenindex naar uitvoeringsjaar en eenmaal btw. Factoren wijzigen de technische conditie en uiterste jaren niet; budgetspreiding gebruikt de aangepaste raming bij de uitvoeringsplanning.'],
            ['Kostenindex',self::percentage($s['indexation_bps']??0).' per jaar'],
            ['Btw',($s['include_vat']??false)?'Inbegrepen volgens het tarief per maatregel':'Niet inbegrepen'],
            ['Fondsrente',self::percentage($s['interest_bps']??0).' over het openingssaldo'],
            ['Discontovoet',self::percentage($s['discount_bps']??0).' voor contante waarde'],
            ['Storting en uitgaven',($snapshot['plan']['fund_scope']??'whole_building')==='whole_building'?'Beide aan het einde van ieder jaar; rente over het openingssaldo. Geen rente op dezelfde jaarstorting. Geen prognose van liquiditeit binnen het jaar.':'Fondsberekening is beschikbaar op gebouwniveau voor de volledige planperiode. Deze selectie toont uitsluitend onderhoudskosten; gebouwreserves en stortingen worden niet aan een deel toegerekend of opnieuw gestart bij een gekozen vanaf-jaar.'],
            ['Stortingsgroei',self::percentage($s['contribution_growth_bps']??0).' per jaar voor het ingestelde stortingspad'],
            ['Vaste jaarstorting',($snapshot['plan']['fund_scope']??'whole_building')==='whole_building'?'Berekening met een gelijkblijvende storting die het minimumsaldo op ieder jaarultimo waarborgt. De weergegeven benodigde storting is naar boven afgerond.':'Niet van toepassing op dit deelrapport. De volledige kapitalisatiestaat staat in het gebouwrapport.'],
            ['Revisie en vervaardiging','Dossierrevisie '.($snapshot['revision']??0).' · '.($snapshot['generated_at']??'').' · '.($snapshot['generated_by']??'')],
        ],self::policyRows($snapshot));
    }

    /** Compose reproducible Dutch narrative from the exact selected, calculated snapshot.
     * Store the text at issuance; historical reports never acquire new wording on reopen.
     */
    public static function narrative(array $snapshot):array
    {
        $p=$snapshot['plan'];$d=$snapshot['dossier'];$s=$p['summary'];$period=self::periodInfo($p,$d['settings']);
        $rounding=(int)($d['settings']['estimate_rounding_euros']??100);
        $money=static fn(mixed $n):string=>self::money($n,$rounding);
        $elements=self::selectedElements($snapshot);$map=array_column($elements,null,'id');
        $defects=array_values(array_filter($d['defects']??[],static fn(array $x):bool=>isset($map[$x['element_id']])));
        $risk=['critical'=>0,'high'=>0,'medium'=>0,'low'=>0];$urgent=[];$unlinked=0;
        $linked=[];foreach($d['measures']??[] as $m)if(($m['defect_id']??null)!==null&&(!isset($snapshot['scope']['allocation_key_id'])||($m['allocation_key_id']??null)===$snapshot['scope']['allocation_key_id']))$linked[$m['defect_id']]=true;
        foreach($defects as $x){
            if(isset($risk[$x['risk']]))$risk[$x['risk']]++;
            if(!isset($linked[$x['id']]))$unlinked++;
            if(in_array($x['risk'],['critical','high'],true))$urgent[]=$x;
        }
        usort($urgent,static fn(array $a,array $b):int=>[($a['risk']==='critical'?0:1),($a['latest_year']??PHP_INT_MAX),$a['id']]<=>[($b['risk']==='critical'?0:1),($b['latest_year']??PHP_INT_MAX),$b['id']]);
        $confirmed=0;$poor=0;$partial=0;$notInspected=0;
        foreach($elements as $e){
            if(($e['condition_verified']??false)&&($e['condition_score']??null)!==null){$confirmed++;if($e['condition_score']>=4)$poor++;}
            if(($e['inspection_coverage']??'not_inspected')==='partial')$partial++;
            if(($e['inspection_coverage']??'not_inspected')==='not_inspected')$notInspected++;
        }
        $count=count($elements);$occ=$p['occurrences']??[];$measureCount=count(array_unique(array_column($occ,'measure_id')));
        $warnings=array_column($p['warnings']??[],'code');
        $intro='Dit meerjarenonderhoudsplan beschrijft de geregistreerde onderhoudsopgave voor '.($snapshot['building']['building_name']??'het gebouw').', voor de periode '.$period['label'].'. Het gekozen scenario is '.($p['scenario']['name']??'Basis').'. De afbakening is: '.self::scopeLabel($snapshot['scope']??[],$d['elements']??[],$p['scope_labels']??[]).'. Het rapport is gebaseerd op dossierrevisie '.(int)($snapshot['revision']??0).'.';
        $technical=$count===0?'Binnen deze selectie zijn geen bouwdelen geregistreerd. Over de technische staat kan daarom geen uitspraak worden gedaan.':
            'Van de '.$count.' geregistreerde bouwdelen hebben '.$confirmed.' een bevestigde conditie. Bij '.($count-$confirmed).' ontbreekt een bevestigde score; '.$partial.' zijn gedeeltelijk en '.$notInspected.' zijn niet geïnspecteerd. '.$poor.' bouwdelen hebben een bevestigde conditie 4, 5 of 6. Dit is een verdeling van inspecteurscores, geen gemiddelde NEN-conditiescore.';
        $defectText=count($defects)===0?'Er zijn geen gebreken vastgelegd binnen deze bouwdeelselectie. Dit is geen bewijs dat het gebouw gebrekenvrij is.':
            'Binnen de geselecteerde bouwdelen zijn '.count($defects).' gebreken geregistreerd, waarvan '.$risk['critical'].' met kritiek en '.$risk['high'].' met hoog risico. Voor '.$unlinked.' gebreken is binnen de gekozen registratie nog geen maatregel gekoppeld. De volledige gebrekregistratie is opgenomen in de detailstaat.';
        if($urgent!==[]){
            $examples=[];foreach(array_slice($urgent,0,3) as $x)$examples[]=$map[$x['element_id']]['name'].' — '.$x['description'].' ('.self::riskLabel($x['risk']).', uiterlijk '.($x['latest_year']??'niet vastgelegd').')';
            $defectText.=' Prioritaire aandachtspunten: '.implode('; ',$examples).'.';
            if(count($urgent)>3)$defectText.=' De overige hoge en kritieke risico’s staan in de detailstaat.';
        }
        if(isset($d['maintenance_policy'])){
            $active=$d['maintenance_policy']['active'];$complete=0;$older=0;$overridden=0;
            foreach($defects as $x){$a=$x['policy_assessment']??null;if(!is_array($a))continue;if($a['profile_hash']!==$active)$older++;else $complete++;if($a['ri_override']!==null||$a['pri_override']!==null)$overridden++;}
            $defectText.=' RI/PRI: '.$complete.' gebreken met het actieve profiel, '.$older.' met een eerdere beleidsversie en '.(count($defects)-$complete-$older).' zonder beoordeling. '.$overridden.' beoordelingen hebben een gemotiveerde handmatige afwijking. De detailstaat bevat de berekende en definitieve waarden.';
        }
        if($risk['critical']>0)$defectText.=' Kritieke risico’s vragen direct deskundige beoordeling en zo nodig veiligstelling; een planjaar vervangt die beoordeling niet.';
        $planning=$measureCount===0?'In de gekozen periode en het scenario zijn geen uitvoeringsregels opgenomen. Dit betekent niet dat geen onderhoud noodzakelijk is.':
            'De gekozen planning bevat '.$measureCount.' verschillende onderhoudsmaatregelen en '.count($occ).' uitvoeringsmomenten, inclusief eventuele herhalingen. De jaarmatrix toont de concrete uitvoeringsjaren en de detailstaat geeft de werkzaamheden weer.';
        if(in_array('overdue',$warnings,true)||in_array('backlog',$warnings,true))$planning.=' Er zijn signalen van verstreken termijnen of onderhoudsachterstand. Beoordeel deze voordat de uitvoering wordt vastgesteld.';
        $recorded=0;$stale=0;$advisedMeasures=array_fill_keys(array_column($occ,'measure_id'),true);
        foreach($d['measures'] as $m)if(isset($advisedMeasures[$m['id']],$m['year_advice'])){if(OfficeMaintenanceScheduleAdvice::current($d,$m))$recorded++;else $stale++;}
        if($recorded+$stale>0)$planning.=' Voor '.$recorded.' maatregelen is het technische planjaar herleidbaar bevestigd; '.$stale.' vastleggingen vragen herbeoordeling.';
        $financial='De berekende onderhoudsraming voor de gekozen periode bedraagt '.$money($s['total_cents']).' '.(($d['settings']['include_vat']??false)?'inclusief':'exclusief').' btw, na de toepasselijke factoren en indexering. Op vast prijspeil bedraagt de raming '.$money($s['total_base_cents']).'.';
        if(($s['peak_year']??null)!==null&&($s['peak_cents']??0)>0)$financial.=' De hoogste jaarlast ligt in '.$s['peak_year'].' en bedraagt '.$money($s['peak_cents']).'.';
        if(in_array('missing_cost_estimate',$warnings,true))$financial.=' Voor ten minste één maatregel ontbreekt een kostenraming; het totaal is dus onvolledig.';
        if(in_array('missing_cost_source',$warnings,true))$financial.=' Niet alle ramingen hebben een vastgelegde bron; controleer de kostenonderbouwing.';
        if(($p['fund_scope']??'')==='whole_building'&&($s['required_annual_contribution_cents']??null)!==null){
            $financial.=' De berekende benodigde vaste jaarstorting bedraagt '.self::contribution($s['required_annual_contribution_cents'],$rounding).', onder de vastgelegde uitgangspunten en bekende kosten.';
            if(($s['funding_gap_cents']??0)>0)$financial.=' Het ingestelde stortingspad kent een berekend tekort ten opzichte van het minimumsaldo van '.$money($s['funding_gap_cents']).'.';
        }else $financial.=' Voor deze deel- of periodeselectie wordt geen afzonderlijke reservefondsbehoefte vastgesteld.';
        $o=$p['scenario']['optimization']??null;
        if(is_array($o)){
            if(!($p['optimization_active']??false))$planning.=' De clustergrondslag is gewijzigd; de jaarverschuiving en gedeelde kostenbesparing worden niet toegepast.';
            else{
                $planning.=' Geclusterde uitvoering in '.$o['year'].': '.$o['reason'].' Gevolgen voor restlevensduur en cycli: '.$o['cycle_reason'];
                if(($snapshot['scope']??[])===[]){
                    $basis=null;foreach($snapshot['comparison']??[] as $c)if($c['id']==='basis'){$basis=$c['summary'];break;}
                    $base=array_sum(array_column($o['members'],'base_cents'));
                    $financial.=' De afzonderlijke uitvoeringsramingen van het cluster bedragen '.self::money($base,1).'; gecombineerd '.self::money($base-$o['saving_cents'],1).'. De directe geraamde clusterbesparing bedraagt '.self::money($o['saving_cents'],1).' ('.self::num(100*$o['saving_cents']/$base,1).'%) vóór factoren, index en btw (prijspeil '.$o['price_year'].'). Bron: '.$o['source'].'.';
                    if($basis!==null)$financial.=' Over de volledige planhorizon is het verschil tussen de technische basis en dit scenario '.self::money($basis['total_cents']-$s['total_cents'],1).'; dit omvat ook verschoven jaren, herhalingen, indexering en de gekozen btw-grondslag.';
                }else $financial.=' Clustervoordelen betreffen het volledige cluster; het totaal voor deze deel-/periodeselectie is geen afzonderlijke clusterbesparing.';
            }
        }
        if(($p['dmjop']??null)!==null){
            $energy=$p['dmjop']['energy']??null;
            $financial.=$energy!==null&&$energy['status']==='assessed'?' De gecombineerde energieberekening voor '.$energy['evidence']['model_year'].' geeft '.self::num($energy['saving_percent'],2).'% energiebesparing ten opzichte van de nulmeting (± '.self::num($energy['uncertainty_percentage_points'],2).' procentpunt).':' Er is geen actuele gecombineerde energiebesparing vastgesteld.';
            if(($p['dmjop']['assets']??[])!==[])$financial.=' De afzonderlijke afschrijvingsstaat is geen onderhoudsuitgave of reservering.';
            $f=$p['dmjop']['funding']['totals']??[];
            if(($f['assessed_count']??0)>0)$financial.=' Voor de onderzochte eerste uitvoeringen bedraagt de meer-/minderinvestering '.self::exactEuro($f['extra_cents']).'. Toegekende subsidie volgens geregistreerde beschikking: '.self::exactEuro($f['awarded_cents']).'; aanvullend potentieel en aangevraagd: '.self::exactEuro($f['potential_cents']+$f['applied_cents']).' (voorwaardelijk). Netto meer-/minderinvestering na toegekend: '.self::exactEuro($f['net_extra_awarded_cents']).'. Fiscale aftrek is geen subsidieontvangst. Bronnen, voorwaarden, aanvraagtermijnen en planjaarmotivatie zijn per beoordeling opgenomen.';
            if(($f['stale_count']??0)>0)$financial.=' '.$f['stale_count'].' subsidiebeoordeling(en) vragen hercontrole en tellen niet mee.';
        }
        $actions=[];
        if($risk['critical']>0||$risk['high']>0)$actions[]='beoordeel de hoge en kritieke risico’s met voorrang';
        if($confirmed<$count||$count===0)$actions[]='vul de ontbrekende inspectiegegevens aan';
        if($unlinked>0)$actions[]='bepaal vervolgmaatregelen voor gebreken zonder maatregelkoppeling';
        if(in_array('missing_cost_estimate',$warnings,true)||in_array('missing_cost_source',$warnings,true))$actions[]='completeer de ramingen en bronverantwoording';
        if(($s['funding_gap_cents']??0)>0)$actions[]='beoordeel het financieringstekort en de reservering';
        $actions[]='controleer de technische termijnen, uitvoerbaarheid en begroting vóór besluitvorming';
        $conclusion='Aanbevolen vervolgstappen: '.implode('; ',$actions).'. Het MJOP is een plannings- en ramingsdocument op basis van de vastgelegde gegevens, geen uitvoeringsopdracht of garantie over de technische staat.';
        return ['version'=>1,'intro'=>$intro,'technical'=>$technical,'defects'=>$defectText,'planning'=>$planning,'financial'=>$financial,'conclusion'=>$conclusion];
    }

    public const TEXT_CHAPTERS=['intro'=>'Inleiding en afbakening','technical'=>'Technische beoordeling','defects'=>'Bevindingen en prioriteiten','planning'=>'Onderhoudsstrategie','financial'=>'Financiële samenvatting','conclusion'=>'Conclusie en vervolgadvies'];

    public static function textContext(array $snapshot):string
    {
        $scope=$snapshot['scope']??[];ksort($scope);
        return hash('sha256',json_encode([(int)$snapshot['building']['id'],(int)$snapshot['revision'],$snapshot['scenario_id'],$scope,$snapshot['narrative']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }

    public static function textChapters(mixed $raw):array
    {
        if(!is_array($raw)||count($raw)!==count(self::TEXT_CHAPTERS)||array_diff_key($raw,self::TEXT_CHAPTERS)!==[]||array_diff_key(self::TEXT_CHAPTERS,$raw)!==[]) throw new \InvalidArgumentException('Rapporttekstformulier is onvolledig.');
        $out=[];
        foreach(self::TEXT_CHAPTERS as $key=>$label){
            $value=$raw[$key];
            if(!is_string($value)||preg_match('//u',$value)!==1||mb_strlen($value,'UTF-8')>3000||strlen($value)>12000||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$value))throw new \InvalidArgumentException('Ongeldige rapporttekst voor '.$label.'.');
            $out[$key]=trim(str_replace(["\r\n","\r"],"\n",$value));
        }
        return $out;
    }

    public static function withText(array $snapshot,array $edit):array
    {
        if(!is_string($edit['context']??null)||!hash_equals(self::textContext($snapshot),$edit['context'])) throw new \DomainException('Revisieconflict: rapportselectie of brongegevens gewijzigd. Open de tekstredacteur opnieuw.');
        $chapters=self::textChapters($edit['chapters']??null);
        if(($edit['reviewed']??null)!==true) throw new \InvalidArgumentException('Bevestig de controle van de rapportteksten.');
        $snapshot['editorial']=['version'=>1,'context'=>$edit['context'],'chapters'=>$chapters,'reviewed_by'=>$snapshot['generated_by']];
        return $snapshot;
    }

    private static function narrativeHtml(array $snapshot,string $key,string $title):string
    {
        $n=$snapshot['narrative']??[];
        if(($n['version']??null)!==1||!is_string($n[$key]??null))return '';
        $html='<h3>'.self::h($title).'</h3><p class="mjop-report-narrative">'.self::h($n[$key]).'</p>';
        $extra=($snapshot['editorial']['version']??null)===1?($snapshot['editorial']['chapters'][$key]??''):'';
        if(is_string($extra)&&$extra!=='')$html.='<h4>Toelichting inspecteur</h4><p class="mjop-report-narrative">'.nl2br(self::h($extra)).'</p>';
        return $html;
    }

    /** Read exclusively from frozen plan data; no reassessment during report rendering. */
    public static function dmjopRows(?array $data):array
    {
        if($data===null)return [];
        $e=$data['energy']??null;$rows=[];
        if($e===null)$rows[]=['Energieprestatie','Niet vastgesteld (geen gecombineerde berekening).'];
        elseif($e['status']!=='assessed')$rows[]=['Energieprestatie','Herbeoordeling vereist: scenario of bron gewijzigd.'];
        else{
            $r=$e['evidence'];
            $rows[]=['Energiebesparing',self::num($e['saving_percent'],2).' % (onzekerheidsmarge ± '.self::num($e['uncertainty_percentage_points'],2).' procentpunt)'];
            $rows[]=['Resterend energieverbruik',self::num($e['remaining_percent'],2).' % van de nulmeting'];
            $rows[]=['Nulmeting en modeljaar',$r['baseline_year'].' / '.$r['model_year'].' · '.$r['baseline_source'].' / '.$r['model_source']];
            $rows[]=['Afbakening en methodiek',$r['boundary'].' · '.$r['method']];
            $rows[]=['Samenhang maatregelen',$r['interaction']];
        }
        foreach($data['assets']??[] as $a){$r=$a['evidence'];$rows[]=['Afschrijving · '.$a['name'],$a['status']==='assessed'?'Lineair, volledig jaar vanaf '.$r['start_year'].' · grondslag '.self::exactEuro($r['acquisition_cents']).' · restwaarde '.self::exactEuro($r['residual_cents']).' · economisch '.$r['economic_life_years'].' jaar · technisch '.$r['technical_life_years'].' jaar · bron '.$r['source']:'Herbeoordeling vereist: scenario of bron gewijzigd.'];}
        return $rows;
    }

    private static function exactEuro(int $cents):string{return '€ '.number_format($cents/100,2,',','.');}

    public static function fundingTotals(?array $data):array
    {
        if(($data['totals']['assessed_count']??0)===0)return [['Subsidies en meerinvestering','Niet onderzocht of herbeoordeling vereist; geen nulraming.']];
        $t=$data['totals'];$labels=['gross_cents'=>'Investeringsraming (onderzochte eerste uitvoeringen)','regular_cents'=>'Vergelijkbare reguliere onderhoudsraming','extra_cents'=>'Meer-/minderinvestering vóór subsidie',
            'awarded_cents'=>'Toegekende subsidie (volgens beschikking)','received_cents'=>'Werkelijk ontvangen (onderdeel toegekend)',
            'potential_cents'=>'Potentiële subsidie, niet zeker','applied_cents'=>'Aangevraagde subsidie, niet zeker','net_awarded_cents'=>'Netto investering na toegekende subsidie','net_conditional_cents'=>'Netto investering als ook niet-toegekende bedragen worden verkregen (voorwaardelijk)',
            'net_extra_awarded_cents'=>'Netto meer-/minderinvestering na toegekende subsidie','net_extra_conditional_cents'=>'Netto meer-/minderinvestering, voorwaardelijk','tax_estimated_deduction_cents'=>'Fiscale aftrekraming (geen kasontvangst)','tax_declared_deduction_cents'=>'Verklaarde fiscale aftrek (geen kasontvangst)'];
        $rows=[];foreach($labels as $key=>$label)$rows[]=[$label,self::exactEuro($t[$key])];
        $rows[]=['Dekking',$t['assessed_count'].' onderzochte eerste uitvoeringen, '.$t['stale_count'].' te herbeoordelen. Niet het volledige MJOP.'];
        return $rows;
    }

    public static function fundingRows(?array $data):array
    {
        $rows=[];$labels=['potential'=>'Potentieel','applied'=>'Aangevraagd / gemeld','awarded'=>'Toegekend / EIA-verklaring','received'=>'Ontvangen','rejected'=>'Afgewezen / ingetrokken'];
        foreach($data['rows']??[] as $a){
            $r=$a['evidence'];
            $title=$a['name'].' · '.$r['name'];
            $rows[]=[$title,$labels[$r['status']].($a['current']?'':' · HERBEOORDELING VEREIST; niet meegenomen').' · uitvoering '.$r['execution_year'].' · regeling '.$r['rule_year'].' · '.($r['include_vat']?'incl. btw':'excl. btw')];
            $rows[]=['Bedragen','Grondslag '.self::exactEuro($r['eligible_cents']).' · raming '.self::exactEuro($r['estimated_cents']).' · beschikking/verklaring '.self::exactEuro($r['awarded_cents']).' · ontvangst '.self::exactEuro($r['received_cents']).($r['type']==='tax'?' · fiscale aftrek, geen cashsubsidie':'')];
            $rows[]=['Regulier alternatief',$r['regular_source'].' · '.self::exactEuro($r['regular_cents'])];
            $rows[]=['Bron en berekening',$r['source_url'].' · bronrevisie '.$r['source_revision'].' · bibliotheek '.$r['catalog_revision'].' · gecontroleerd '.$r['reviewed_on'].' · hercontrole uiterlijk '.$a['review_due'].' · '.$r['calculation_source']];
            $rows[]=['Voorwaarden en cumulatie',$r['eligibility'].' · '.$r['combination']];
            $rows[]=['Planoptimalisatie en termijn','Aanvraag/melding uiterlijk '.$r['deadline'].' · '.$r['timing_reason'].($a['future_rule_review']?' · Uitvoering na regelingsjaar: hercontrole nodig, geen toekomstige aanspraak.':'').($a['deadline_before_execution']?' · Termijn ligt vóór uitvoeringsjaar; plan aanvraag afzonderlijk.':'')];
            if($r['application_ref']!==''||$r['decision_ref']!==''||$r['receipt_ref']!=='')$rows[]=['Bewijsstukken',trim($r['application_ref'].' · '.$r['decision_ref'].' · '.$r['receipt_ref'],' ·')];
        }
        return $rows;
    }

    public static function dmjopAssetRows(?array $data):array
    {
        $rows=[];foreach($data['assets']??[] as $a)foreach($a['schedule']['years']??[] as $y)$rows[]=[$a['name'],$y['year'],self::exactEuro($y['opening_cents']),self::exactEuro($y['depreciation_cents']),self::exactEuro($y['closing_cents'])];
        return $rows;
    }

    private static function reportType(array $snapshot):string
    {
        $p=$snapshot['dossier']['maintenance_policy']??[];
        return ($p['profiles'][$p['active']??'']['plan_type']??null)==='dmjop'?'DMJOP':'MJOP';
    }

    /** The same ordered section selection drives HTML navigation and actual PDF page references. */
    public static function sections(array $plan):array
    {
        $sections=['management'=>'Managementsamenvatting en financiële koers','condition'=>'Conditie en inspectiedekking',
            'defects'=>'Gebreken, risico’s en prioriteiten','scenarios'=>'Scenariovergelijking',
            'planning'=>'Maatregelen en jaarplanning','allocation'=>'Verdeling naar kostendragers'];
        if(($plan['fund_scope']??'whole_building')==='whole_building')$sections['fund']='Kapitalisatie en reservefonds';
        $sections['factors']='Onderbouwing van ramingen';
        if(($plan['dmjop']['funding']??null)!==null)$sections['subsidies']='RVO-subsidies en netto investering';
        if(($plan['dmjop']??null)!==null)$sections['energy']='Verduurzaming en afschrijving';
        $sections['sources']='Uitgangspunten en herleidbaarheid';
        return $sections;
    }

    /** Facts are drawn exclusively from the selected, frozen plan and registered findings. */
    public static function managementRows(array $snapshot):array
    {
        $p=$snapshot['plan'];$s=$p['summary'];$period=self::periodInfo($p,$snapshot['dossier']['settings']);
        $rounding=(int)($p['settings']['estimate_rounding_euros']??100);
        $selected=self::selectedElements($snapshot);$ids=array_fill_keys(array_column($selected,'id'),true);
        $risk=['critical'=>0,'high'=>0];
        foreach($snapshot['dossier']['defects']??[] as $defect)if(isset($ids[$defect['element_id']],$risk[$defect['risk']]))$risk[$defect['risk']]++;
        $rows=[
            ['Besluitgebied',self::reportType($snapshot).' · '.($p['scenario']['name']??'Basis').' · '.$period['label']],
            ['Inspectiedekking',(int)($p['condition']['assessed_count']??0).' / '.(int)($p['condition']['element_count']??0).' bouwdelen met bevestigde conditie'],
            ['Technische aandacht',$risk['critical'].' kritieke en '.$risk['high'].' hoge risico’s in de geselecteerde bouwdelen. Technische termijnen blijven leidend.'],
            ['Onderhoudsraming',self::money($s['total_cents'],$rounding).' over de getoonde periode · '.(($p['settings']['include_vat']??true)?'incl. btw':'excl. btw')],
        ];
        if(($p['fund_scope']??'whole_building')==='whole_building')$rows[]=['Reservering',self::contribution($s['required_annual_contribution_cents'],$rounding).' benodigde vaste jaarstorting; afzonderlijk van gemiddelde onderhoudskosten.'];
        else $rows[]=['Reservering','Niet toegerekend aan deze deel- of periodeselectie.'];
        $o=$p['scenario']['optimization']??null;
        if(is_array($o)){
            $rows[]=['Clusterbesluit',($p['optimization_active']??false)?'Directe uitvoeringsbesparing '.self::exactEuro($o['saving_cents']).' op prijspeil '.$o['price_year'].', vóór factoren, indexering en btw, voor het gehele cluster.':'Bron gewijzigd: clusterbesparing niet actief.'];
        }
        if(self::reportType($snapshot)==='DMJOP'){
            $e=$p['dmjop']['energy']??null;
            $rows[]=['Energieprestatie',$e!==null&&($e['status']??'')==='assessed'?self::num($e['saving_percent'],2).'% ten opzichte van de nulmeting (modeljaar '.$e['evidence']['model_year'].', ± '.self::num($e['uncertainty_percentage_points'],2).' procentpunt). Geen gegarandeerd verbruik.':'Geen actuele gebouwbrede energiebesparing vastgesteld voor deze selectie.'];
            $f=$p['dmjop']['funding']['totals']??[];
            if(($f['assessed_count']??0)>0)$rows[]=['Subsidies en investering','Uitsluitend onderzochte eerste uitvoeringen: '.self::exactEuro($f['awarded_cents']).' toegekend; '.self::exactEuro($f['potential_cents']+$f['applied_cents']).' aanvullend voorwaardelijk. Netto meer-/minderinvestering na toegekend: '.self::exactEuro($f['net_extra_awarded_cents']).'. EIA niet afgetrokken.'];
            else $rows[]=['Subsidies en investering','Niet onderzocht of herbeoordeling vereist; geen nulraming.'];
        }
        return $rows;
    }

    public static function energyChart(?array $data):string
    {
        $e=$data['energy']??null;
        if($e===null||($e['status']??'')!=='assessed')return '<p class="mjop-empty">Geen actuele gecombineerde energieberekening voor deze selectie.</p>';
        $v=(float)$e['remaining_percent'];$max=max(100.0,$v);
        $svg='<svg class="mjop-energy-chart" viewBox="0 0 760 145" role="img" aria-label="Energieverbruik als percentage van de nulmeting"><title>Energieprestatie (procenten)</title>';
        foreach([['Nulmeting',100.0],['Na maatregelen',$v]] as $i=>[$label,$value]){
            $y=25+$i*53;$w=400*$value/$max;
            $svg.='<text x="0" y="'.($y+20).'" class="mjop-energy-label">'.self::h($label).'</text><rect class="mjop-energy-track" x="155" y="'.$y.'" width="400" height="28" rx="3"/><rect class="'.($i===0?'mjop-energy-baseline':'mjop-energy-modeled').'" x="155" y="'.$y.'" width="'.round($w,3).'" height="28" rx="3"/><text x="570" y="'.($y+20).'" class="mjop-energy-label">'.self::h(self::num($value,2)).' %</text>';
        }
        return $svg.'</svg><p class="mjop-note">Brongebonden modeluitkomst. Onzekerheidsmarge ± '.self::h(self::num($e['uncertainty_percentage_points'],2)).' procentpunt. Geen energiebesparing in euro’s.</p>';
    }

    public static function html(array $snapshot):string
    {
        $rounding=(int)($snapshot['dossier']['settings']['estimate_rounding_euros']??100);$money=static fn(mixed $value):string=>self::money($value,$rounding);
        $b=$snapshot['building'];$d=$snapshot['dossier'];$plan=$snapshot['plan'];$s=$plan['summary'];$elements=self::selectedElements($snapshot);$elementMap=array_column($elements,null,'id');
        $status=($snapshot['status']??'concept')==='vastgesteld'?'Vastgelegde rapportversie':'Concept';
        $name=(string)($b['building_name']??'Gebouw');$scenario=(string)($plan['scenario']['name']??$snapshot['scenario_id']??'Basis');$period=self::periodInfo($plan,$d['settings']);
        $h='<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.self::h($name).' · Meerjarenonderhoudsrapport</title><link rel="stylesheet" href="/office-test/assets/office-maintenance.css"></head><body class="mjop-report-body"><main class="mjop-report">';
        $h.='<header class="mjop-report-cover"><p class="mjop-eyebrow">BREBO · CompanyControl</p><p class="mjop-report-type">'.self::h(self::reportType($snapshot).' · '.($d['settings']['title']??'Meerjarenonderhoudsplan')).'</p><h1>'.self::h($name).'</h1><p class="mjop-report-address">'.self::h(trim(($b['street_address']??'').' · '.($b['postal_code']??'').' '.($b['city']??''))).'</p><div class="mjop-cover-meta"><span>'.self::h($status).'</span><span>Revisie '.(int)($snapshot['revision']??0).'</span><span>'.self::h($snapshot['generated_at']??'').'</span></div><div class="mjop-cover-period"><strong>Rapportperiode '.self::h($period['label']).'</strong><span>Volledige opgeslagen planhorizon: '.self::h($period['full_label']).'</span></div><div class="mjop-cover-scope"><strong>'.self::h($scenario).'</strong><span>'.self::h(self::scopeLabel($snapshot['scope']??[],$snapshot['dossier']['elements']??[],$snapshot['plan']['scope_labels']??[])).'</span></div></header>';
        $h.='<nav class="mjop-report-section mjop-report-toc" aria-label="Inhoudsopgave"><h2>Inhoudsopgave</h2><ol>';
        foreach(self::sections($plan) as $key=>$label)$h.='<li><a href="#mjop-report-'.self::h($key).'">'.self::h($label).'</a></li>';
        $h.='</ol><p>Vastlegging van een rapportversie is geen afzonderlijke externe vrijgave.</p>';
        if(($snapshot['status']??null)==='vastgesteld'){
            $archive=$snapshot['pdf_archive']??null;
            $h.=$archive!==null?'<p>Bevroren PDF geregistreerd als gebouwdocument '.self::h($archive['document_id']).'. SHA-256: <span class="mjop-report-hash">'.self::h($archive['sha256']).'</span>.</p>':'<p>Historische of uitsluitend intern vastgelegde bronversie zonder bevroren PDF. PDF-uitvoer wordt opnieuw opgebouwd uit de bewaarde brongegevens.</p>';
        }
        $h.='</nav>';
        $h.='<section id="mjop-report-management" class="mjop-report-section"><p class="mjop-eyebrow">01 / BESLUITVORMING</p><h2>Managementsamenvatting & financiële koers</h2>'.self::table(['Besluitonderwerp','Stand van zaken'],self::managementRows($snapshot)).'<p>Een herleidbare onderhoudsplanning op basis van de geregistreerde bouwdelen, inspectiebevindingen en gekozen maatregelen. Ramingen gelden voor de getoonde selectie en scenario-instellingen. De prijsbron, factoren en afronding staan bij de verantwoording.</p>'.self::narrativeHtml($snapshot,'intro','Inleiding en afbakening').self::narrativeHtml($snapshot,'financial','Financiële samenvatting').self::summaryCards($plan).self::warnings($plan['warnings']??[]);
        $h.='<div class="mjop-panel"><h3>Onderhoudslasten door de jaren</h3>'.self::costChart($plan['years'],'Onderhoudsraming per jaar',$rounding).'</div><div class="mjop-report-facts"><p><strong>Op vast prijspeil</strong><span>'.self::h($money($s['total_base_cents'])).'</span></p><p><strong>Contante waarde</strong><span>'.self::h($money($s['present_value_cents'])).'</span></p><p><strong>Gemiddeld per eenheid / jaar</strong><span>'.self::h(self::money($s['average_per_unit_cents'],1)).'</span></p><p><strong>Gemiddeld per m² / jaar</strong><span>'.self::h(self::money($s['average_per_m2_cents'],1)).'</span></p></div></section>';
        $h.='<section id="mjop-report-condition" class="mjop-report-section"><p class="mjop-eyebrow">02 / TECHNISCHE STAAT</p><h2>Conditie & inspectiedekking</h2><p>De schaal 1–6 toont uitsluitend door de inspecteur bevestigde scores. Onbekende en onvolledig beoordeelde onderdelen blijven herkenbaar. De verdeling is geen geaggregeerde NEN-conditiescore.</p><div class="mjop-two-col"><div class="mjop-panel">'.self::conditionChart($plan['condition']).'</div><div class="mjop-panel"><h3>Inspectieomvang</h3><p class="mjop-large-number">'.(int)($plan['condition']['assessed_count']??0).' <small>/ '.(int)($plan['condition']['element_count']??0).' beoordeeld</small></p><p>'.(int)($plan['condition']['unassessed_count']??0).' bouwdelen zonder bevestigde conditie.</p><p>'.self::h($d['settings']['norm_part1']??'NEN 2767-1+C1:2019').'<br>'.self::h($d['settings']['norm_part2']??'NEN 2767-2:2025').'</p></div></div>';
        $rows=[];foreach($elements as $e)$rows[]=[$e['code'].' · '.$e['name'],($e['zone']??'').' / '.($e['discipline']??''),($e['condition_verified']??false)?(string)($e['condition_score']??'—'):'Niet bevestigd',self::coverageLabel($e['inspection_coverage']??'not_inspected'),($e['inspection_date']??'').' / '.($e['inspector']??''),$e['norm_reference']??''];
        $h.=self::narrativeHtml($snapshot,'technical','Technische beoordeling').self::table(['Bouwdeel','Locatie / discipline','Conditie','Dekking','Datum / inspecteur','Bronreferentie'],$rows).'</section>';
        $h.='<section id="mjop-report-defects" class="mjop-report-section"><p class="mjop-eyebrow">03 / GEBREKENREGISTRATIE</p><h2>Gebreken & vervolgmaatregelen</h2>'.self::narrativeHtml($snapshot,'defects','Bevindingen en prioriteiten');
        $defects=array_values(array_filter($d['defects']??[],static fn(array $r):bool=>isset($elementMap[$r['element_id']])));
        if($defects===[])$h.='<p class="mjop-empty">Geen gebreken geregistreerd binnen deze selectie. Dit betekent niet automatisch dat alle bouwdelen zijn geïnspecteerd.</p>';
        foreach($defects as $defect){$e=$elementMap[$defect['element_id']];$linked=array_values(array_filter($d['measures']??[],static fn(array $m):bool=>($m['defect_id']??null)===$defect['id']&&(!isset($snapshot['scope']['allocation_key_id'])||($m['allocation_key_id']??null)===$snapshot['scope']['allocation_key_id'])));$h.='<article class="mjop-defect-card"><header><p class="mjop-eyebrow">'.self::h($e['code'].' · '.$e['name']).'</p><h3>'.self::h($defect['description']).'</h3><span class="mjop-status mjop-risk-'.self::h($defect['risk']).'">'.self::h(self::riskLabel($defect['risk'])).'</span></header><dl class="mjop-data-grid"><div><dt>Gebrekreferentie</dt><dd>'.self::h($defect['code']??'—').'</dd></div><div><dt>Ernst</dt><dd>'.self::h($defect['severity']).'</dd></div><div><dt>Intensiteit</dt><dd>'.self::h($defect['intensity']).'</dd></div><div><dt>Omvang</dt><dd>'.self::h(self::extentDescription($defect,$e)).'</dd></div><div><dt>Technisch uiterlijk</dt><dd>'.self::h($defect['latest_year']??'Niet vastgelegd').'</dd></div><div><dt>Fotoreferentie</dt><dd>'.self::h($defect['photo_document_id']??'Geen gekoppelde foto').'</dd></div></dl><p>'.nl2br(self::h($defect['notes']??'')).'</p><p><strong>Gekoppelde maatregelen:</strong> '.self::h($linked===[]?'Nog geen maatregel gekoppeld.':implode(' · ',array_column($linked,'description'))).'</p>'.(isset($d['maintenance_policy'])?self::table(['RI/PRI-beoordeling','Vastlegging'],self::policyDefectRows($d,$defect)):'').self::defectPhotoHtml($snapshot,$defect).'</article>';}
        $h.='</section><section id="mjop-report-scenarios" class="mjop-report-section"><p class="mjop-eyebrow">04 / SCENARIO’S</p><h2>Keuzes naast elkaar</h2><p>De inspectiegegevens blijven gelijk; verschillen ontstaan door expliciete maatregelkeuzes, uitvoeringsjaren, budgetten en kostenfactoren.</p>';
        $rows=[];foreach($snapshot['comparison']??[] as $c)$rows[]=[$c['name'],$money($c['summary']['total_cents']),$money($c['summary']['average_annual_cents']),($c['summary']['peak_year']??'—').' · '.$money($c['summary']['peak_cents']),self::contribution($c['summary']['required_annual_contribution_cents'],$rounding),count(self::displayWarnings($c['warnings']??[]))];
        $h.=self::table(['Scenario','Totaal','Gemiddeld / jaar','Piekjaar','Vaste jaarstorting','Signalen'],$rows).'</section>';
        $h.='<section id="mjop-report-planning" class="mjop-report-section"><p class="mjop-eyebrow">05 / JAARPLANNING</p><h2>Maatregelen & jaarlasten</h2>'.self::narrativeHtml($snapshot,'planning','Onderhoudsstrategie').self::yearMatrixHtml(OfficeMaintenanceYearMatrix::forPlan($d,$plan,array_replace($b,['revision'=>$snapshot['revision']??null])));
        $rows=[];foreach($plan['occurrences'] as $r)$rows[]=[$r['year'],$elementMap[$r['element_id']]['name']??$r['element_id'],$r['description'],$r['kind'],$money($r['base_cents']),$money($r['total_cents'])];
        $h.=self::table(['Jaar','Bouwdeel','Maatregel','Soort','Prijspeilkosten','Geïndexeerde kosten'],$rows).(self::decisionRows($snapshot)!==[]?'<h3>Planjaarmotivatie en clusterbesluiten</h3>'.self::table(['Maatregel','Besluit en grondslag'],self::decisionRows($snapshot)):'').'</section>';
        $h.='<section id="mjop-report-allocation" class="mjop-report-section"><p class="mjop-eyebrow">06 / KOSTENTOEREKENING</p><h2>Verdeling naar kostendragers</h2><p>Bedragen volgen de per maatregel gekozen verdeelsleutel. Afrondingsverschillen worden sluitend over de deelnemers verdeeld.</p>';
        $rows=[];foreach($plan['allocations']??[] as $r)$rows[]=[$r['key_name'],$r['name'],$money($r['cents'])];$h.=self::table(['Verdeelsleutel','Kostendrager','Bijdrage binnen planhorizon'],$rows);$h.='<p class="mjop-note">Nog niet toegerekend: <strong>'.self::h($money($plan['unallocated_cents']??0)).'</strong>.</p><h3>Jaarplanning per kostendrager</h3>';$annual=[];foreach($plan['allocation_years']??[] as $r)$annual[]=[$r['year'],$r['key_name'],$r['name'],$money($r['cents'])];$h.=self::table(['Jaar','Verdeelsleutel','Kostendrager','Jaarlast'],$annual).'<p class="mjop-note">Jaarlasten volgen de toegewezen onderhoudskosten. De reservering en het fonds zijn alleen op gebouwniveau berekend.</p></section>';
        $wholeBuilding=($plan['fund_scope']??'whole_building')==='whole_building';
        if($wholeBuilding){$h.='<section id="mjop-report-fund" class="mjop-report-section"><p class="mjop-eyebrow">07 / KAPITALISATIE</p><h2>Reservefonds & financieringsruimte</h2><p>Gemiddelde onderhoudskosten en benodigde jaarlijkse reservering zijn verschillende bedragen. De benodigde vaste storting houdt rekening met de timing van iedere onderhoudsuitgave.</p>'.self::fundChart($plan);$rows=[];foreach($plan['years'] as $r)$rows[]=[$r['year'],$money($r['opening_balance_cents']),$money($r['contribution_cents']),$money($r['interest_cents']),$money($r['total_cents']),$money($r['closing_balance_cents'])];$h.=self::table(['Jaar','Beginreserve','Storting','Rente','Onderhoud','Eindreserve'],$rows).'</section>';}
        $h.='<section id="mjop-report-factors" class="mjop-report-section"><p class="mjop-eyebrow">RAMING / FACTOREN</p><h2>Opbouw van de onderhoudsraming</h2><p>Basisraming × scenariofactor × toepasselijke factoren; daarna indexering naar uitvoeringsjaar en eenmaal btw. De tabel toont de raming op vast prijspeil, vóór indexering en btw. Herhaalde maatregelen staan één keer in deze opbouw. Een streepje betekent dat de basis vóór factoren niet in deze historische versie is vastgelegd.</p>'.self::table(['Factor','Toepassing','Vermenigvuldiging','Status','Onderbouwing'],self::factorRows($d,$plan),'Geen afzonderlijke factoren ingesteld.').self::table(['Maatregel / ramingsbron','Basisraming','Gecombineerde factor','Na factoren'],self::factorBreakdownRows($d,$plan)).'</section>';
        if(($plan['dmjop']['funding']??null)!==null)$h.='<section id="mjop-report-subsidies" class="mjop-report-section"><h2>DMJOP · RVO-subsidies en netto investering</h2>'.self::table(['Onderwerp','Bedrag / status'],self::fundingTotals($plan['dmjop']['funding'])).self::table(['Onderwerp','Vastlegging'],self::fundingRows($plan['dmjop']['funding'])).'<p>Potentiële en aangevraagde subsidies zijn onzeker; fiscale aftrek is geen kasontvangst. De bestaande onderhoudsraming en reservering blijven ongewijzigd.</p></section>';
        if(($plan['dmjop']??null)!==null)$h.='<section id="mjop-report-energy" class="mjop-report-section"><h2>DMJOP · Verduurzaming en afschrijving</h2>'.self::energyChart($plan['dmjop']).self::table(['Onderwerp','Vastlegging'],self::dmjopRows($plan['dmjop'])).self::table(['Maatregel','Jaar','Beginboekwaarde','Afschrijving','Eindboekwaarde'],self::dmjopAssetRows($plan['dmjop'])).'<p>Afschrijving staat los van onderhoudsuitgaven en reservefonds. Energieprestatie betreft het volledige gebouw en is geen gegarandeerd verbruik.</p></section>';
        $h.='<section id="mjop-report-sources" class="mjop-report-section"><p class="mjop-eyebrow">'.($wholeBuilding?'08':'07').' / VERANTWOORDING</p><h2>Uitgangspunten & herleidbaarheid</h2>'.self::narrativeHtml($snapshot,'conclusion','Conclusie en vervolgadvies').self::table(['Onderwerp','Uitgangspunt'],self::assumptions($snapshot)).'<p class="mjop-note">NEN 2767 onderbouwt de technische conditieregistratie. De onderhoudsstrategie, financiële aannames en verdeelsleutels zijn afzonderlijke beleidskeuzes. Een rapportvastlegging is geen NEN-certificaat.</p></section><footer class="mjop-report-footer">BREBO Bouw en Advies B.V. · CompanyControl · '.self::h($snapshot['report_id']??'Concept').'</footer></main></body></html>';
        return $h;
    }

    private static function extentDescription(array $defect,array $element):string
    {
        $text=self::num($defect['extent_percent'],2).'% · klasse '.($defect['extent_class']??'niet vastgelegd');
        if(($defect['observed_quantity']??null)!==null&&($defect['reference_quantity']??null)!==null)$text.=' · '.self::num($defect['observed_quantity'],2).' / '.self::num($defect['reference_quantity'],2).' '.($element['unit']??'');
        return $text;
    }

    public static function riskLabel(string $risk):string {return ['low'=>'Laag risico','medium'=>'Middel risico','high'=>'Hoog risico','critical'=>'Kritiek risico'][$risk]??$risk;}
    public static function coverageLabel(string $coverage):string {return ['inspected'=>'Geïnspecteerd','partial'=>'Gedeeltelijk geïnspecteerd','not_inspected'=>'Niet geïnspecteerd'][$coverage]??$coverage;}
    private static function compactMoney(float $cents):string {$euros=$cents/100;return abs($euros)>=1000000?'€ '.self::num($euros/1000000,1).' mln':(abs($euros)>=1000?'€ '.self::num($euros/1000,0).'k':'€ '.self::num($euros));}

    public static function pdf(array $snapshot):string
    {
        $rounding=(int)($snapshot['dossier']['settings']['estimate_rounding_euros']??100);$money=static fn(mixed $value):string=>self::money($value,$rounding);
        $pdf=new OfficePdfWriter();$plan=$snapshot['plan'];$summary=$plan['summary'];$d=$snapshot['dossier'];$building=$snapshot['building'];$elements=self::selectedElements($snapshot);$map=array_column($elements,null,'id');$period=self::periodInfo($plan,$d['settings']);$y=0.0;$chapter='';
        $navy=[.055,.15,.23];$teal=[.02,.47,.47];$grey=[.4,.48,.54];$light=[.94,.97,.98];
        $newPage=static function(string $title,?string $section=null)use($pdf,&$y,&$chapter,$snapshot,$navy,$teal):void{
            $pdf->finishPage();if($section!==null)$pdf->markPage($section);$chapter=preg_replace('/(?: · vervolg)+$/u','',$title);$pdf->heading('Meerjarenonderhoud',$chapter.(str_ends_with($title,' · vervolg')?' · vervolg':'').' · revisie '.($snapshot['revision']??0));$pdf->rectangle(42,148,511,3,$teal);$y=175;
        };
        $wrap=static function(string $text,int $chars):array{
            $lines=[];foreach(explode("\n",str_replace("\r",'', $text)) as $paragraph){$current='';foreach(preg_split('/\s+/u',trim($paragraph))?:[] as $word){while(mb_strlen($word)>$chars){if($current!==''){$lines[]=$current;$current='';}$lines[]=mb_substr($word,0,$chars);$word=mb_substr($word,$chars);}if(mb_strlen($current.' '.$word)>$chars&&$current!==''){$lines[]=$current;$current=$word;}else$current=trim($current.' '.$word);} $lines[]=$current;}return $lines?:[''];
        };
        $write=static function(string $text,float $size=10,bool $bold=false)use($pdf,&$y,&$chapter,$newPage,$wrap):void{
            foreach($wrap($text,max(12,(int)floor(510/($size*.54)))) as $line){if($y>766-$size)$newPage($chapter.' · vervolg');$pdf->text(42,$y,$line,$size,$bold);$y+=$size+5;}$y+=6;
        };
        $table=static function(array $headers,array $rows,array $widths)use($pdf,&$y,&$chapter,$newPage,$wrap,$light,$navy):void{
            $header=static function()use($pdf,&$y,$headers,$widths,$navy):void{$pdf->rectangle(42,$y-11,511,25,$navy);$x=48;foreach($headers as $i=>$h){$pdf->coloredText($x,$y+4,(string)$h,8,true,[1,1,1]);$x+=$widths[$i];}$y+=29;};
            if($y>710)$newPage($chapter.' · vervolg');$header();
            foreach($rows as $idx=>$row){$cells=[];$maxLines=1;foreach($row as $i=>$cell){$cells[$i]=$wrap((string)$cell,max(3,(int)floor(($widths[$i]-10)/4.3)));$maxLines=max($maxLines,count($cells[$i]));}$offset=0;
                while($offset<$maxLines){$capacity=max(1,(int)floor((768-$y-12)/12));if($capacity<2){$newPage($chapter.' · vervolg');$header();$capacity=(int)floor((768-$y-12)/12);}$take=min($capacity,$maxLines-$offset);$height=$take*12+12;if($idx%2===0)$pdf->rectangle(42,$y-9,511,$height,$light);$x=48;foreach($cells as $i=>$lines){for($line=0;$line<$take;$line++)if(isset($lines[$offset+$line]))$pdf->text($x,$y+$line*12,$lines[$offset+$line],8);$x+=$widths[$i];}$y+=$height;$offset+=$take;if($offset<$maxLines){$newPage($chapter.' · vervolg');$header();}}
            }$y+=16;
        };
        $nameLines=$wrap((string)($building['building_name']??'Gebouw'),44);$nameSize=count($nameLines)>4?16:20;$addressLines=$wrap(trim(($building['street_address']??'').' · '.($building['postal_code']??'').' '.($building['city']??'')),82);$addressTop=max(290,198+count($nameLines)*($nameSize+6)+15);$coverBottom=max(370,$addressTop+count($addressLines)*14+25);$pdf->rectangle(0,0,595,$coverBottom,$navy);$pdf->rectangle(42,72,48,5,$teal);$pdf->coloredText(42,108,'BREBO / COMPANYCONTROL',10,true,[.67,.88,.87]);$pdf->coloredText(42,155,self::reportType($snapshot)==='DMJOP'?'DUURZAAM MEERJARENONDERHOUD':'MEERJARENONDERHOUD',23,true,[1,1,1]);
        $yy=198;foreach($nameLines as $line){$pdf->coloredText(42,$yy,$line,$nameSize,true,[1,1,1]);$yy+=$nameSize+6;}
        foreach($addressLines as $i=>$line)$pdf->coloredText(42,$addressTop+$i*14,$line,10,false,[.8,.87,.91]);
        $y=$coverBottom+40;$chapter='Rapportoverzicht';$write((string)($d['settings']['title']??'Meerjarenonderhoudsplan'),18,true);$write((string)($plan['scenario']['name']??'Basis'),14,true);$write('Rapportperiode: '.$period['label'],11,true);$write('Volledige opgeslagen planhorizon: '.$period['full_label'],9);$write(self::scopeLabel($snapshot['scope']??[],$snapshot['dossier']['elements']??[],$snapshot['plan']['scope_labels']??[]));$write((($snapshot['status']??'concept')==='vastgesteld'?'Vastgelegde rapportversie':'CONCEPT').' · revisie '.($snapshot['revision']??0));$write('Vervaardigd: '.($snapshot['generated_at']??'').' · '.($snapshot['generated_by']??''));$write('Rapportreferentie: '.($snapshot['report_id']??'Concept'));
        $y+=12;$write('Van technische bevinding naar een onderbouwde onderhouds- en financieringskeuze.',14,true);$write('Conditieregistratie: '.($d['settings']['norm_part1']??'NEN 2767-1+C1:2019').' / '.($d['settings']['norm_part2']??'NEN 2767-2:2025').'. Planning, scenario’s en financieringsuitgangspunten: CompanyControl.');
        $n=$snapshot['narrative']??[];
        $paragraph=static function(string $key,string $title)use($n,$write,$snapshot):void{if(($n['version']??null)===1&&is_string($n[$key]??null)){$write($title,12,true);$write($n[$key]);$extra=($snapshot['editorial']['version']??null)===1?($snapshot['editorial']['chapters'][$key]??''):'';if(is_string($extra)&&$extra!==''){$write('Toelichting inspecteur',10,true);$write($extra);}}};
        $newPage('Inhoudsopgave');
        $write('Inhoudsopgave',18,true);
        $write('Paginanummers volgen de werkelijke rapportopmaak, inclusief A3-jaarmatrices.',10);
        foreach(self::sections($plan) as $key=>$label){$pdf->text(48,$y,$label,11,true);$pdf->pageReference(522,$y,$key,11);$pdf->line(42,$y+8,553,$y+8,[.86,.9,.92],.5);$y+=31;}
        $write('Vastlegging van een rapportversie is geen afzonderlijke externe vrijgave.',9);
        $newPage('01 / Managementsamenvatting en financiële koers','management');
        $write('Besluitoverzicht',14,true);
        $table(['Besluitonderwerp','Stand van zaken'],self::managementRows($snapshot),[157,354]);
        $newPage('01 / Managementsamenvatting en financiële koers · vervolg');
        $cards=[[$period['filtered']?'Kosten gekozen periode':'Totale kosten',$money($summary['total_cents'])],['Gemiddeld over '.$period['years'].' jaar',$money($summary['average_annual_cents'])],['Piekjaar '.($summary['peak_year']??'—'),$money($summary['peak_cents'])],['Benodigde vaste storting',self::contribution($summary['required_annual_contribution_cents'],$rounding)]];
        foreach($cards as $i=>[$label,$value]){$x=42+($i%2)*261;$top=170+(int)floor($i/2)*68;$pdf->rectangle($x,$top,250,57,$light);$pdf->coloredText($x+12,$top+19,$label,9,false,$grey);$pdf->coloredText($x+12,$top+43,$value,17,true,$navy);}$y=330;
        $write('Geïndexeerde onderhoudskosten · '.$period['from'].'–'.$period['to'],13,true);self::pdfCostChart($pdf,$plan['years'],42,$y,511,185);$y+=220;
        $table(['Kengetal','Waarde'],[['Totaal op vast prijspeil',$money($summary['total_base_cents'])],['Contante waarde',$money($summary['present_value_cents'])],['Gemiddeld per eenheid / jaar',self::money($summary['average_per_unit_cents'],1)],['Gemiddeld per m² / jaar',self::money($summary['average_per_m2_cents'],1)]],[320,191]);
        foreach(self::displayWarnings($plan['warnings']??[]) as $w)if(($w['code']??'')!=='period_filter')$write('Aandachtspunt: '.($w['message']??''),9);
        $paragraph('intro','Inleiding en afbakening');$paragraph('financial','Financiële samenvatting');
        $newPage('02 / Conditie en inspectiedekking','condition');$write('Conditieverdeling',15,true);$write('Bevestigde inspecteurscores op de schaal 1–6. Onbekend is geen conditiescore 1. Er wordt geen gemiddelde NEN-conditiescore berekend.');
        $condition=$plan['condition'];$counts=$condition['distribution']??[];$max=max(1,(int)($condition['unassessed_count']??0),...array_map('intval',array_values($counts)));$palette=[[.08,.47,.37],[.28,.6,.36],[.73,.65,.16],[.83,.43,.16],[.72,.23,.2],[.4,.12,.19],[.62,.68,.71]];
        foreach([1=>'1 Uitstekend',2=>'2 Goed',3=>'3 Redelijk',4=>'4 Matig',5=>'5 Slecht',6=>'6 Zeer slecht',7=>'Niet beoordeeld'] as $i=>$label){$n=$i===7?(int)($condition['unassessed_count']??0):(int)($counts[$i]??0);$pdf->text(42,$y+15,$label,9);$pdf->rectangle(164,$y,330*$n/$max,22,$palette[$i-1]);$pdf->text(510,$y+15,(string)$n,9,true);$y+=32;}$y+=16;
        $rows=[];foreach($elements as $e)$rows[]=[$e['code'].' '.$e['name'],($e['zone']??'').' / '.($e['discipline']??''),($e['condition_verified']??false)?(string)($e['condition_score']??'—'):'Onbevestigd',self::coverageLabel($e['inspection_coverage']??'not_inspected'),($e['inspection_date']??'').' / '.($e['inspector']??''),$e['norm_reference']??''];
        $table(['Bouwdeel','Locatie','Conditie','Dekking','Inspectie','Bron'],$rows,[126,86,59,80,85,75]);
        $paragraph('technical','Technische beoordeling');
        $newPage('03 / Gebrekenregistratie','defects');$paragraph('defects','Bevindingen en prioriteiten');$defects=array_values(array_filter($d['defects']??[],static fn(array $r):bool=>isset($map[$r['element_id']])));
        if($defects===[])$write('Geen gebreken geregistreerd in deze selectie. Inspectiedekking blijft afzonderlijk te beoordelen.');
        foreach($defects as $defect){if($y>610)$newPage('03 / Gebrekenregistratie · vervolg');$e=$map[$defect['element_id']];$write($e['code'].' · '.$e['name'],12,true);$write($defect['description'],11,true);$rows=[['Gebrekreferentie',$defect['code']??''],['Ernst / intensiteit',$defect['severity'].' / '.$defect['intensity']],['Omvang',self::extentDescription($defect,$e)],['Risico / uiterlijk',self::riskLabel($defect['risk']).' / '.($defect['latest_year']??'niet vastgelegd')],['Fotoreferentie',(string)($defect['photo_document_id']??'Geen gekoppelde foto')]];$table(['Beoordeling','Vastlegging'],array_merge($rows,self::policyDefectRows($d,$defect)),[165,346]);if(($defect['notes']??'')!=='')$write($defect['notes'],9);$linked=array_values(array_filter($d['measures']??[],static fn(array $m):bool=>($m['defect_id']??null)===$defect['id']&&(!isset($snapshot['scope']['allocation_key_id'])||($m['allocation_key_id']??null)===$snapshot['scope']['allocation_key_id'])));$write('Maatregelen: '.($linked===[]?'Nog niet gekoppeld':implode(' · ',array_column($linked,'description'))),9);
            $photo=self::defectPhoto($snapshot,$defect);
            if($photo!==null){
                if($photo['bytes']===null){$write('Foto: '.$photo['message'],9);}
                else {
                    $captionLines=$wrap($photo['caption'],90);$captionHeight=count($captionLines)*14+25;
                    if(750-$y-$captionHeight<150){$newPage('03 / Gebrekenregistratie · vervolg');$write($e['code'].' · '.$e['name'].' · foto bij gebrek '.(($defect['code']??'')!==''?$defect['code']:$defect['id']),11,true);}
                    $scale=min(511/$photo['width'],min(240,max(100,750-$y-$captionHeight))/$photo['height']);$imageWidth=$photo['width']*$scale;$imageHeight=$photo['height']*$scale;
                    $pdf->rectangle(42,$y,511,$imageHeight,$light);$pdf->jpeg($photo['bytes'],42+(511-$imageWidth)/2,$y,$imageWidth,$imageHeight);$y+=$imageHeight+15;
                    foreach($captionLines as $line){$pdf->text(42,$y,$line,9);$y+=14;}$pdf->coloredText(42,$y,'Gebouwfoto '.$photo['document_id'].' · beeld opgenomen in deze rapportversie',8,false,$grey);$y+=24;
                }
            }
        }
        $newPage('04 / Scenariovergelijking','scenarios');$write('Dezelfde technische basis, expliciete beleidskeuzes',13,true);$write('De inspectiegegevens wijzigen niet tussen scenario’s. Verschillen volgen uit de gekozen maatregelen, uitvoeringsjaren, budgetten en kostenfactoren.');$rows=[];foreach($snapshot['comparison']??[] as $c)$rows[]=[$c['name'],$money($c['summary']['total_cents']),$money($c['summary']['average_annual_cents']),($c['summary']['peak_year']??'—').' / '.$money($c['summary']['peak_cents']),self::contribution($c['summary']['required_annual_contribution_cents'],$rounding)];$table(['Scenario','Totaal','Gem. / jaar','Kostenpiek','Vaste storting'],$rows,[117,96,96,106,96]);
        $pdf->finishPage();$pdf->markPage('planning');
        self::yearMatrixPdf($pdf,OfficeMaintenanceYearMatrix::forPlan($d,$plan,array_replace($building,['revision'=>$snapshot['revision']??null])),'05 / Maatregelen en jaarplanning · '.($building['building_name']??'Gebouw'));
        $newPage('05 / Maatregelen en jaarplanning · detailstaat');$paragraph('planning','Onderhoudsstrategie');$rows=[];foreach($plan['occurrences'] as $r)$rows[]=[$r['year'],$map[$r['element_id']]['name']??$r['element_id'],$r['description'],$money($r['base_cents']),$money($r['total_cents'])];$table(['Jaar','Bouwdeel','Maatregel','Prijspeil','Geïndexeerd'],$rows,[40,108,175,94,94]);$decisions=self::decisionRows($snapshot);if($decisions!==[]){$write('Planjaarmotivatie en clusterbesluiten',13,true);$table(['Maatregel','Besluit en grondslag'],$decisions,[140,371]);}
        $newPage('06 / Verdeelsleutels en kostendragers','allocation');$write('Toerekening volgens de gekozen gewichten per maatregel. De kostenverdeling volgt de berekende raming; de afgeronde weergave kan optelverschillen tonen.');$rows=[];foreach($plan['allocations']??[] as $a)$rows[]=[$a['key_name'],$a['name'],$money($a['cents'])];$table(['Verdeelsleutel','Kostendrager','Bedrag'],$rows,[180,207,124]);$write('Nog niet toegerekend: '.$money($plan['unallocated_cents']??0),12,true);$write('Jaarplanning per kostendrager',13,true);$annual=[];foreach($plan['allocation_years']??[] as $a)$annual[]=[$a['year'],$a['key_name'],$a['name'],$money($a['cents'])];$table(['Jaar','Verdeelsleutel','Kostendrager','Jaarlast'],$annual,[42,161,194,114]);$write('Jaarlasten volgen de toegewezen onderhoudskosten. De reservering en het fonds blijven afzonderlijke berekeningen op gebouwniveau.',9);
        $wholeBuilding=($plan['fund_scope']??'whole_building')==='whole_building';
        if($wholeBuilding){$newPage('07 / Kapitalisatie en reservefonds','fund');
            $write('Benodigde vaste jaarstorting: '.self::contribution($summary['required_annual_contribution_cents'],$rounding),13,true);$write('Deze storting waarborgt het ingestelde minimumsaldo op ieder jaarultimo. Het onderstaande fonds volgt het daadwerkelijk ingestelde stortingspad.');self::pdfFundChart($pdf,$plan,42,$y,511,175);$y+=210;$rows=[];foreach($plan['years'] as $r)$rows[]=[$r['year'],$money($r['opening_balance_cents']),$money($r['contribution_cents']),$money($r['interest_cents']),$money($r['total_cents']),$money($r['closing_balance_cents'])];$table(['Jaar','Beginreserve','Storting','Rente','Onderhoud','Eindreserve'],$rows,[35,99,94,79,99,105]);
        }
        $newPage('Raming / Factoren en opbouw','factors');$write('Onderbouwde onderhoudsramingen',15,true);$write('Basisraming × scenariofactor × toepasselijke factoren. Indexering naar uitvoeringsjaar en btw worden daarna eenmaal toegepast. De bedragen hieronder zijn op vast prijspeil, vóór indexering en btw; herhaalde maatregelen staan één keer vermeld. Een streepje betekent dat de basis vóór factoren niet in deze historische versie is vastgelegd.');$factorRows=self::factorRows($d,$plan);if($factorRows===[])$write('Geen afzonderlijke factoren ingesteld.');else$table(['Factor','Toepassing','Factor','Status','Onderbouwing'],$factorRows,[90,122,82,75,142]);$table(['Maatregel / ramingsbron','Basisraming','Factor','Na factoren'],self::factorBreakdownRows($d,$plan),[236,95,85,95]);
        if(($plan['dmjop']['funding']??null)!==null){$newPage('DMJOP / RVO-subsidies en netto investering','subsidies');$table(['Onderwerp','Bedrag / status'],self::fundingTotals($plan['dmjop']['funding']),[255,256]);$details=self::fundingRows($plan['dmjop']['funding']);if($details!==[])$table(['Onderwerp','Vastlegging'],$details,[150,361]);$write('Potentiële en aangevraagde subsidies zijn onzeker. Fiscale aftrek is geen kasontvangst. Onderhoudsraming en reserve blijven ongewijzigd.');}
        if(($plan['dmjop']??null)!==null){$newPage('DMJOP / Verduurzaming en afschrijving','energy');$energy=$plan['dmjop']['energy']??null;
            if($energy!==null&&($energy['status']??'')==='assessed'){
                $v=(float)$energy['remaining_percent'];$max=max(100.0,$v);$write('Energieprestatie · percentage van de nulmeting',13,true);
                foreach([['Nulmeting',100.0],['Na maatregelen',$v]] as $i=>[$label,$value]){
                    $pdf->text(42,$y+15,$label,10,true);$pdf->rectangle(155,$y,280,22,$light);$pdf->rectangle(155,$y,280*$value/$max,22,$i===0?$grey:$teal);$pdf->text(447,$y+15,self::num($value,2).' %',10,true);$y+=35;
                }
                $write('Onzekerheidsmarge ± '.self::num($energy['uncertainty_percentage_points'],2).' procentpunt; geen gegarandeerd energieverbruik.',9);
            }
            $table(['Onderwerp','Vastlegging'],self::dmjopRows($plan['dmjop']),[157,354]);$assetRows=self::dmjopAssetRows($plan['dmjop']);if($assetRows!==[])$table(['Maatregel','Jaar','Beginboekwaarde','Afschrijving','Eindboekwaarde'],$assetRows,[175,42,98,98,98]);$write('Afschrijving staat los van onderhoudsuitgaven en reservefonds. Energieprestatie betreft het volledige gebouw en is geen gegarandeerd verbruik.');}
        $newPage(($wholeBuilding?'08':'07').' / Uitgangspunten en herleidbaarheid','sources');$paragraph('conclusion','Conclusie en vervolgadvies');$table(['Onderwerp','Uitgangspunt'],self::assumptions($snapshot),[157,354]);$write('NEN 2767 onderbouwt de technische conditieregistratie. Onderhoudsstrategie, financiële aannames en verdeelsleutels zijn afzonderlijke beleidskeuzes. Vastlegging van dit rapport is geen NEN-certificaat.',9);
        return $pdf->render();
    }

    /** Portfolio report keeps individual planning assumptions and never pools building reserves. */
    public static function portfolioPdf(array $context):string
    {
        $rounding=(int)($context['estimate_rounding_euros']??100);$money=static fn(mixed $value):string=>self::money($value,$rounding);
        $pdf=new OfficePdfWriter();$navy=[.055,.15,.23];$teal=[.02,.47,.47];$soft=[.94,.97,.98];$muted=[.4,.48,.54];$y=0.0;$chapter='';
        $scenario=['basis'=>'Technische basis','risico'=>'Risico eerst','spreiden'=>'Kosten spreiden','duurzaam'=>'Onderhoud en verbetering'][$context['scenario_id']??'basis']??'Geselecteerd scenario';
        $rows=$context['rows']??[];$matrix=OfficeMaintenanceYearMatrix::forPortfolio($context);$groups=array_column($matrix['groups'],null,'building_id');$years=[];foreach($matrix['years'] as $i=>$year)$years[]=['year'=>$year,'total_cents'=>$matrix['totals'][$i],'building_count'=>$matrix['coverage_counts'][$i]];$periodFiltered=(bool)($matrix['period']['filtered']??false);$ready=array_values(array_filter($rows,static fn(array $r):bool=>($r['revision']??0)>0&&is_array($r['plan']??null)));
        $firstYear=$years===[]?'—':(string)$years[0]['year'];$lastYear=$years===[]?'—':(string)$years[count($years)-1]['year'];
        $warningsFor=static fn(array $plan):array=>self::displayWarnings(array_values(array_filter($plan['warnings']??[],static fn(array $warning):bool=>!$periodFiltered||(!in_array($warning['code']??'',['funding_shortfall','partial_fund_scope','period_filter'],true)&&(!isset($warning['year'])||((int)$warning['year']>=(int)$firstYear&&(int)$warning['year']<=(int)$lastYear))))));
        $wrap=static function(string $text,int $limit):array {
            $lines=[];foreach(explode("\n",str_replace("\r",'', $text)) as $paragraph){$current='';foreach(preg_split('/\s+/u',trim($paragraph))?:[] as $word){while(mb_strlen($word)>$limit){if($current!==''){$lines[]=$current;$current='';}$lines[]=mb_substr($word,0,$limit);$word=mb_substr($word,$limit);}if($current!==''&&mb_strlen($current.' '.$word)>$limit){$lines[]=$current;$current=$word;}else$current=trim($current.' '.$word);}$lines[]=$current;}return $lines?:[''];
        };
        $newPage=static function(string $title)use($pdf,&$y,&$chapter,$context,$teal):void {
            $pdf->finishPage();$chapter=preg_replace('/(?: · vervolg)+$/u','',$title);$pdf->heading('Onderhoudsportefeuille',$chapter.(str_ends_with($title,' · vervolg')?' · vervolg':''));$pdf->rectangle(42,148,511,3,$teal);$y=176;
        };
        $write=static function(string $text,float $size=10,bool $bold=false)use($pdf,&$y,&$chapter,$newPage,$wrap):void {
            foreach($wrap($text,max(12,(int)floor(510/($size*.54)))) as $line){if($y>766-$size)$newPage($chapter.' · vervolg');$pdf->text(42,$y,$line,$size,$bold);$y+=$size+5;}$y+=6;
        };
        $table=static function(array $headers,array $data,array $widths)use($pdf,&$y,&$chapter,$newPage,$wrap,$soft,$navy):void {
            $header=static function()use($pdf,&$y,$headers,$widths,$navy):void{$pdf->rectangle(42,$y-11,511,25,$navy);$x=48;foreach($headers as $i=>$h){$pdf->coloredText($x,$y+4,(string)$h,8,true,[1,1,1]);$x+=$widths[$i];}$y+=29;};
            if($y>710)$newPage($chapter.' · vervolg');$header();
            foreach($data as $index=>$row){$cells=[];$max=1;foreach($row as $i=>$value){$cells[$i]=$wrap((string)$value,max(3,(int)floor(($widths[$i]-10)/4.3)));$max=max($max,count($cells[$i]));}$offset=0;
                while($offset<$max){$capacity=max(1,(int)floor((768-$y-12)/12));if($capacity<2){$newPage($chapter.' · vervolg');$header();$capacity=(int)floor((768-$y-12)/12);}$take=min($capacity,$max-$offset);$height=$take*12+8;if($index%2===0)$pdf->rectangle(42,$y-9,511,$height,$soft);$x=48;foreach($cells as $i=>$lines){for($n=0;$n<$take;$n++)if(isset($lines[$offset+$n]))$pdf->text($x,$y+$n*12,$lines[$offset+$n],8);$x+=$widths[$i];}$y+=$height;$offset+=$take;if($offset<$max){$newPage($chapter.' · vervolg');$header();}}
            }$y+=16;
        };
        $pdf->rectangle(0,0,595,355,$navy);$pdf->rectangle(42,72,48,5,$teal);$pdf->coloredText(42,108,'BREBO / COMPANYCONTROL',10,true,[.67,.88,.87]);$pdf->coloredText(42,163,'ONDERHOUDSPORTEFEUILLE',22,true,[1,1,1]);$pdf->coloredText(42,209,$scenario,18,false,[1,1,1]);$pdf->coloredText(42,246,$firstYear.' – '.$lastYear,13,false,[.8,.87,.91]);$pdf->coloredText(42,292,'Gebouwen, jaarlasten en inspectiedekking in één overzicht.',10,false,[.8,.87,.91]);
        $y=394;$chapter='Portefeuilleoverzicht';$write((string)($context['title']??'Portefeuillerapport onderhoud'),18,true);$write('Vervaardigd: '.($context['generated_at']??''),10);$write(count($rows).' geselecteerde gebouwen · '.count($ready).' met bruikbaar onderhoudsdossier',11,true);$write('Rapportperiode: '.$firstYear.'–'.$lastYear.($periodFiltered?' · gekozen tijdlijn':' · alle beschikbare planjaren'),11,true);$write('Totaal periode inclusief btw: '.$money($matrix['total_cents']),13,true);$write('Jaarplanning en gebouwtotalen zijn voor deze vergelijking genormaliseerd naar inclusief btw. Iedere onderhoudsplanning behoudt haar eigen prijspeil, kostenindex, volledige planhorizon en bronrevisie.');$write('Ontbrekende dossiers en jaren zijn niet onderzocht. Ze gelden niet als nul onderhoudsbehoefte. Reserves en benodigde stortingen blijven afzonderlijk per gebouw en worden niet samengevoegd.',10);
        $newPage('01 / Kosten door de jaren');$write('Jaarlijkse onderhoudslasten · inclusief btw',15,true);$write('De dekking geeft aan hoeveel geselecteerde gebouwen in dat jaar een opgeslagen plan hebben. Een jaartotaal met onvolledige dekking beschrijft alleen de beschikbare plannen.');self::pdfCostChart($pdf,$years,42,$y,511,150);$y+=185;$annual=[];foreach($years as $r)$annual[]=[$r['year'],$money($r['total_cents']),$r['building_count'].' / '.count($rows),$r['total_cents']===null?'Niet onderzocht':($r['building_count']<count($rows)?'Gedeeltelijke dekking':'Alle geselecteerde gebouwen')];if($annual===[])$write('Geen opgeslagen onderhoudsplannen met jaardekking beschikbaar.');else$table(['Jaar','Kosten incl. btw','Dekking','Toelichting'],$annual,[48,141,81,241]);
        self::yearMatrixPdf($pdf,$matrix,'02 / Onderhoudsportefeuille · '.$scenario);
        $newPage('02 / Onderhoud per gebouw');$write('Vergelijking op dezelfde btw-basis',15,true);$write('Kosten inclusief btw binnen de rapportperiode. De gemiddelde jaarlast deelt deze kosten door het aantal onderzochte jaren van het gebouw binnen deze selectie. De volledige planhorizon staat bij de uitgangspunten. Dit overzicht bevat geen gemiddelde NEN-conditiescore.');$buildingRows=[];
        foreach($rows as $row){$b=$row['building'];$p=$row['plan'];$s=$row['settings'];if(($row['revision']??0)===0||$p===null){$buildingRows[]=[$b['building_name'],'Niet vastgesteld','—','—','—',($row['error']??'')!==''?$row['error']:'Dossier ontbreekt'];continue;}$group=$groups[$b['id']]??[];$covered=array_keys(array_filter($group['coverage']??[]));$inclusive=$group['total_cents']??null;$periodLabel=$covered===[]?'Geen jaardekking':$matrix['years'][$covered[0]].'–'.$matrix['years'][$covered[count($covered)-1]];$buildingRows[]=[$b['building_name'],$periodLabel,$money($inclusive),$money($inclusive!==null&&$covered!==[]?(int)round($inclusive/count($covered)):null),$p['condition']['assessed_count'].' / '.$p['condition']['element_count'],'Revisie '.$row['revision'].' · '.count($warningsFor($p)).' signalen'];}
        if($buildingRows===[])$write('Geen toegankelijke gebouwen in de gekozen selectie.');else$table(['Gebouw','Jaardekking','Totaal periode','Gem. / jaar','Inspectie','Bron'],$buildingRows,[128,72,95,89,52,75]);
        if($ready!==[]){$newPage('03 / Gebouwuitgangspunten');$write('Prijspeil, risico’s en financieringskeuzes',15,true);$write($periodFiltered?'Het portefeuilletotaal gebruikt inclusief btw binnen de gekozen periode. Fondsbedragen worden niet aan deze tijdselectie toegerekend. De volledige planhorizon en bron blijven hieronder zichtbaar; het volledige gebouwrapport bevat de kapitalisatiestaat.':'Het portefeuilletotaal gebruikt inclusief btw. De vaste jaarstorting hieronder volgt de oorspronkelijke btw-keuze van het gebouw. Stortingen zijn daarom geen vergelijkbaar of optelbaar portefeuillebudget. Het onderhoudsdossier bevat de volledige kapitalisatiestaat.');
        foreach($ready as $row){$b=$row['building'];$p=$row['plan'];$s=$row['settings'];if($y>650)$newPage('03 / Gebouwuitgangspunten · vervolg');$write((string)$b['building_name'],13,true);$write(trim(($b['street_address']??'').' · '.($b['postal_code']??'').' '.($b['city']??'')),9);
            $details=[['Volledige planhorizon',$s['start_year'].'–'.($s['start_year']+$s['horizon']-1).' · dossierrevisie '.$row['revision']],['Prijspeil en kostenindex',(string)$s['price_year'].' · '.self::percentage($s['indexation_bps']).' per jaar'],['Btw-basis gebouw',($s['include_vat']?'Inclusief':'Exclusief').' btw voor de oorspronkelijke planning en fondsberekening'],['Conditieregistratie',($s['norm_part1']??'NEN 2767-1+C1:2019').' / '.($s['norm_part2']??'NEN 2767-2:2025')],['Inspectiedekking',$p['condition']['assessed_count'].' van '.$p['condition']['element_count'].' bouwdelen met bevestigde inspecteurscore']];if($periodFiltered)$details[]=['Fondsweergave','Alleen beschikbaar voor de volledige planperiode op gebouwniveau. Geen herstart van beginreserve bij de gekozen tijdselectie.'];else{$details[]=['Vaste jaarstorting nodig',self::contribution($p['summary']['required_annual_contribution_cents'],$rounding).' op oorspronkelijke btw-basis'];$details[]=['Fondsuitgangspunten','Beginreserve '.$money($s['opening_balance_cents']).'; minimumsaldo '.$money($s['minimum_balance_cents']).'; rente '.self::percentage($s['interest_bps'])];}$table(['Onderwerp','Uitgangspunt'],$details,[150,361]);$factorRows=self::factorRows($row['dossier']??[],$p);if($factorRows!==[]){$write('Factoren in de gebouwraming',11,true);$table(['Factor','Toepassing','Factor','Status','Onderbouwing'],$factorRows,[90,122,82,75,142]);}foreach($warningsFor($p) as $warning)$write('Aandachtspunt: '.($warning['message']??''),9);
        }
        }
        $newPage(($ready!==[]?'04':'03').' / Leeswijzer en verantwoording');$table(['Onderwerp','Toelichting'],[
            ['Selectie',count($rows).' toegankelijke gebouwen binnen de gekozen selectie; '.count($ready).' bruikbare opgeslagen dossiers.'],
            ['Scenario',$scenario.'. Een ontbrekend scenario wordt per gebouw getoond en niet stilzwijgend vervangen.'],
            ['Rapportperiode',$firstYear.'–'.$lastYear.'. Kosten en jaargemiddelden hebben uitsluitend betrekking op onderzochte jaren binnen deze periode.'],
            ['Ramingen','Indicatieve onderhoudsramingen afgerond op € '.self::num($rounding).'. Zichtbare regels kunnen daardoor optelverschillen tonen.'],
            ['Aggregatie','Som van geïndexeerde onderhoudskosten inclusief btw. Indexering is al in ieder gebouwplan toegepast; het portefeuillerapport indexeert niet opnieuw.'],
            ['Jaardekking','Aantal gebouwen met een opgeslagen planperiode die het betreffende jaar omvat. Niet-onderzochte jaren en ontbrekende dossiers worden niet als nul gepresenteerd.'],
            ['Vergelijkbaarheid','Gebouwen kunnen verschillende planperioden, prijspeiljaren en kostenindices hebben. Lees deze uitgangspunten mee bij beslissingen.'],
            ['Inspecties','Alleen door de inspecteur bevestigde scores tellen als beoordeeld. Het portefeuillerapport berekent geen geaggregeerde NEN-conditiescore.'],
            ['Financiering','Reservefondsen en benodigde stortingen blijven per gebouw gescheiden. Geen fonds van het ene gebouw wordt toegerekend aan kosten van een ander gebouw.'],
            ['Momentopname','Samengesteld op '.($context['generated_at']??'').'. Bronrevisies staan per gebouw vermeld. Dit overzicht is een export; definitieve gebouwrapporten worden afzonderlijk vastgelegd.'],
        ],[150,361]);$write('NEN 2767 onderbouwt de technische conditieregistratie. Onderhoudsstrategie, financiële aannames en verdeelsleutels blijven afzonderlijke beleidskeuzes. Dit rapport is geen NEN-certificaat.',9);
        return $pdf->render();
    }

    /** A traditional MJOP: one measure per horizontal row, including empty plan years. */
    public static function yearMatrixHtml(array $matrix,bool $showHeading=true):string
    {
        $rounding=(int)($matrix['estimate_rounding_euros']??100);$formatAmount=static fn(int $amount):string=>self::matrixAmount($amount,$rounding);
        $years=$matrix['years']??[];
        $heading=$showHeading?'<h3>MJOP · doorlopende jaarlijnen</h3>':'';
        if($years===[])return '<section class="mjop-matrix-print-section">'.$heading.'<p class="mjop-empty">Geen onderzochte planjaren beschikbaar voor een jaarmatrix.</p></section>';
        $rows=self::yearMatrixRows($matrix);$vat=self::matrixBasis($matrix);
        $table=static function(array $indexes)use($matrix,$years,$rows,$formatAmount):string {
            $h='<div class="mjop-year-matrix-wrap" tabindex="0" role="region" aria-label="Onderhoudsmatrix met horizontaal doorlopende planjaren"><table class="mjop-year-matrix"><thead><tr><th class="mjop-matrix-label" scope="col">Bouwdeel / maatregel</th>';
            foreach($indexes as $index)$h.='<th class="mjop-matrix-year" scope="col" data-year="'.(int)$years[$index].'">'.(int)$years[$index].'</th>';
            $h.='<th class="mjop-matrix-total" scope="col">Totaal periode</th></tr></thead><tbody>';
            foreach($rows as $row){$type=$row['type'];$class=match($type){'building_heading'=>'mjop-matrix-group','element_total','building_total'=>'mjop-matrix-subtotal','grand_total'=>'mjop-matrix-grand-total',default=>'mjop-matrix-measure'};
                $attrs=' data-row-type="'.self::h($type).'"';if(isset($row['measure_id']))$attrs.=' data-measure-id="'.self::h($row['measure_id']).'"';if(isset($row['building_id']))$attrs.=' data-building-id="'.self::h($row['building_id']).'"';
                $h.='<tr class="'.$class.'"'.$attrs.'>';
                if($type==='building_heading'){$h.='<th colspan="'.(count($indexes)+2).'" scope="rowgroup">'.self::h($row['label']).'<small class="mjop-matrix-meta">'.self::h($row['meta']).'</small></th></tr>';continue;}
                $h.='<th class="mjop-matrix-label" scope="row">';if($type==='measure')$h.='<small class="mjop-matrix-meta">'.self::h(trim(($row['element_code']??'').' · '.($row['element_name']??''))).'</small>';
                $h.='<span>'.self::h($row['label']).'</span>';if(($row['meta']??'')!=='')$h.='<small class="mjop-matrix-meta">'.self::h($row['meta']).'</small>';$h.='</th>';
                foreach($indexes as $index){$cents=$row['cells'][$index]??null;$unknown=$cents===null;$planned=(int)($row['occurrence_counts'][$index]??0)>0;$empty=$cents===0&&!$planned;$partial=$type==='grand_total'&&!($matrix['coverage_complete'][$index]??true)&&!$unknown;$state=$unknown?'unknown':($empty?'empty':'active');$value=$unknown?'n.o.':($empty&&$type==='measure'?'–':$formatAmount((int)$cents));$h.='<td class="mjop-matrix-year mjop-matrix-'.$state.'" data-year="'.(int)$years[$index].'" data-state="'.$state.'"'.(!$unknown?' data-cents="'.(int)$cents.'"':'').'>'.self::h($value).($partial?'<sup>*</sup>':'').'</td>';}
                $total=$row['total_cents']??null;$h.='<td class="mjop-matrix-total"'.($total!==null?' data-cents="'.(int)$total.'"':' data-state="unknown"').'>'.self::h($total===null?'n.o.':$formatAmount((int)$total)).'</td></tr>';
            }
            if(($matrix['is_portfolio']??false)===true){$h.='<tr class="mjop-matrix-coverage"><th class="mjop-matrix-label" scope="row">Dekking · gebouwen</th>';foreach($indexes as $index)$h.='<td class="mjop-matrix-year">'.(int)($matrix['coverage_counts'][$index]??0).' / '.(int)($matrix['building_count']??0).'</td>';$h.='<td class="mjop-matrix-total">'.(int)($matrix['building_count']??0).' geselecteerd</td></tr>';}
            return $h.'</tbody></table></div>';
        };
        $intro='<section class="mjop-matrix-print-section">'.$heading.'<p class="mjop-matrix-meta">'.self::h($vat).'. Eén maatregel per rij; uitvoeringskosten staan in het betreffende jaar. Alle tussenliggende jaren blijven zichtbaar.</p><p class="mjop-matrix-meta">– = geen uitvoering gepland · 0 = geen kosten of afgerond naar nul bij een geplande uitvoering · n.o. = niet onderzocht · * = bekende som bij onvolledige portefeuilledekking. Totaal periode telt uitsluitend de geselecteerde jaren, ook als deze over meerdere jaarblokken zijn verdeeld.</p>';
        $h=$intro.'<div class="mjop-matrix-screen">'.$table(array_keys($years)).'</div>';
        $printBlockSize=(int)ceil(count($years)/ceil(count($years)/15));
        foreach(array_chunk(array_keys($years),$printBlockSize) as $block=>$indexes)$h.='<div class="mjop-matrix-print"><h4>Doorlopende jaarlijnen · '.$years[$indexes[0]].'–'.$years[$indexes[count($indexes)-1]].'</h4>'.$table($indexes).'</div>';
        foreach($matrix['notes']??[] as $note)$h.='<p class="mjop-matrix-meta">'.self::h($note).'</p>';
        return $h.'</section>';
    }

    /** Flatten display groups using engine-owned measure and subtotal amounts. */
    private static function yearMatrixRows(array $matrix):array
    {
        $out=[];$years=$matrix['years']??[];$groups=$matrix['groups']??[];
        foreach($groups as $group){$status=$group['status']??'planned';$meta=($group['subtitle']??'');if($status!=='planned')$meta.=($meta!==''?' · ':'').($status==='missing_scenario'?'Scenario ontbreekt; jaren niet onderzocht':'Onderhoudsdossier ontbreekt; jaren niet onderzocht');else{$meta.=($meta!==''?' · ':'').($group['scenario_name']??'');if(($group['revision']??null)!==null)$meta.=' · revisie '.$group['revision'];$meta.=' · planhorizon '.($group['period_start']??'').'–'.($group['period_end']??'');}$out[]=['type'=>'building_heading','building_id'=>$group['building_id']??null,'label'=>$group['title']??'Gebouw','meta'=>trim($meta,' ·')];
            $byElement=[];foreach($group['rows']??[] as $row)$byElement[(string)$row['element_id']][]=$row;$totals=array_column($group['element_totals']??[],null,'element_id');
            foreach($byElement as $elementId=>$measureRows){foreach($measureRows as $row){$meta=self::num((float)($row['quantity']??0),2).' '.($row['unit']??'').' · '.((int)($row['cycle_years']??0)>0?'cyclus '.$row['cycle_years'].' jaar':'eenmalig');if(($row['condition_score']??null)!==null)$meta.=' · conditie '.$row['condition_score'];if(($row['zone']??'')!=='')$meta.=' · '.$row['zone'];if(($row['allocation_key_name']??'')!=='')$meta.=' · sleutel '.$row['allocation_key_name'];if(($row['is_share']??false)&&($row['member_name']??'')!=='')$meta.=' · aandeel '.$row['member_name'];$out[]=array_replace($row,['type'=>'measure','label'=>$row['description'],'meta'=>$meta]);}
                if(isset($totals[$elementId])){$total=$totals[$elementId];$out[]=array_replace($total,['type'=>'element_total','building_id'=>$group['building_id']??null,'label'=>'Subtotaal '.trim(($total['element_code']??'').' · '.($total['element_name']??'')),'meta'=>'']);}
            }
            if(($matrix['is_portfolio']??false)||count($groups)>1||$status!=='planned')$out[]=['type'=>'building_total','building_id'=>$group['building_id']??null,'label'=>'Totaal '.($group['title']??'gebouw'),'meta'=>'','cells'=>$group['totals']??array_fill(0,count($years),null),'total_cents'=>$group['total_cents']??null];
        }
        $scope=$matrix['scope']??[];$grandLabel=($matrix['is_portfolio']??false)?'JAARTOTAAL PORTEFEUILLE':(isset($scope['member_id'])||isset($matrix['scope_labels']['member_id'])?'JAARTOTAAL KOSTENAANDEEL':($scope!==[]||($matrix['scope_labels']??[])!==[]?'JAARTOTAAL SELECTIE':'JAARTOTAAL GEBOUW'));
        $out[]=['type'=>'grand_total','label'=>$grandLabel,'meta'=>'','cells'=>$matrix['totals']??array_fill(0,count($years),null),'total_cents'=>$matrix['total_cents']??null];
        return $out;
    }

    private static function matrixBasis(array $matrix):string
    {
        $vat=($matrix['amount_basis']??'plan')==='including_vat'||($matrix['include_vat']??false)?'inclusief btw':'exclusief btw';
        $basis='Ramingen in € · afgerond op '.self::num($matrix['estimate_rounding_euros']??100).' · '.$vat.' · geïndexeerd naar uitvoeringsjaar';
        $years=$matrix['years']??[];if($years!==[])$basis.=' · periode '.$years[0].'–'.$years[count($years)-1];
        if(isset($matrix['scope_labels']['member_id']))$basis.=' · aandeel '.$matrix['scope_labels']['member_id'];
        return $basis;
    }
    private static function matrixAmount(int $cents,int $rounding=100):string{$step=in_array($rounding,[1,100,1000],true)?$rounding:100;return number_format(round($cents/(100*$step),0,PHP_ROUND_HALF_UP)*$step,0,',','.');}
    private static function matrixMoneyWidth(string $text,float $font=9):float
    {
        $width=0.0;foreach(str_split($text) as $char)$width+=ctype_digit($char)?.556:(in_array($char,['.',',',' '],true)?.278:.56);return $width*$font;
    }

    /** A3 landscape matrix pages, split into consecutive readable year blocks. */
    private static function yearMatrixPdf(OfficePdfWriter $pdf,array $matrix,string $title):void
    {
        $rounding=(int)($matrix['estimate_rounding_euros']??100);$formatAmount=static fn(int $amount):string=>self::matrixAmount($amount,$rounding);
        $years=$matrix['years']??[];if($years===[])return;$rows=self::yearMatrixRows($matrix);$navy=[.055,.15,.23];$teal=[.02,.47,.47];$soft=[.94,.97,.98];$grid=[.82,.88,.90];$muted=[.38,.47,.53];$left=42.0;$width=1107.0;$labelWidth=245.0;$totalWidth=82.0;
        foreach($rows as $row)if(($row['total_cents']??null)!==null)$totalWidth=max($totalWidth,ceil(self::matrixMoneyWidth($formatAmount((int)$row['total_cents']))+10));
        $maxCellWidth=51.0;foreach($rows as $row)foreach($row['cells']??[] as $value)if($value!==null)$maxCellWidth=max($maxCellWidth,ceil(self::matrixMoneyWidth($formatAmount((int)$value))+6));
        $columns=max(1,min(15,(int)floor(($width-$labelWidth-$totalWidth)/$maxCellWidth)));$blockSize=(int)ceil(count($years)/ceil(count($years)/$columns));$blocks=array_chunk(array_keys($years),$blockSize);
        $wrap=static function(string $text,int $limit):array{$lines=[];foreach(explode("\n",str_replace("\r",'', $text)) as $paragraph){$current='';foreach(preg_split('/\s+/u',trim($paragraph))?:[] as $word){while(mb_strlen($word)>$limit){if($current!==''){$lines[]=$current;$current='';}$lines[]=mb_substr($word,0,$limit);$word=mb_substr($word,$limit);}if($current!==''&&mb_strlen($current.' '.$word)>$limit){$lines[]=$current;$current=$word;}else$current=trim($current.' '.$word);}$lines[]=$current;}return $lines?:[''];};
        $clip=static fn(string $text,int $max):string=>mb_strlen($text)>$max?mb_substr($text,0,$max-1).'…':$text;
        foreach($rows as &$row){$type=$row['type'];if($type==='building_heading'){$row['_height']=34.0;continue;}if($type==='measure'){$row['_lines']=array_merge($wrap($clip(trim(($row['element_code']??'').' · '.($row['element_name']??'')),130),46),$wrap($clip((string)$row['label'],250),46),$wrap($clip((string)($row['meta']??''),200),46));}else{$label=(string)$row['label'];if($type==='grand_total'&&($matrix['is_portfolio']??false)&&in_array(false,$matrix['coverage_complete']??[],true))$label.=' *';$row['_lines']=$wrap($clip($label,180),46);}$row['_height']=max(27,count($row['_lines'])*11.5+12);}unset($row);
        foreach($blocks as $blockNo=>$indexes){$cellWidth=($width-$labelWidth-$totalWidth)/count($indexes);$y=0.0;$currentGroup=null;$first=$years[$indexes[0]];$last=$years[$indexes[count($indexes)-1]];
            $footer=static function()use($pdf,$blockNo,$blocks,$first,$last,$muted):void{$pdf->text(42,765,'– geen uitvoering gepland   0 geen kosten of afgerond naar nul   n.o. niet onderzocht   * jaartotaal omvat uitsluitend bekende portefeuillebedragen.',9);$pdf->coloredText(42,782,'Jaarblok '.($blockNo+1).' / '.count($blocks).' · '.$first.'–'.$last.' · Totaal periode = alle geselecteerde jaarblokken. Volledige omschrijvingen staan in de detailstaat.',9,false,$muted);};
            $startPage=static function()use($pdf,&$y,$title,$first,$last,$blockNo,$blocks,$matrix,$left,$width,$labelWidth,$totalWidth,$cellWidth,$indexes,$years,$navy,$teal,$clip):void{
                $pdf->setPageFormat('a3-landscape');$pdf->heading('MJOP · doorlopende jaarlijnen',$clip($title,125).' · '.$first.'–'.$last.' · blok '.($blockNo+1).'/'.count($blocks));$pdf->coloredText(42,161,self::matrixBasis($matrix),9,false,$teal);$pdf->rectangle($left,176,$width,31,$navy);$pdf->coloredText($left+7,196,'Bouwdeel / maatregel / hoeveelheid / cyclus',9,true,[1,1,1]);$x=$left+$labelWidth;foreach($indexes as $index){$pdf->coloredText($x+($cellWidth-21)/2,196,(string)$years[$index],10,true,[1,1,1]);$x+=$cellWidth;}$pdf->coloredText($x+7,196,'Totaal periode',9,true,[1,1,1]);$y=207;
            };
            $groupRow=static function(array $row)use($pdf,&$y,$left,$width,$teal,$soft,$clip):void{$pdf->rectangle($left,$y,$width,34,$soft);$pdf->coloredText($left+7,$y+13,$clip((string)$row['label'],115),10,true,$teal);$pdf->coloredText($left+7,$y+27,$clip((string)($row['meta']??''),180),9,false,[.38,.47,.53]);$pdf->line($left,$y+34,$left+$width,$y+34,[.74,.83,.86]);$y+=34;};
            $startPage();
            foreach($rows as $index=>$row){$type=$row['type'];if($type==='building_heading'){$remaining=($matrix['is_portfolio']??false)?25:0;for($r=$index;$r<count($rows);$r++)$remaining+=$rows[$r]['_height'];$minimum=34+($rows[$index+1]['_height']??0);if($y+$minimum>741||($y>207&&$remaining<=534&&$y+$remaining>741)){$footer();$startPage();}$currentGroup=$row;$groupRow($row);continue;}
                $lines=$row['_lines'];$height=$row['_height'];$reserve=0;for($r=$index+1;$r<count($rows)&&in_array($rows[$r]['type'],['element_total','building_total','grand_total'],true);$r++){$reserve+=$rows[$r]['_height'];if($rows[$r]['type']==='grand_total'&&($matrix['is_portfolio']??false))$reserve+=25;}if($type==='grand_total'&&($matrix['is_portfolio']??false))$reserve=25;
                if($y+$height+$reserve>741){$footer();$startPage();if($currentGroup!==null&&$type!=='grand_total')$groupRow($currentGroup);}
                $bold=$type!=='measure';$fill=$type==='grand_total'?$navy:($bold?[.88,.94,.95]:[1,1,1]);$ink=$type==='grand_total'?[1,1,1]:$navy;$pdf->rectangle($left,$y,$width,$height,$fill);
                foreach($lines as $line=>$text)$pdf->coloredText($left+7,$y+14+$line*11.5,$text,9,$bold,$ink);
                $x=$left+$labelWidth;$pdf->line($x,$y,$x,$y+$height,$grid,.5);
                foreach($indexes as $col){$cents=$row['cells'][$col]??null;$unknown=$cents===null;$planned=(int)($row['occurrence_counts'][$col]??0)>0;$active=$cents!==null&&($cents!==0||$planned);$value=$unknown?'n.o.':($cents===0&&!$planned&&$type==='measure'?'–':$formatAmount((int)$cents));
                    if(!$bold&&($active||$unknown))$pdf->rectangle($x,$y,$cellWidth,$height,$unknown?[.96,.96,.96]:[.91,.97,.96]);$textWidth=self::matrixMoneyWidth($value,9);$pdf->coloredText($x+$cellWidth-4-$textWidth,$y+16,$value,9,$bold,$unknown?[.48,.5,.52]:$ink);$pdf->line($x+$cellWidth,$y,$x+$cellWidth,$y+$height,$grid,.5);$x+=$cellWidth;
                }
                $total=$row['total_cents']??null;$value=$total===null?'n.o.':$formatAmount((int)$total);$pdf->coloredText($x+$totalWidth-5-self::matrixMoneyWidth($value),$y+16,$value,9,true,$total===null?[.48,.5,.52]:$ink);$pdf->line($left,$y+$height,$left+$width,$y+$height,$grid,.5);$pdf->line($left,$y,$left,$y+$height,$grid,.5);$pdf->line($left+$width,$y,$left+$width,$y+$height,$grid,.5);$y+=$height;
            }
            if(($matrix['is_portfolio']??false)===true){if($y+27>741){$footer();$startPage();}$pdf->rectangle($left,$y,$width,25,$soft);$pdf->text($left+7,$y+16,'Planjaardekking · aantal gebouwen',9);$x=$left+$labelWidth;foreach($indexes as $col){$value=(int)($matrix['coverage_counts'][$col]??0).' / '.(int)($matrix['building_count']??0);$pdf->text($x+4,$y+16,$value,9);$x+=$cellWidth;}$y+=25;}
            $footer();
        }
        $pdf->setPageFormat('a4-portrait');
    }

    private static function pdfCostChart(OfficePdfWriter $pdf,array $years,float $x,float $y,float $w,float $h):void
    {
        if($years===[])return;$known=array_values(array_filter($years,static fn(array $row):bool=>($row['total_cents']??null)!==null));if($known===[]){$pdf->rectangle($x,$y,$w,min($h,100),[.95,.97,.98]);$pdf->text($x+12,$y+35,'Geen onderzochte kosten beschikbaar voor deze periode.',10);$pdf->text($x+12,$y+57,'Onbekende jaren zijn geen nulraming.',9);return;}$hasUnknown=count($known)!==count($years);$left=$x+45;$cw=$w-49;$height=$h-30;$max=max(1,...array_map(static fn(array $r):int=>(int)$r['total_cents'],$known));$step=$cw/count($years);
        for($i=0;$i<=4;$i++){$py=$y+$height-$height*$i/4;$pdf->line($left,$py,$x+$w,$py);$pdf->text($x,$py+3,self::compactMoney($max*$i/4),7);}
        foreach($years as $i=>$row){$barX=$left+($i+.15)*$step;$barWidth=max(.5,$step*.7);if(($row['total_cents']??null)===null){$pdf->rectangle($barX,$y+$height-9,$barWidth,9,[.9,.93,.95]);for($stripe=0;$stripe+5<=$barWidth;$stripe+=7)$pdf->line($barX+$stripe,$y+$height,$barX+$stripe+5,$y+$height-9,[.55,.65,.7],.7);if($step>=23)$pdf->text($left+($i+.5)*$step-6,$y+$height-14,'n.o.',7);}else{$bar=$height*$row['total_cents']/$max;$pdf->rectangle($barX,$y+$height-$bar,$barWidth,$bar,[.02,.47,.47]);}if($i%max(1,(int)ceil(count($years)/9))===0||$i===count($years)-1)$pdf->text($left+($i+.05)*$step,$y+$height+16,(string)$row['year'],7);}
        if($hasUnknown)$pdf->text($left,$y+$height+29,'Gearceerd / n.o. = niet onderzocht; geen nulraming.',7);
    }
    private static function pdfFundChart(OfficePdfWriter $pdf,array $plan,float $x,float $y,float $w,float $h):void
    {
        $years=$plan['years'];if($years===[])return;$v=array_column($years,'closing_balance_cents');$minimum=(int)($plan['settings']['minimum_balance_cents']??0);$lo=min(0,...$v);$hi=max(1,$minimum,...$v);$left=$x+45;$cw=$w-49;$height=$h-25;$py=static fn(float $n):float=>$y+$height-($n-$lo)/($hi-$lo)*$height;
        for($i=0;$i<=4;$i++){$n=$lo+($hi-$lo)*$i/4;$pdf->line($left,$py($n),$x+$w,$py($n));$pdf->text($x,$py($n)+3,self::compactMoney($n),7);}$pdf->line($left,$py($minimum),$x+$w,$py($minimum),[.79,.44,.17],1);
        $last=null;foreach($years as $i=>$row){$px=$left+$cw*($i+.5)/count($years);$cy=$py((float)$row['closing_balance_cents']);if($last!==null)$pdf->line($last[0],$last[1],$px,$cy,[.02,.47,.47],2);$pdf->rectangle($px-1.6,$cy-1.6,3.2,3.2,$row['closing_balance_cents']<$minimum?[.75,.2,.2]:[.02,.47,.47]);$last=[$px,$cy];if($i%max(1,(int)ceil(count($years)/9))===0||$i===count($years)-1)$pdf->text($px-7,$y+$height+16,(string)$row['year'],7);}
    }
}
