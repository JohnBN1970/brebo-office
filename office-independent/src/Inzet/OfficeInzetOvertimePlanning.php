<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

require_once __DIR__.'/OfficeInzetOvertimeAction.php';
require_once __DIR__.'/OfficeInzetManageablePeopleRepository.php';
require_once __DIR__.'/OfficeInzetCalendar.php';

/** The existing weekplanning remains the work surface. No hours are approved here. */
final class OfficeInzetOvertimePlanning
{
    public static function render(PDO $db,string $actor,string $session,string $secret,array $projects,int $year,int $week,array $query,?DateTimeImmutable $now=null): string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $q=$db->prepare("SELECT m.project_id FROM office_project_memberships m JOIN office_operator_accounts a ON a.id=m.operator_id WHERE m.operator_id=? AND m.permission='manage' AND a.active=1");
        $q->execute([$actor]);$managed=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        $choices=[];
        foreach($projects as $p)if(in_array((int)$p['id'],$managed,true))$choices[(int)$p['id']]=(string)$p['title'];
        if(!$choices)return '';
        $requested=filter_var($query['overtime_project']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $project=is_int($requested)&&isset($choices[$requested])?$requested:(int)array_key_first($choices);
        $monday=OfficeInzetCalendar::monday($year,$week);
        $days=[];
        for($i=0;$i<7;$i++)$days[]=$monday->modify('+'.$i.' days')->format('Y-m-d');
        $now=($now??new DateTimeImmutable('now',new DateTimeZone('Europe/Brussels')))->setTimezone(new DateTimeZone('Europe/Brussels'));
        $date=is_string($query['overtime_day']??null)&&in_array($query['overtime_day'],$days,true)?$query['overtime_day']:(in_array($now->format('Y-m-d'),$days,true)?$now->format('Y-m-d'):$days[0]);
        $day=new DateTimeImmutable($date,new DateTimeZone('Europe/Brussels'));
        $window=OfficeInzetLiveClock::dayWindow($day);
        $people=(new OfficeInzetManageablePeopleRepository($db))->listForOperator($actor,$project);
        $rows=OfficeInzetOvertimeGrants::listForPlanning($db,$project,$date,$date,[$project],$actor);
        $history=OfficeInzetOvertimeGrants::historyForPlanning($db,$project,$date,$actor);
        $token=OfficeInzetOvertimeAction::token($session,$secret);
        $revisions=[];$names=[];
        foreach($people as $person)$names[(int)$person['id']]=(string)$person['display_name'];
        foreach($rows as $row)$revisions[$row['scope']][(int)$row['person_id']]=(int)$row['revision'];
        $out='<section id="overwerk" class="project-panel"><h3>Overwerk vooraf vrijgeven</h3><p>Dagvenster '.$e($window['start_label']).'–'.$e($window['end_label']).'. Alleen geldige OnSite-registraties tellen; dit is geen urengoedkeuring. Een individuele vrijgave gaat vóór de ploegvrijgave.</p>';
        $out.='<form method="get" action="/office-test/projecten" class="inzet-shift-picker"><input type="hidden" name="view" value="inzet"><input type="hidden" name="tab" value="planning"><input type="hidden" name="year" value="'.$year.'"><input type="hidden" name="week" value="'.$week.'"><label>Project <select name="overtime_project">';
        foreach($choices as $id=>$name)$out.='<option value="'.$id.'"'.($project===$id?' selected':'').'>'.$e($name).'</option>';
        $out.='</select></label><label>Werkdatum <select name="overtime_day">';
        foreach($days as $d)$out.='<option value="'.$e($d).'"'.($d===$date?' selected':'').'>'.$e($d).'</option>';
        $out.='</select></label><button type="submit">Tonen</button></form>';
        $hidden=static fn(string $scope,string $operation):string=>'<input type="hidden" name="csrf_token" value="'.$e($token).'"><input type="hidden" name="project_id" value="'.$project.'"><input type="hidden" name="work_date" value="'.$e($date).'"><input type="hidden" name="scope" value="'.$e($scope).'"><input type="hidden" name="overtime_action" value="'.$operation.'">';
        $formStart='<form method="post" action="/office-test/inzet/overwerk" class="inzet-shift-picker">';
        if($now->getTimestamp()>=$window['end']){
            $out.='<p>Het standaard dagvenster is verstreken. Geen nieuwe vrijgave achteraf.</p>';
        }elseif(!$people){
            $out.='<p>Geen actieve medewerkers in deze projectploeg.</p>';
        }else{
            foreach(['team'=>'Ploegvrijgave','individual'=>'Individuele vrijgave'] as $scope=>$label){
                $out.='<details><summary>'.$label.'</summary>'.$formStart.$hidden($scope,'grant').'<fieldset><legend>Medewerkers</legend>';
                if($scope==='individual')$out.='<label>Medewerker <select name="person_ids[]" required><option value="">Kies medewerker</option>';
                foreach($names as $person=>$name){
                    if($scope==='team')$out.='<label><input type="checkbox" name="person_ids[]" value="'.$person.'"> '.$e($name).'</label>';
                    else $out.='<option value="'.$person.'">'.$e($name).'</option>';
                }
                if($scope==='individual')$out.='</select></label>';
                foreach($names as $person=>$name)$out.='<input type="hidden" name="revisions['.$person.']" value="'.($revisions[$scope][$person]??0).'">';
                $out.='</fieldset><label>Vrijgeven tot <input type="time" name="end_time" required></label><label>Reden <input name="reason" maxlength="500" required></label><button type="submit">Vrijgave opslaan</button></form></details>';
            }
        }
        $out.='<h4>Vrijgaven op '.$e($date).'</h4>';
        if(!$rows)$out.='<p>Geen vrijgaven geregistreerd.</p>';
        foreach($rows as $row){
            $person=(int)$row['person_id'];$scope=(string)$row['scope'];$revoked=$row['revoked_at']!==null;
            $out.='<details><summary>'.$e($names[$person]??('Medewerker #'.$person)).' · '.$e($scope==='team'?'Ploeg':'Individueel').' · '.$e($row['end_time']).' · '.($revoked?'Ingetrokken':'Actief').'</summary><p>Revisie '.$e($row['revision']).' · Verantwoordelijke '.$e($row['actor']).' · '.$e($row['reason']).'</p>';
            if(!$revoked)$out.=$formStart.$hidden($scope,'revoke').'<input type="hidden" name="person_id" value="'.$person.'"><input type="hidden" name="revision" value="'.(int)$row['revision'].'"><label>Reden intrekking <input name="reason" maxlength="500" required></label><button type="submit">Vrijgave intrekken</button></form>';
            $out.='</details>';
        }
        $out.='<details><summary>Wijzigingshistorie (laatste 100)</summary><div class="project-table-scroll"><table><thead><tr><th>Tijd</th><th>Medewerker</th><th>Actie</th><th>Scope</th><th>Tot</th><th>Verantwoordelijke</th><th>Reden</th><th>Revisie</th></tr></thead><tbody>';
        foreach($history as $row)$out.='<tr><td>'.$e($row['created_at']).'</td><td>'.$e($names[(int)$row['person_id']]??('Medewerker #'.$row['person_id'])).'</td><td>'.$e($row['action']==='revoke'?'Intrekking':'Vrijgave').'</td><td>'.$e($row['scope']==='team'?'Ploeg':'Individueel').'</td><td>'.$e($row['end_time']).'</td><td>'.$e($row['actor']).'</td><td>'.$e($row['reason']).'</td><td>'.$e($row['revision']).'</td></tr>';
        return $out.'</tbody></table></div></details></section>';
    }
}
