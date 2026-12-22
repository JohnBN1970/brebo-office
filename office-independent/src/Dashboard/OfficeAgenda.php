<?php
declare(strict_types=1);
namespace Brebo\Office\Dashboard;

use DateTimeImmutable as Date;
use DateTimeZone as Zone;
use DomainException;
use PDO;

final class OfficeAgenda
{
    private const CURRENT = 'SELECT v.* FROM office_calendar_versions v WHERE NOT EXISTS
        (SELECT 1 FROM office_calendar_versions n WHERE n.event_key=v.event_key AND n.revision>v.revision)';
    private const TEAM = "SELECT DISTINCT p.id,p.display_name FROM office_inzet_people p
        JOIN office_inzet_project_team t ON t.person_id=p.id
        JOIN office_project_memberships m ON m.project_id=t.project_id
        JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
        WHERE p.active=1 AND m.permission IN ('read','manage') AND m.operator_id=?";
    private Zone $zone;
    private int $person;
    private string $token;

    public static function enabled(PDO $db): bool
    {
        if (getenv('OFFICE_BASE_PATH')!=='/office-test') return false;
        if(PHP_SAPI==='cli-server' && ($_SERVER['SERVER_ADDR']??'127.0.0.1')==='127.0.0.1'
            && ($_SERVER['REMOTE_ADDR']??'')==='127.0.0.1' && getenv('OFFICE_AGENDA_HTTP_FIXTURE')==='isolated'
            && $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')
            return (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='office_calendar_versions'")->fetchColumn();
        if(($_SERVER['HTTP_HOST']??'')!=='office-test.brebobv.nl') return false;
        return $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            && $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
                AND DATABASE()='brebo_office_test' AND table_name='office_calendar_versions'")->fetchColumn()==1;
    }

    private function rows(string $sql,array $args=[]): array
    {
        $q=$this->db->prepare($sql);
        $q->execute($args);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function __construct(private PDO $db,private object $user)
    {
        $this->zone=new Zone('Europe/Amsterdam');
        $secret=(string)getenv('OFFICE_TEST_INZET_CSRF_SECRET');
        $this->token=strlen($secret)>=32 && $user->sessionId!==''
            ?hash_hmac('sha256','office-agenda:v1:'.$user->sessionId,$secret):'';
        $ids=$this->rows('SELECT p.id FROM office_account_personnel_links l JOIN office_inzet_people p ON p.id=l.person_id AND p.active=1 WHERE l.operator_id=?',[$user->operatorId]);
        $this->person=count($ids)===1?(int)$ids[0]['id']:0;
    }

    private function contexts(): array
    {
        $options=['none:0'=>'Losse afspraak'];
        foreach($this->rows("SELECT p.id,p.title FROM office_projects p JOIN office_project_memberships m ON m.project_id=p.id
            WHERE m.operator_id=? AND m.permission IN ('read','manage') ORDER BY p.title",[$this->user->operatorId]) as $p)
            $options['project:'.$p['id']]='Project · '.$p['title'];
        if($this->user->canEditCrm){
            foreach($this->rows('SELECT id,title FROM office_crm_opportunities ORDER BY title') as $d)
                $options['deal:'.$d['id']]='Deal · '.$d['title'];
            foreach($this->rows('SELECT id,display_name FROM office_crm_relations ORDER BY display_name') as $r)
                $options['relation:'.$r['id']]='Relatie · '.$r['display_name'];
        }
        return $options;
    }

    private function team(string $context): array
    {
        $project=str_starts_with($context,'project:');
        $args=[$this->user->operatorId];
        if($project)$args[]=substr($context,8);
        $team=array_column($this->rows(self::TEAM.($project?' AND t.project_id=?':'').' ORDER BY p.display_name',$args),'display_name','id');
        if(!$project && $this->person && !isset($team[$this->person]))$team[$this->person]='Ikzelf';
        return $team;
    }

    private function mayPublish(string $context,bool $lock=false): bool
    {
        if(!str_starts_with($context,'project:'))return false;
        $suffix=$lock && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        return (bool)$this->rows("SELECT 1 FROM office_project_memberships m
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE m.project_id=? AND m.operator_id=? AND m.permission='manage'".$suffix,
            [substr($context,8),$this->user->operatorId]);
    }

    public static function time(string $value): Date
    {
        $date=Date::createFromFormat('!Y-m-d\TH:i',$value,new Zone('Europe/Amsterdam'));
        if(!$date || $date->format('Y-m-d\TH:i')!==$value || (int)$date->format('Y')<2020 || (int)$date->format('Y')>2100)
            throw new DomainException('Controleer datum en tijd.');
        return $date;
    }

    private static function utc(Date $date): string
    {
        return $date->setTimezone(new Zone('UTC'))->format('Y-m-d H:i:s');
    }

    public function save(array $post): string
    {
        if($this->token==='' || !hash_equals($this->token,(string)($post['token']??'')))throw new DomainException('Ververs de agenda.');
        $key=(string)$post['event'];
        if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new DomainException('Ongeldige afspraak.');
        $this->db->beginTransaction();
        try {
            $mysql=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
            if(!$this->rows('SELECT id FROM office_operator_accounts WHERE id=? AND active=1'.($mysql?' FOR UPDATE':''),[$this->user->operatorId]))
                throw new DomainException('Account niet actief.');
            $since=$mysql?'CURRENT_TIMESTAMP - INTERVAL 24 HOUR':"datetime('now','-1 day')";
            $writes=$this->rows("SELECT COUNT(*) AS n FROM office_calendar_versions WHERE changed_by=? AND recorded_at>=$since",[$this->user->operatorId]);
            if((int)$writes[0]['n']>=100)throw new DomainException('Daglimiet van 100 agendawijzigingen bereikt.');
            $old=$this->rows(self::CURRENT.' AND v.event_key=?'.($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[$key])[0]??null;
            $reply=$old && isset($post['reply']);
            if(($old && ((!$reply && (string)$old['organizer']!==$this->user->operatorId) || $old['cancelled']))
              || (string)($old['revision']??0)!==(string)$post['rev'])throw new DomainException('Afspraak gewijzigd. Ververs de agenda.');
            $cancel=!$reply && $old && isset($post['cancel']);
            $responses=[];
            $sharedWrite=0;
            if($cancel || $reply){
                $responses=json_decode($old['responses'],true,512,JSON_THROW_ON_ERROR);
                if($reply){
                    if(!$this->person || !in_array($post['reply'],['yes','no'],true)
                        || !in_array($this->person,json_decode($old['people'],true),true)
                        || ($old['context_type']==='project' && !isset($this->team('project:'.$old['context_id'])[$this->person])))
                        throw new DomainException('Geen geldige uitnodiging.');
                    $responses[$this->person]=$post['reply'];
                }
                $data=[$old['subject'],$old['starts_at'],$old['ends_at'],$old['context_type'],$old['context_id'],$old['visibility'],$old['people']];
                $day=(new Date($old['starts_at'],new Zone('UTC')))->setTimezone($this->zone);
            }else{
                $context=(string)$post['context'];
                $visibility=(string)$post['visibility'];
                $subject=trim((string)$post['subject']);
                $day=self::time((string)$post['start']);
                $end=self::time((string)$post['end']);
                if(!isset($this->contexts()[$context]) || !in_array($visibility,['private','invited','team'],true)
                    || ($visibility==='team'&&!$this->mayPublish($context,true))
                    || !preg_match('/^.{1,160}$/uD',$subject) || $end<=$day || $end->getTimestamp()-$day->getTimestamp()>86400)
                    throw new DomainException('Controleer onderwerp, koppeling en tijden (maximaal 24 uur).');
                $people=array_values(array_unique(array_map('intval',$post['people']??[])));
                if(array_diff($people,array_keys($this->team($context))) || ($visibility==='private' && array_diff($people,[$this->person])))
                    throw new DomainException('Controleer de deelnemers. Privé is alleen voor jezelf.');
                if(count($people)>50)throw new DomainException('Kies maximaal 50 deelnemers.');
                if(array_diff($people,[$this->person]) || $visibility==='team'){
                    $sharedWrite=1;

                    $volume=$this->rows("SELECT COUNT(*) AS n FROM office_calendar_versions
                        WHERE organizer=? AND shared_write=1 AND recorded_at>=$since",[$this->user->operatorId]);
                    if((int)$volume[0]['n']>=20)throw new DomainException('Daglimiet voor gedeelde afspraken bereikt.');
                }
                if(in_array($this->person,$people,true))$responses[$this->person]='yes';
                [$type,$id]=explode(':',$context);
                $data=[$subject,self::utc($day),self::utc($end),$type,$id,$visibility,json_encode($people,JSON_THROW_ON_ERROR)];
            }
            $q=$this->db->prepare('INSERT INTO office_calendar_versions
                (event_key,revision,organizer,subject,starts_at,ends_at,context_type,context_id,visibility,people,responses,shared_write,changed_by,cancelled)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$key,1+(int)$post['rev'],$old['organizer']??$this->user->operatorId,...$data,json_encode($responses,JSON_THROW_ON_ERROR),$sharedWrite,$this->user->operatorId,(int)$cancel]);
            $this->db->commit();
            return '/office-test/?agenda='.$day->format('Y-m-d').'&view=group#agenda';
        }catch(\Throwable $e){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $e;
        }
    }

    private function period(Date $start,Date $end,bool $group=false,string $filter="",string $focus="",bool $alerts=false): array
    {
        $query=$this->db->prepare(self::CURRENT.' AND v.cancelled=0 AND v.starts_at<? AND v.starts_at>=? AND v.ends_at>?
            ORDER BY CASE WHEN v.event_key=? THEN 0 ELSE 1 END,v.starts_at,v.event_key');
        $query->execute([self::utc($end),self::utc($start->modify('-2 days')),self::utc($start),$focus]);
        $result=[];
        $teams=[];
        $pending=[];
        while($v=$query->fetch(PDO::FETCH_ASSOC)){
            $owner=(string)$v['organizer']===$this->user->operatorId;
            $project=$v['context_type']==='project';
            $ctx=$v['context_type'].':'.$v['context_id'];
            if($filter!=='' && $filter!==$ctx && $v['event_key']!==$focus)continue;
            $member=$project && array_key_exists($this->person,($teams[$ctx]??=$this->team($ctx)));
            $invited=in_array($this->person,json_decode($v['people'],true),true) && (!$project || $member);
            if(!$owner && ($v['visibility']==='private' || (!$invited && !($member && $v['visibility']==='team'))))continue;
            $v['response']=json_decode($v['responses'],true)[$this->person]??'pending';
            if(!$group && !$invited && !$owner && $v['event_key']!==$focus)continue;
            if($alerts && (!$invited || $v['response']==='no'))continue;
            if(!$owner && $v['response']==='pending' && $v['visibility']!=='team'){
                $pending[$v['organizer']]=1+($pending[$v['organizer']]??0);
                if($pending[$v['organizer']]>20)continue;
            }
            $v['mine']=$invited||$owner;
            $v['invited']=$invited;
            $v['owner']=$owner;
            $v['start']=(new Date($v['starts_at'],new Zone('UTC')))->setTimezone($this->zone);
            $v['end']=(new Date($v['ends_at'],new Zone('UTC')))->setTimezone($this->zone);
            $result[]=$v;
            if(count($result)>=200)break;
        }
        return $result;
    }

    public function reminders(): array
    {
        $now=new Date('now',$this->zone);
        $items=[];
        foreach($this->period($now,$now->modify('+24 hours'),false,'','',true) as $v){
            if(count($items)>=10)break;
            if($v['invited'] && $v['response']!=='no')$items[]=['day'=>$v['start']->format('Y-m-d'),'key'=>$v['event_key'],
                'text'=>$v['start']->format('d-m H:i').' · '.$v['subject']];
        }
        return $items;
    }

    public static function reserve(PDO $db,Date $start,array $team,array &$availability): void
    {
        if(!$team || !self::enabled($db))return;
        $q=$db->prepare(self::CURRENT.' AND v.cancelled=0 AND v.starts_at<? AND v.starts_at>=? AND v.ends_at>?');
        $q->execute([self::utc($start->modify('+7 days')),self::utc($start->modify('-2 days')),self::utc($start)]);
        $member=$db->prepare('SELECT 1 FROM office_inzet_project_team WHERE project_id=? AND person_id=?');
        while($v=$q->fetch(PDO::FETCH_ASSOC)){
            foreach(array_intersect($team,json_decode($v['people'],true,512,JSON_THROW_ON_ERROR)) as $person){
                if((json_decode($v['responses'],true,512,JSON_THROW_ON_ERROR)[$person]??null)!=='yes')continue;
                if($v['context_type']==='project'){
                    $member->execute([$v['context_id'],$person]);
                    if(!$member->fetchColumn())continue;
                }
                $availability[$person][]=['availability_kind'=>'appointment','starts_at'=>$v['starts_at'],'ends_at'=>$v['ends_at']];
            }
        }
    }

    public function render(array $get): string
    {
        $e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $today=new Date('today',$this->zone);
        $full=isset($get['agenda']);
        $day=$full?self::time($get['agenda'].'T00:00'):$today;
        $group=($get['view']??'')==='group';
        $modes=['day'=>'Dag','week'=>'Week','month'=>'Maand'];
        $mode=$full&&is_string($get['span']??null)&&isset($modes[$get['span']])?$get['span']:'week';
        $start=match($mode){
            'month'=>$day->modify('first day of this month')->modify('monday this week'),
            'day'=>$day,default=>$full?$day->modify('monday this week'):$today
        };
        $days=!$full?7:match($mode){
            'day'=>1,'month'=>(int)$start->diff($day->modify('last day of this month')->modify('sunday this week'))->days+1,default=>7
        };
        $options=$full?$this->contexts():[];
        $filter=is_string($get['filter']??null)&&isset($options[$get['filter']])?$get['filter']:'';
        $url=static fn($d,$g,$span=null)=>'/office-test/?agenda='.$d->format('Y-m-d').'&amp;view='.($g?'group':'mine')
            .'&amp;span='.($span??$mode).($filter!==''?'&amp;filter='.rawurlencode($filter):'');
        $base=$url($day,$group);
        $focus=(string)($get['event']??'');
        $events=$this->period($start,$start->modify("+$days days"),$group,$filter,$focus);
        $html='<section class="panel" id="agenda"'.($full?' data-matrix="'.$mode.'" data-day="'.$day->format('Y-m-d').'"':'').'><h2>'.($group?'Groepsagenda':'Mijn agenda').'</h2><nav class="quicklinks">';
        foreach(['Mijn agenda'=>false,'Groepsagenda'=>true] as $name=>$isGroup)
            $html.='<a href="'.$url($day,$isGroup).'#agenda">'.$name.'</a>';
        $html.='<a href="'.$base.'&amp;new=1&amp;context='.rawurlencode($filter?:'none:0').'#appointment">+ Afspraak</a></nav>';
        if($full){
            $pivot=$mode==='month'?$day->modify('first day of this month'):$day;
            $title=match($mode){
                'day'=>$day->format('d-m-Y'),'month'=>['','Januari','Februari','Maart','April','Mei','Juni','Juli','Augustus','September','Oktober','November','December'][(int)$day->format('n')].$day->format(' Y'),
                default=>'Week '.$start->format('W / o')
            };
            $html.='<nav class="cal-controls">';
            foreach($modes as $k=>$label)$html.='<a href="'.$url($day,$group,$k).'#agenda"'.($mode===$k?' aria-current="page"':'').'>'.$label.'</a>';
            $html.='<a href="'.$url($pivot->modify("-1 $mode"),$group).'#agenda">← Vorige</a><strong>'.$title.'</strong><a href="'.$url($today,$group).'#agenda">Vandaag</a><a href="'.$url($pivot->modify("+1 $mode"),$group).'#agenda">Volgende →</a></nav>';
        }
        if(count($events)>=200)$html.='<p>Maximaal 200 afspraken zichtbaar. Per organisator worden maximaal 20 open uitnodigingen getoond.</p>';
        $selected=null;

        if($full){
            $html.='<form method="get" action="/office-test/#agenda"><input type="hidden" name="agenda" value="'.$day->format('Y-m-d').'"><input type="hidden" name="view" value="'.($group?'group':'mine').'"><input type="hidden" name="span" value="'.$mode.'"><label>Filter <select name="filter"><option value="">Alle afspraken</option>';
            foreach($options as $key=>$name)$html.='<option value="'.$key.'"'.($key===$filter?' selected':'').'>'.$e($name).'</option>';
            $html.='</select></label> <button>Toon</button></form>';
        }
        $count=0;
        $rosters=[];
        if($full)$html.='<div class="cal-days">';
        for($i=0;$i<$days;$i++){
            $date=$start->modify("+$i days");
            $list='';
            foreach($events as $v){
                $ctx=$v['context_type'].':'.$v['context_id'];
                if($v['end']<=$date || $v['start']>=$date->modify('+1 day'))continue;
                $key=$v['event_key'];
                if(($get['event']??'')===$key)$selected=$v;
                $meta='';
                if($full){
                    $rosterKey=$v['context_type']==='project'?$ctx:'none:0';
                    $rosters[$rosterKey]??=isset($options[$ctx])?$this->team($ctx):[];
                    $names=[];
                    $answers=json_decode($v['responses'],true);
                    foreach(json_decode($v['people'],true) as $pid){
                        if(isset($options[$ctx],$rosters[$rosterKey][$pid])&&($answers[$pid]??'')!=='no')$names[$pid]=$rosters[$rosterKey][$pid];
                    }
                    $kind=$v['visibility']==='private'?'private':(preg_match('/\\b(inspectie|opname|inmeten)\\b/iu',$v['subject'])?'survey':match($v['context_type']){
                        'project'=>'project','deal','relation'=>'sales',default=>'internal'
                    });
                    $meta=' data-people="'.$e(json_encode((object)$names)).'" data-kind="'.$kind.'" data-owner="'.(int)$v['owner'].'" data-from="'.$v['start']->format('Y-m-d\\TH:i').'" data-to="'.$v['end']->format('Y-m-d\\TH:i').'" data-label="'.$e($v['subject']).'" data-rev="'.(int)$v['revision'].'"';
                }
                $list.='<li><a'.$meta.' href="'.$url($date,$group).'&amp;event='.$key.'#appointment">'.$v['start']->format('d-m H:i').' – '.$v['end']->format('d-m H:i').' · '.$e($v['subject']).'</a>'.($v['invited']?' · '.(['yes'=>'Geaccepteerd','no'=>'Geweigerd','pending'=>'Uitgenodigd'][$v['response']]):'').' '.$e($options[$ctx]??'').'</li>';
                $count++;
            }
            if($full)$html.='<div data-date="'.$date->format('Y-m-d').'" data-new="'.$url($date,$group).'&amp;new=1&amp;context='.rawurlencode($filter?:'none:0').'#appointment">';
            if($full||$list!=='')$html.='<h3>'.['Ma','Di','Wo','Do','Vr','Za','Zo'][$date->format('N')-1].' '.$date->format('d-m').'</h3>'.($list?'<ul>'.$list.'</ul>':'Geen afspraken');
            if($full)$html.='</div>';
        }
        if($full)$html.='</div>';
        if(!$count&&!$full)$html.='<p>Geen afspraken in de komende zeven dagen.</p>';
        if(!$full || (!$selected&&!isset($get['new'])))return $html.'</section>';
        $html.='<article id="appointment"><h3>'.$e($selected['subject']??'Nieuwe afspraak').'</h3>';
        $ctx=$selected?$selected['context_type'].':'.$selected['context_id']:($get['context']??'none:0');
        if($selected && $selected['invited'] && $this->token){
            $html.='<form method="post" action="/office-test/?agenda_save=1"><input type="hidden" name="token" value="'.$e($this->token).'"><input type="hidden" name="event" value="'.$e($selected['event_key']).'"><input type="hidden" name="rev" value="'.$selected['revision'].'"><p>Mijn deelname · '.(['pending'=>'Uitgenodigd','yes'=>'Geaccepteerd','no'=>'Geweigerd'][$selected['response']]).'</p><button name="reply" value="yes">Accepteren</button> <button name="reply" value="no">Weigeren</button></form>';
        }
        if(!isset($options[$ctx]))return $html.'Koppeling niet toegankelijk.</article></section>';
        $people=$selected?json_decode($selected['people'],true):[];
        $team=$this->team($ctx);
        if($selected){
            $html.='<p>'.$selected['start']->format('d-m-Y H:i').' – '.$selected['end']->format('d-m-Y H:i').' · '.$e($options[$ctx]).'</p><p>Deelnemers · '.$e(implode(', ',array_intersect_key($team,array_flip($people)))).'</p>';
            if(!$selected['owner'])return $html.'</article></section>';
            $html.='<details><summary>Wijzigingshistorie</summary>';
            foreach($this->rows('SELECT revision,subject,recorded_at FROM office_calendar_versions WHERE event_key=? ORDER BY revision DESC',[$selected['event_key']]) as $r)
                $html.='<p>Versie '.$r['revision'].' · '.$r['recorded_at'].' UTC · '.$e($r['subject']).'</p>';
            $html.='</details>';
        }else{
            $html.='<form action="/office-test/#appointment"><input type="hidden" name="agenda" value="'.$day->format('Y-m-d').'"><input type="hidden" name="new" value="1"><input type="hidden" name="view" value="'.($group?'group':'mine').'"><input type="hidden" name="span" value="'.$mode.'"><label>Koppeling <select name="context">';
            foreach($options as $key=>$name)$html.='<option value="'.$key.'"'.($key===$ctx?' selected':'').'>'.$e($name).'</option>';
            $html.='</select></label> <button>Deelnemers ophalen</button></form>';
        }
        $hour=filter_var($get['hour']??9,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>23,'default'=>9]]);
        $slot=$day->setTime($hour,($get['half']??'')==='1'?30:0);
        if(!$this->token)return $html.'Opslaan niet beschikbaar.</article></section>';
        $html.='<form method="post" action="/office-test/?agenda_save=1">';
        foreach(['token'=>$this->token,'event'=>$selected['event_key']??bin2hex(random_bytes(16)),'rev'=>$selected['revision']??0,'context'=>$ctx] as $key=>$val)
            $html.='<input type="hidden" name="'.$key.'" value="'.$e($val).'">';
        $html.='<p><strong>'.$e($options[$ctx]).'</strong></p><label>Onderwerp <input name="subject" required maxlength="160" value="'.$e($selected['subject']??'').'"></label>';
        foreach(['start'=>'Van','end'=>'Tot'] as $key=>$name)
            $html.='<p><label>'.$name.' <input type="datetime-local" required name="'.$key.'" value="'.($selected[$key]??($key==='start'?$slot:$slot->modify('+1 hour')))->format('Y-m-d\TH:i').'"></label></p>';
        $html.='<label>Zichtbaar voor <select name="visibility">';
        foreach(['invited'=>'Deelnemers','private'=>'Privé','team'=>'Projectteam'] as $k=>$label){
            if($k==='team'&&!$this->mayPublish($ctx))continue;
            $html.='<option value="'.$k.'"'.(($selected['visibility']??'')===$k?' selected':'').'>'.$label.'</option>';
        }
        $html.='</select></label><fieldset><legend>Deelnemers · alleen na acceptatie wordt tijd gereserveerd. Wijzigingen vragen opnieuw om acceptatie. Zelf aangevinkt betekent direct akkoord.</legend>';
        foreach($team as $id=>$name)$html.='<label><input type="checkbox" name="people[]" value="'.$id.'"'.(in_array($id,$people,true)?' checked':'').'> '.$e($name).($id===$this->person?' (ik)':'').'</label><br>';
        if(!$team)$html.='Geen beschikbare teamleden.';
        return $html.'</fieldset><button>Afspraak opslaan</button>'.($selected?' <button name="cancel" value="1" formnovalidate>Afspraak annuleren</button>':'').'</form></article></section>';
    }
}
