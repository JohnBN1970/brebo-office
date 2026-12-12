<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Project/OfficeFtdProjectTransfer.php';
use Brebo\Office\Project\OfficeFtdProjectTransfer;
putenv('OFFICE_BASE_PATH=/office-test');
function fixture(bool $withCode):PDO {
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$code=$withCode?'code VARCHAR(40) NOT NULL UNIQUE,':'';
$seed=$withCode
    ?"INSERT INTO office_projects(code,title,status) VALUES('P001','Project A','active'),('P002','Verborgen werk','active'),('P003','Oud werk','closed');"
    :"INSERT INTO office_projects(title,status) VALUES('Project A','active'),('Verborgen werk','active'),('Oud werk','closed');";
$db->exec("PRAGMA foreign_keys=ON;
CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER NOT NULL);
CREATE TABLE office_test_site_administrators(operator_id INTEGER PRIMARY KEY);
CREATE TABLE office_module_permissions(operator_id INTEGER,module TEXT,permission TEXT);
CREATE TABLE office_projects(id INTEGER PRIMARY KEY AUTOINCREMENT,{$code}title VARCHAR(255) NOT NULL,status TEXT NOT NULL,description TEXT);
CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT,PRIMARY KEY(project_id,operator_id));
CREATE TABLE office_ftd_project_links(source_instance TEXT NOT NULL,source_id INTEGER NOT NULL,source_generation INTEGER NOT NULL,
office_project_id INTEGER NOT NULL UNIQUE REFERENCES office_projects(id),source_sha256 TEXT NOT NULL,
linked_by_operator_id INTEGER NOT NULL REFERENCES office_operator_accounts(id),link_kind TEXT NOT NULL,reason TEXT NOT NULL,
linked_at TEXT DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(source_instance,source_id,source_generation));
INSERT INTO office_operator_accounts VALUES(7,1),(8,1),(9,1);
INSERT INTO office_test_site_administrators VALUES(7),(8);
INSERT INTO office_module_permissions VALUES(7,'projects','create');
{$seed}
INSERT INTO office_project_memberships VALUES(1,7,'manage'),(2,8,'manage'),(3,7,'manage');");
return $db;
}
function checkTransfer(bool $ok,string $label): void {if(!$ok) throw new RuntimeException($label);}
function rejectTransfer(callable $fn,?string $message=null):void {
    try{$fn();}catch(DomainException|InvalidArgumentException $e){
        if($message!==null && $e->getMessage()!==$message) throw $e;
        return;
    }
    throw new RuntimeException('Unsafe transfer accepted');
}
$row=static fn($id,$gen,$name,$archive=false)=>['id'=>$id,'generation'=>$gen,'name'=>$name,'archived'=>$archive,'customer'=>null];
$export=static fn($rows)=>json_encode(['schema'=>'ftd-project-export/v1','source_instance'=>'ftd-test',
'exported_at'=>'2026-12-12T12:00:00+00:00','customer_source_available'=>true,'project_count'=>count($rows),'projects'=>$rows],JSON_THROW_ON_ERROR);
$json=$export([$row(1,21,'Project A'),$row(2,22,'Nieuw werk'),$row(3,23,'Oud werk',true),$row(4,24,'Verborgen werk')]);
checkTransfer(OfficeFtdProjectTransfer::allowsRuntimeDatabase('brebo_office_test'),'VPS test database rejected');
checkTransfer(OfficeFtdProjectTransfer::allowsRuntimeDatabase('u213420663_office_test'),'Shared test database rejected');
foreach(['brebo_office','u213420663_office','office_ftd_project_ci',false,null] as $database)
    checkTransfer(!OfficeFtdProjectTransfer::allowsRuntimeDatabase($database),'Non-runtime database accepted');
foreach([true,false] as $withCode) {
$db=fixture($withCode);
$svc=new OfficeFtdProjectTransfer($db);
$apply=static fn($actor,$id,$gen,$action,$target=null,$hash=null)=>$svc->transfer($actor,$json,'ftd-test',$hash??hash('sha256',$json),$id,$gen,$action,$target,'Herkomst gecontroleerd');
$preview=$svc->preview(7,$json,'ftd-test');
checkTransfer($preview['projects'][0]['state']==='candidate_review','Candidate missing');
checkTransfer($preview['projects'][0]['candidates'][0]['code']===($withCode?'P001':null),'Optional code projection incorrect');
checkTransfer($preview['projects'][3]['candidates']===[],'Hidden project leaked');
rejectTransfer(fn()=>$svc->preview(9,$json,'ftd-test'));
rejectTransfer(fn()=>$apply(7,1,21,'link',2));
rejectTransfer(fn()=>$apply(7,1,21,'create'));
rejectTransfer(fn()=>$apply(7,3,23,'create'));
rejectTransfer(fn()=>$apply(7,4,24,'create'),'Mogelijk bestaand project: controleer de projectidentiteit.');
rejectTransfer(fn()=>$apply(7,1,21,'link',1,str_repeat('0',64)));
rejectTransfer(fn()=>$apply(8,2,22,'create'));
checkTransfer($apply(7,1,21,'link',1)===1,'Existing project not linked');
checkTransfer($apply(7,1,21,'link',1)===1,'Link replay created duplicate');
rejectTransfer(fn()=>$apply(7,2,22,'link',1));
$new=$apply(7,2,22,'create');
checkTransfer($new>3&&$apply(7,2,22,'create')===$new,'Create replay not idempotent');
checkTransfer($db->query('SELECT status FROM office_projects WHERE id='.$new)->fetchColumn()==='preparation','Project activated');
checkTransfer($db->query('SELECT permission FROM office_project_memberships WHERE project_id='.$new.' AND operator_id=7')->fetchColumn()==='manage','Creator membership missing');
$after=$svc->preview(7,$json,'ftd-test');
checkTransfer($after['projects'][1]['office_project']['id']===$new,'Created project not readable');
checkTransfer($withCode?is_string($after['projects'][1]['office_project']['code']):$after['projects'][1]['office_project']['code']===null,'Project code wrongly inferred');
checkTransfer($apply(7,3,23,'link',3)===3,'Historical mapping failed');
checkTransfer($db->query('SELECT status FROM office_projects WHERE id=3')->fetchColumn()==='closed','Historical project reactivated');
checkTransfer((int)$db->query('SELECT COUNT(*) FROM office_projects')->fetchColumn()===4,'Duplicate project');
checkTransfer((int)$db->query('SELECT COUNT(*) FROM office_ftd_project_links')->fetchColumn()===3,'Duplicate link');
$reused=$export([$row(1,25,'Vervangend werk')]);
rejectTransfer(fn()=>$svc->transfer(7,$reused,'ftd-test',hash('sha256',$reused),1,25,'create',null,'Herkomst gecontroleerd'));
}
putenv('OFFICE_BASE_PATH=/office');
checkTransfer(!OfficeFtdProjectTransfer::allowsRuntimeDatabase('brebo_office_test'),'Production mount accepted');
rejectTransfer(fn()=>$svc->preview(7,$json,'ftd-test'));
echo "FTD_PROJECT_TRANSFER_PASS (with and without code; both isolated test databases)\n";
