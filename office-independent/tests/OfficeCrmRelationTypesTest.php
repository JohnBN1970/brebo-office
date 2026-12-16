<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Crm/OfficeCrmRelationTypes.php';
use Brebo\Office\Crm\OfficeCrmRelationTypes;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_crm_relation_types(code TEXT PRIMARY KEY,label TEXT,active INTEGER,sort_order INTEGER);
CREATE TABLE office_crm_relation_type_links(relation_id INTEGER PRIMARY KEY,type_code TEXT);
INSERT INTO office_crm_relation_types VALUES('contractor','Aannemer',1,10),('school','School',1,20),('old','Historisch',0,30);");
$t=new OfficeCrmRelationTypes($db);
function assertType(bool $ok):void {if(!$ok)throw new RuntimeException('Relation type contract failed');}
assertType($t->current(1)===null);
assertType($t->options()===['contractor'=>'Aannemer','school'=>'School']);
$db->beginTransaction();
$t->save(1,'contractor');
assertType($t->current(1)['label']==='Aannemer');
try {$t->save(1,'old');throw new RuntimeException('Inactive type accepted');}catch(DomainException $e){}
assertType($t->current(1)['code']==='contractor');
$db->rollBack();
assertType($t->current(1)===null);
$db->beginTransaction();$t->save(1,'school');$db->commit();
$db->exec("UPDATE office_crm_relation_types SET active=0 WHERE code='school'");
$db->beginTransaction();$t->save(1,'school');$db->commit();
assertType($t->current(1)['code']==='school');
$db->beginTransaction();
$t->configure('school','Onderwijs',5,false,false);
$t->configure('housing','Woningcorporatie',15,true,true);
$db->commit();
assertType($t->current(1)['label']==='Onderwijs');
assertType(!isset($t->options()['school']));
assertType($t->options()['housing']==='Woningcorporatie');
$page=file_get_contents(__DIR__.'/../public/office-crm-relation-type-settings.php');
assertType(str_contains($page,'OfficeTestSiteAdministratorAccess') && str_contains($page,'hash_equals($csrf') && str_contains($page,'brebo_office_test'));
echo "CRM_RELATION_TYPES=PASS\n";
