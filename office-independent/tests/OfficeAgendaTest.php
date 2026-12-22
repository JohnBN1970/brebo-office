<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Dashboard/OfficeAgenda.php';
require_once __DIR__.'/../src/Inzet/OfficeInzetCalendar.php';
use Brebo\Office\Dashboard\OfficeAgenda;
use Brebo\Office\Inzet\OfficeInzetCalendar;

$day=OfficeAgenda::time('2026-12-22T00:00');
$period=static fn($a,$b)=>['availability_kind'=>'appointment','starts_at'=>"2026-12-22 $a:00 UTC",'ends_at'=>"2026-12-22 $b:00 UTC"];
foreach([[[],480],[[$period('08:00','12:00')],240],[[$period('08:00','12:00'),$period('11:00','13:00')],180],[[$period('06:00','16:00')],0]] as [$periods,$expected]){
    if(OfficeInzetCalendar::day($day,$periods,[])['capacity']!==$expected)throw new RuntimeException('Calendar capacity mismatch');
}
foreach(['2026-02-30T12:00','2026-03-29T02:30'] as $date){
    try{OfficeAgenda::time($date);throw new RuntimeException('Unexpected valid time');}catch(DomainException){}
}
echo "Agenda capacity and time checks passed\n";

if(in_array('sqlite',PDO::getAvailableDrivers(),true)){
    (static function(){
        $db=new PDO('sqlite::memory:');
        $db->exec("CREATE TABLE office_calendar_versions(event_key, revision INTEGER, organizer, subject, starts_at, ends_at, context_type, context_id, visibility, people, responses, shared_write INTEGER, changed_by INTEGER, cancelled INTEGER, recorded_at DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(event_key,revision));
            CREATE TABLE office_account_personnel_links(operator_id INTEGER,person_id INTEGER);
            CREATE TABLE office_operator_accounts(id INTEGER,active);
            CREATE TABLE office_inzet_people(id INTEGER,display_name,active);
            CREATE TABLE office_inzet_project_team(project_id INTEGER,person_id INTEGER);
            CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission);
            CREATE TABLE office_projects(id INTEGER,title);
            INSERT INTO office_projects VALUES(4,'Proef');
            INSERT INTO office_inzet_people VALUES(11,'Een',1),(22,'Twee',1),(33,'Drie',1),(44,'Vier',1);
            INSERT INTO office_account_personnel_links VALUES(1,11),(2,22),(3,33),(4,44);
            INSERT INTO office_operator_accounts VALUES(1,1),(2,1),(3,1),(4,1);
            INSERT INTO office_inzet_project_team VALUES(4,11),(4,22),(4,33);
            INSERT INTO office_project_memberships VALUES(4,1,'read'),(4,2,'read'),(4,3,'read'),(4,4,'read')");
        $previous=getenv('OFFICE_TEST_INZET_CSRF_SECRET');
        $secret=bin2hex(random_bytes(32));
        putenv('OFFICE_TEST_INZET_CSRF_SECRET='.$secret);
        $user=static fn($id)=>new OfficeAgenda($db,(object)['operatorId'=>(string)$id,'sessionId'=>'session'.$id,'canEditCrm'=>false]);
        $owner=$user(1);
        $event=['token'=>hash_hmac('sha256','office-agenda:v1:session1',$secret),'subject'=>'Proefafspraak',
            'start'=>'2026-12-22T09:00','end'=>'2026-12-22T10:00','context'=>'project:4','visibility'=>'invited',
            'event'=>bin2hex(random_bytes(16)),'people'=>[22],'rev'=>0];
        $reject=static function($data)use($owner){
            try{$owner->save($data);throw new RuntimeException('Unexpected calendar write');}catch(DomainException){}
        };
        $reject(['people'=>[44]]+$event);
        $reject(['visibility'=>'private']+$event);
        $reject(['token'=>'invalid']+$event);
        $reject(['end'=>'2026-12-24T11:00']+$event);
        $reject(['visibility'=>'team','people'=>[]]+$event);
        if(str_contains($owner->render(['agenda'=>'2026-12-22','new'=>1,'context'=>'project:4']),'value="team"'))throw new RuntimeException('Read-only publication control');
        $owner->save($event);
        foreach(['day'=>1,'week'=>7,'month'=>35] as $span=>$length){
            $grid=$owner->render(['agenda'=>'2026-12-22','span'=>$span]);
            if(substr_count($grid,'data-date=')!==$length || !str_contains($grid,'data-matrix="'.$span.'"')
                || !str_contains($grid,'data-kind="project"') || !str_contains($grid,'data-from="2026-12-22T09:00"'))
                throw new RuntimeException('Calendar matrix '.$span);
        }
        $form=$owner->render(['agenda'=>'2026-12-22','hour'=>'16','half'=>'1','new'=>1]);
        if(!str_contains($form,'2026-12-22T16:30') || !str_contains($form,'2026-12-22T17:30'))
            throw new RuntimeException('Calendar slot');
        $answer=['token'=>hash_hmac('sha256','office-agenda:v1:session2',$secret),'event'=>$event['event']];
        $state=static fn()=>json_decode($db->query('SELECT responses FROM office_calendar_versions ORDER BY revision DESC LIMIT 1')->fetchColumn(),true);
        if($state()!==[])throw new RuntimeException('Automatic reservation');
        $user(2)->save(['rev'=>1,'reply'=>'yes']+$answer);
        if($state()[22]!=='yes')throw new RuntimeException('Missing consent');
        $user(2)->save(['rev'=>2,'reply'=>'no']+$answer);
        if($state()[22]!=='no')throw new RuntimeException('Decline failed');
        $reject($event);
        $visible=static fn($id,$view)=>str_contains($user($id)->render(['agenda'=>'2026-12-22','view'=>$view]),'Proefafspraak');
        if(!$visible(2,'mine')||$visible(3,'group'))throw new RuntimeException('Invitation scope');
        $reject(['rev'=>3,'visibility'=>'team']+$event);
        $db->exec("UPDATE office_project_memberships SET permission='manage' WHERE operator_id=1");
        $owner->save(['rev'=>3,'visibility'=>'team']+$event);
        if(!$visible(3,'group')||$visible(3,'mine')||$visible(4,'group'))throw new RuntimeException('Group scope');
        $owner->save(['rev'=>4,'cancel'=>1]+$event);
        if($visible(2,'mine'))throw new RuntimeException('Cancelled event');
        for($i=0;$i<21;$i++)$owner->save(['event'=>bin2hex(random_bytes(16)),'people'=>[],'visibility'=>'private']+$event);
        for($i=0;$i<18;$i++)$owner->save(['event'=>bin2hex(random_bytes(16))]+$event);
        $reject(['event'=>bin2hex(random_bytes(16))]+$event);
        $db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<205)
            INSERT INTO office_calendar_versions(event_key,revision,organizer,subject,starts_at,ends_at,context_type,context_id,visibility,people,responses,shared_write,changed_by,cancelled)
            SELECT printf('%032d',i),1,1,'Team vroeg','2026-12-22 06:00:00','2026-12-22 07:00:00','project',4,'team','[]','[]',1,1,0 FROM n");
        $reject(['event'=>bin2hex(random_bytes(16)),'visibility'=>'private','people'=>[]]+$event);
        $personal=['event'=>bin2hex(random_bytes(16)),'subject'=>'Late afspraak','people'=>[],'context'=>'none:0']+$event;
        $user(3)->save(['token'=>hash_hmac('sha256','office-agenda:v1:session3',$secret)]+$personal);
        foreach([[],['view'=>'group','filter'=>'none:0'],['view'=>'group','event'=>$personal['event']]] as $args)
            if(!str_contains($user(3)->render(['agenda'=>'2026-12-22']+$args),'Late afspraak'))throw new RuntimeException('Calendar filters after limit');
        putenv('OFFICE_TEST_INZET_CSRF_SECRET'.($previous===false?'':'='.$previous));
    })();
}

$themeSource=file_get_contents(__DIR__.'/../src/Intake/OfficeTheme.php');
if(!str_contains($themeSource,'$bell.$calendar.\'<details class="office-account-menu"') ||
   !str_contains($themeSource,'aria-label="Mijn agenda"'))throw new RuntimeException('Calendar shortcut order');
