<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Crm/OfficeCrmFunnel.php';
require_once __DIR__.'/../src/Crm/OfficeCrmOpportunityRepository.php';
use Brebo\Office\Crm\OfficeCrmFunnel as Funnel;
use Brebo\Office\Crm\OfficeCrmOpportunityRepository as Repository;
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
check(Funnel::label('prospect')==='Intake','Intake label');
check(Funnel::label('opportunity')==='Calculatie','Calculation label');
check(Funnel::label('won')==='Gegund','Award label');
check(Funnel::canTransition('prospect','proposal'),'Optional calculation');
check(Funnel::canTransition('negotiation','opportunity'),'Scope revision');
foreach (['prospect','opportunity','proposal','negotiation'] as $stage) check(Funnel::canTransition($stage,'onhold'),'Hold from '.$stage);
check(!Funnel::canTransition('won','prospect'),'Award immutable');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER);
INSERT INTO office_operator_accounts VALUES(1,1,1),(2,1,0);
CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,stage TEXT,status TEXT,revision INTEGER);
INSERT INTO office_crm_opportunities VALUES(1,'prospect','open',1);
CREATE TABLE office_crm_opportunity_stage_events(opportunity_id INTEGER,actor_operator_id INTEGER,old_stage TEXT,new_stage TEXT);");
putenv('OFFICE_CRM_DEAL_STAGE_HISTORY_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_CRM_AWARD_HISTORY_SCHEMA_VERIFIED=disabled');
$r=new Repository($db);
try { $r->transition(1,'prospect','onhold',2); throw new RuntimeException('Unauthorized accepted'); } catch (DomainException $e) {}
check($r->transition(1,'prospect','onhold',1),'Hold');
check(!$r->transition(1,'prospect','proposal',1),'Stale update');
check($r->transition(1,'onhold','proposal',1),'Resume');
check((int)$db->query('SELECT COUNT(*) FROM office_crm_opportunity_stage_events')->fetchColumn()===2,'Exactly two events');
$db->exec('DROP TABLE office_crm_opportunity_stage_events');
try { $r->transition(1,'proposal','negotiation',1); throw new RuntimeException('Missing history accepted'); } catch (PDOException $e) {}
check($db->query('SELECT stage FROM office_crm_opportunities WHERE id=1')->fetchColumn()==='proposal','Rollback on history failure');
echo "CRM_BASELINE_DEAL_HISTORY=PASS\n";
