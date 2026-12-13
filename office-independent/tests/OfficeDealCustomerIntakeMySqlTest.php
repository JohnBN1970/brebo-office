<?php
declare(strict_types=1);
// Executed inside the existing isolated CRM MySQL regression, after Deal-intake setup.
require_once dirname(__DIR__).'/src/Crm/OfficeDealCustomerIntakeGateway.php';
require_once dirname(__DIR__).'/src/Crm/OfficeDealCustomerInvitationMessage.php';
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_deal_customer_intake_migration.php';

use Brebo\Office\Crm\OfficeDealCustomerIntake;
use Brebo\Office\Crm\OfficeDealCustomerIntakeGateway;
use Brebo\Office\Crm\OfficeDealCustomerInvitationMessage;
use Brebo\Office\Intake\OfficeIntakeReplayGuard;

function testDealCustomerIntake(PDO $db,string $sourceRoot): void
{
    if ($db->query('SELECT DATABASE()')->fetchColumn()!=='office_deal_intake_ci') throw new RuntimeException('ISOLATED_DEAL_INTAKE_DB_REQUIRED');
    $assert=static function(bool $ok,string $label):void { if (!$ok) throw new RuntimeException('CUSTOMER_INTAKE: '.$label); };
    $reject=static function(callable $fn,string $label) use ($assert):void {
        try {$fn();} catch (DomainException $e) {return;}
        $assert(false,$label);
    };
    $db->exec("ALTER TABLE office_crm_opportunities ADD relation_id BIGINT UNSIGNED NOT NULL DEFAULT 1, ADD stage VARCHAR(32) NOT NULL DEFAULT 'prospect', ADD revision BIGINT UNSIGNED NOT NULL DEFAULT 1");
    $db->exec("CREATE TABLE office_crm_relations (id BIGINT UNSIGNED PRIMARY KEY,status VARCHAR(24) NOT NULL) ENGINE=InnoDB");
    $db->exec("CREATE TABLE office_crm_contact_people (id BIGINT UNSIGNED PRIMARY KEY,email VARCHAR(254),status VARCHAR(24) NOT NULL) ENGINE=InnoDB");
    $db->exec("CREATE TABLE office_crm_relation_contacts (relation_id BIGINT UNSIGNED NOT NULL,contact_id BIGINT UNSIGNED NOT NULL,PRIMARY KEY(relation_id,contact_id)) ENGINE=InnoDB");
    $db->exec("CREATE TABLE office_operator_accounts (id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL,can_edit_crm TINYINT NOT NULL) ENGINE=InnoDB");
    $db->exec("INSERT INTO office_crm_relations VALUES (1,'active'),(2,'active')");
    $db->exec("INSERT INTO office_crm_contact_people VALUES (101,'klant@example.invalid','active'),(202,'ander@example.invalid','active')");
    $db->exec("INSERT INTO office_crm_relation_contacts VALUES (1,101),(2,202)");
    $db->exec("INSERT INTO office_operator_accounts VALUES (4,1,1),(6,1,0),(7,0,1)");
    $db->exec("INSERT INTO office_crm_opportunities (id,status,relation_id) VALUES (30,'open',1),(40,'open',2)");
    $db->exec("INSERT INTO office_crm_deal_categories (opportunity_id,category_code,assigned_by) VALUES (30,'mjop',4),(30,'kozijnen',4),(40,'mjop',4)");
    $db->exec(OfficeIntakeReplayGuard::schema());
    officeTestMigrateDealCustomerIntake($db,$sourceRoot);
    officeTestMigrateDealCustomerIntake($db,$sourceRoot);
    $db->prepare('INSERT INTO office_crm_deal_intake (opportunity_id,revision,data_json,updated_by) VALUES (30,1,?,4)')
        ->execute([json_encode(['scope'=>'INTERNAL_SCOPE','qual_credit_ref'=>'CREDIT_INTERNAL','q_mjop_goal'=>'INTERNAL_GOAL','q_drawings'=>'yes','q_drawings_ref'=>'PRIVATE_FILE'],JSON_THROW_ON_ERROR)]);
    $intake=new OfficeDealCustomerIntake($db);
    $secret=str_repeat('x',48);
    $gateway=new OfficeDealCustomerIntakeGateway($db,$secret);
    $now=time();
    $send=static function(array $payload,int $at,?string $nonce=null,?string $key=null) use ($gateway,$secret):array {
        $raw=json_encode($payload,JSON_THROW_ON_ERROR);$timestamp=(string)$at;$nonce??=bin2hex(random_bytes(32));
        $signature='sha256='.hash_hmac('sha256',OfficeDealCustomerIntakeGateway::SOURCE."\n".$timestamp."\n".$nonce."\n".$raw,$key??$secret);
        return $gateway->handle($raw,$timestamp,$nonce,$signature,$at);
    };
    $reject(static fn()=> $intake->issue(30,202,4,$now),'unrelated contact');
    $reject(static fn()=> $intake->issue(30,101,6,$now),'read-only operator');
    $reject(static fn()=> $intake->issue(30,101,7,$now),'inactive operator');
    $first=$intake->issue(30,101,4,$now);
    $issued=$intake->issue(30,101,4,$now);
    $assert($first['token']!==$issued['token']&&strlen($issued['token'])===64,'fresh random invitations');
    $reject(static fn()=> $send(['action'=>'exchange','invitation_token'=>$first['token'],'verified_email'=>'klant@example.invalid'],$now),'superseded link');
    $draft=OfficeDealCustomerInvitationMessage::draft('https://portal.example.invalid',$issued);
    $assert(str_contains($draft['body_text'],'#uitnodiging='.$issued['token'])&&$draft['recipient']==='klant@example.invalid','editable draft without sending');
    $reject(static fn()=> OfficeDealCustomerInvitationMessage::draft('http://portal.example.invalid',$issued),'insecure link');
    $stored=$db->query('SELECT invitation_hash,questions_json,draft_json FROM office_crm_deal_customer_intake WHERE id='.(int)$issued['invitation_id'])->fetch(PDO::FETCH_ASSOC);
    $assert($stored['invitation_hash']===hash('sha256',$issued['token']),'stored hash, not bearer');
    $assert(!str_contains($stored['questions_json'],'PRIVATE_FILE')&&!str_contains($stored['questions_json'],'INTERNAL'),'no private snapshot values');
    $payload=['action'=>'exchange','invitation_token'=>$issued['token'],'verified_email'=>'klant@example.invalid'];
    $reject(static fn()=> $send($payload,$now,null,str_repeat('y',48)),'invalid HMAC');
    $reject(static fn()=> $send(array_replace($payload,['verified_email'=>'ander@example.invalid']),$now),'wrong recipient');
    $preflight=['action'=>'recipient_check','invitation_token'=>$issued['token'],'email'=>'klant@example.invalid'];
    $reject(static fn()=> $send(array_replace($preflight,['email'=>'ander@example.invalid']),$now),'recipient check rejects wrong address');
    $assert($send($preflight,$now)===['eligible'=>true],'recipient check does not consume invitation');
    $exchange=$send($payload,$now);
    $session=$exchange['session'];$view=$exchange['intake'];
    $assert($view['uploads_available']===false&&isset($view['questions']['q_mjop_sustainability'])&&!isset($view['questions']['q_drawings'],$view['questions']['q_energy_docs']),'correct public projection and no unimplemented uploads');
    $assert(!isset($view['opportunity_id'],$view['recipient'],$view['categories']),'no dossier identifiers');
    $reject(static fn()=> $send($payload,$now),'used invitation');
    $assert($db->query('SELECT session_hash FROM office_crm_deal_customer_intake WHERE id='.(int)$issued['invitation_id'])->fetchColumn()===hash('sha256',$session),'stored session hash');
    $nonce=bin2hex(random_bytes(32));
    $assert($send(['action'=>'view','session'=>$session],$now,$nonce)['revision']===0,'view');
    $reject(static fn()=> $send(['action'=>'view','session'=>$session],$now,$nonce),'nonce replay');
    $reject(static fn()=> $send(['action'=>'view','session'=>$session,'opportunity_id'=>40],$now),'caller may not choose dossier');
    $reject(static fn()=> $send(['action'=>'save','session'=>$session,'revision'=>0,'answers'=>['q_drawings_ref'=>'forged']],$now),'forged document ref');
    $reject(static fn()=> $send(['action'=>'save','session'=>$session,'revision'=>0,'answers'=>['qual_credit_ref'=>'forged']],$now),'internal field');
    $reject(static fn()=> $send(['action'=>'save','session'=>$session,'revision'=>0,'answers'=>['q_energy_docs'=>'yes']],$now),'hidden question');
    $result=$send(['action'=>'save','session'=>$session,'revision'=>0,'answers'=>['q_mjop_sustainability'=>'yes','q_mjop_depth'=>'detailed','q_energy_docs'=>'no']],$now);
    $assert($result['revision']===1&&$result['answers']['q_energy_docs']==='no','conditional draft');
    $reject(static fn()=> $send(['action'=>'save','session'=>$session,'revision'=>0,'answers'=>['q_mjop_depth'=>'global']],$now),'stale draft');
    $result=$send(['action'=>'save','session'=>$session,'revision'=>1,'answers'=>['q_mjop_sustainability'=>'no']],$now);
    $assert($result['revision']===2&&$result['answers']['q_mjop_depth']==='detailed'&&!isset($result['answers']['q_energy_docs']),'resume and hide conditional answers');
    $submitted=$send(['action'=>'submit','session'=>$session,'revision'=>2],$now);
    $assert($submitted['submitted']===true&&$send(['action'=>'submit','session'=>$session,'revision'=>2],$now)===$submitted,'idempotent submission');
    $reject(static fn()=> $send(['action'=>'save','session'=>$session,'revision'=>2,'answers'=>['q_mjop_depth'=>'global']],$now),'immutable submission');
    $proposals=$intake->proposals(30,4);
    $assert(count($proposals)===1&&(int)$proposals[0]['contact_id']===101&&$intake->proposals(40,4)===[],'pending proposal bound to correct deal');
    $assert((int)$db->query('SELECT revision FROM office_crm_deal_intake WHERE opportunity_id=30')->fetchColumn()===1,'customer does not mutate canonical intake');
    $reject(static fn()=> $intake->proposals(30,6),'operator review access denied');
    $intake->revoke(40,$issued['invitation_id'],4,$now);
    $assert($send(['action'=>'view','session'=>$session],$now)['submitted']===true,'unrelated deal cannot revoke');
    $intake->revoke(30,$issued['invitation_id'],4,$now);
    $reject(static fn()=> $send(['action'=>'view','session'=>$session],$now),'revoked session');
    $assert(count($intake->proposals(30,4))===1,'revocation preserves submitted proposal');

    $expiring=$intake->issue(30,101,4,$now);
    $reject(static fn()=> $send(['action'=>'exchange','invitation_token'=>$expiring['token'],'verified_email'=>'klant@example.invalid'],$expiring['expires_at']),'expired invitation');
    $changed=$intake->issue(30,101,4,$now);
    $db->exec("UPDATE office_crm_contact_people SET email='nieuw@example.invalid' WHERE id=101");
    $reject(static fn()=> $send(['action'=>'exchange','invitation_token'=>$changed['token'],'verified_email'=>'klant@example.invalid'],$now),'changed recipient invalidates invite');
    $db->exec("UPDATE office_crm_contact_people SET email='klant@example.invalid' WHERE id=101");
    $stale=$intake->issue(30,101,4,$now);
    $db->exec('UPDATE office_crm_deal_intake SET revision=2 WHERE opportunity_id=30');
    $reject(static fn()=> $send(['action'=>'exchange','invitation_token'=>$stale['token'],'verified_email'=>'klant@example.invalid'],$now),'changed Deal intake invalidates invite');
    $scope=$intake->issue(30,101,4,$now);
    $activeScope=$send(['action'=>'exchange','invitation_token'=>$scope['token'],'verified_email'=>'klant@example.invalid'],$now)['session'];
    $db->exec('UPDATE office_crm_opportunities SET revision=revision+1 WHERE id=30');
    $reject(static fn()=> $send(['action'=>'view','session'=>$activeScope],$now),'changed Deal scope invalidates active session even without intake change');
    $categories=$intake->issue(30,101,4,$now);
    $db->exec("DELETE FROM office_crm_deal_categories WHERE opportunity_id=30 AND category_code='kozijnen'");
    $db->exec('UPDATE office_crm_opportunities SET revision=revision+1 WHERE id=30');
    $reject(static fn()=> $send(['action'=>'exchange','invitation_token'=>$categories['token'],'verified_email'=>'klant@example.invalid'],$now),'changed category invalidates invite');
    $db->exec("INSERT INTO office_crm_deal_categories (opportunity_id,category_code,assigned_by) VALUES (30,'kozijnen',4)");
    $db->exec('UPDATE office_crm_opportunities SET revision=revision+1 WHERE id=30');
    $reject(static fn()=> $send(['action'=>'exchange','invitation_token'=>$categories['token'],'verified_email'=>'klant@example.invalid'],$now),'restored category set cannot revive old invitation');
    $closed=$intake->issue(30,101,4,$now);
    $db->exec("UPDATE office_crm_opportunities SET status='closed' WHERE id=30");
    $reject(static fn()=> $send(['action'=>'exchange','invitation_token'=>$closed['token'],'verified_email'=>'klant@example.invalid'],$now),'closed deal invalidates invite');
    echo "DEAL_CUSTOMER_INTAKE_SIGNED_MYSQL_LIFECYCLE_PASS\n";
}
