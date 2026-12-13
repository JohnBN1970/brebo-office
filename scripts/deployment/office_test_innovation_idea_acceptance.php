<?php
declare(strict_types=1);

use Brebo\Office\Approval\OfficeInnovationIdeaRepository;
use Brebo\Office\Approval\OfficeInnovationIdeaSchema;

function officeTestInnovationIdeaAcceptance(PDO $db, array $fixture): void
{
    require_once dirname(__DIR__,2).'/office-independent/src/Approval/OfficeInnovationIdea.php';
    require_once dirname(__DIR__,2).'/office-independent/src/Approval/OfficeInnovationIdeaSchema.php';
    require_once dirname(__DIR__,2).'/office-independent/src/Approval/OfficeInnovationIdeaRepository.php';
    if (!OfficeInnovationIdeaSchema::ready($db)) throw new RuntimeException('INNOVATION_IDEA_SCHEMA_NOT_READY');
    $ledger=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $ledger->execute([OfficeInnovationIdeaSchema::MIGRATION]);
    $recorded=$ledger->fetchColumn();
    $checksum=hash('sha256',implode(';',OfficeInnovationIdeaSchema::statements()));
    if (!is_string($recorded)||!hash_equals($recorded,$checksum)) throw new RuntimeException('INNOVATION_IDEA_MIGRATION_LEDGER_MISMATCH');

    $admins=$db->query('SELECT admins.operator_id FROM office_test_site_administrators admins
        INNER JOIN office_operator_accounts accounts ON accounts.id=admins.operator_id
        WHERE accounts.active=1 ORDER BY admins.operator_id LIMIT 10')->fetchAll(PDO::FETCH_COLUMN);
    if ($admins===[]) throw new RuntimeException('INNOVATION_IDEA_ACTIVE_REVIEWER_REQUIRED');
    $admin=(string)$admins[0];
    $users=$fixture['users']??[];
    $creator='';
    foreach (['leader','reader','reviewer'] as $role) {
        $candidate=(string)($users[$role]['id']??'');
        if ($candidate!==''&&!in_array($candidate,$admins,true)) {$creator=$candidate;break;}
    }
    if ($creator==='') throw new RuntimeException('INNOVATION_IDEA_NONADMIN_FIXTURE_REQUIRED');
    $repo=new OfficeInnovationIdeaRepository($db);
    $uuid=bin2hex(random_bytes(16));
    $duplicateUuid=bin2hex(random_bytes(16));
    $eventUuid=bin2hex(random_bytes(16));
    $idea=['idea_uuid'=>$uuid,'created_by_operator_id'=>(int)$creator,'category'=>'material',
        'title'=>'FICTIEF acceptatie-idee '.$uuid,'problem'=>'FICTIEF probleem: test gecontroleerde materiaalreststromen.',
        'proposal'=>'FICTIEF voorstel: onderzoek een herbruikbare composietprofielreceptuur.',
        'expected_benefit'=>'FICTIEVE opbrengst: minder primaire grondstoffen.','allow_duplicate'=>false];
    $fixtureIds=[$uuid,$duplicateUuid];
    try {
        $created=$repo->create($creator,$idea);
        if (($created['status']??null)!=='new'||($created['revision']??null)!==1) {
            throw new RuntimeException('INNOVATION_IDEA_CREATE_FAILED');
        }
        $own=$repo->listForOperator($creator);
        if (($own['admin']??true)!==false) throw new RuntimeException('INNOVATION_IDEA_OWNER_SCOPE_FIXTURE_INVALID');
        $ownIds=array_column($own['ideas'],'id');
        if (!in_array($uuid,$ownIds,true)) throw new RuntimeException('INNOVATION_IDEA_OWNER_READ_FAILED');
        $outsider=(string)($users['reviewer']['id']??'');
        if ($outsider===$creator||in_array($outsider,$admins,true)) $outsider=(string)($users['reader']['id']??'');
        if ($outsider!==''&&$outsider!==$creator&&!in_array($outsider,$admins,true)) {
            $other=$repo->listForOperator($outsider);
            if (in_array($uuid,array_column($other['ideas'],'id'),true)) throw new RuntimeException('INNOVATION_IDEA_CROSS_USER_READ');
        }
        $adminView=$repo->listForOperator($admin);
        if (($adminView['admin']??false)!==true||!in_array($uuid,array_column($adminView['ideas'],'id'),true)) {
            throw new RuntimeException('INNOVATION_IDEA_ADMIN_BOARD_READ_FAILED');
        }
        $duplicate=$repo->create($creator,array_replace($idea,['idea_uuid'=>$duplicateUuid]));
        if (($duplicate['duplicate']??false)!==true||empty($duplicate['matches'])) {
            throw new RuntimeException('INNOVATION_IDEA_DUPLICATE_WARNING_FAILED');
        }
        $review=['idea_uuid'=>$uuid,'event_uuid'=>$eventUuid,'actor_operator_id'=>(int)$admin,
            'status'=>'screening','assessment'=>'FICTIEF: eerste screening afgerond.','reason'=>'',
            'priority'=>'high','expected_revision'=>1];
        $transition=$repo->transition($admin,$review);
        if (($transition['revision']??null)!==2||($transition['status']??null)!=='screening') {
            throw new RuntimeException('INNOVATION_IDEA_TRANSITION_FAILED');
        }
        if (empty($repo->transition($admin,$review)['idempotent'])) {
            throw new RuntimeException('INNOVATION_IDEA_IDEMPOTENCY_FAILED');
        }
        try {
            $repo->transition($admin,array_replace($review,['event_uuid'=>bin2hex(random_bytes(16)),'expected_revision'=>1]));
            throw new RuntimeException('INNOVATION_IDEA_STALE_REVISION_ACCEPTED');
        } catch (DomainException $expected) {
            if ($expected->getMessage()==='INNOVATION_IDEA_STALE_REVISION_ACCEPTED') throw $expected;
        }
        try {
            $repo->transition($creator,array_replace($review,['event_uuid'=>bin2hex(random_bytes(16)),'expected_revision'=>2]));
            throw new RuntimeException('INNOVATION_IDEA_NONADMIN_REVIEW_ACCEPTED');
        } catch (DomainException $expected) {
            if ($expected->getMessage()==='INNOVATION_IDEA_NONADMIN_REVIEW_ACCEPTED') throw $expected;
        }
        $largeIds=[];
        $before=$repo->listForOperator($creator)['total'];
        for($i=0;$i<25;$i++){
            $testId=bin2hex(random_bytes(16));
            $fixtureIds[]=$testId;
            $largeIds[]=$testId;
            $repo->create($creator,array_replace($idea,[
                'idea_uuid'=>$testId,'title'=>'FICTIEF paginatest '.$testId,
                'problem'=>str_repeat('p',4000),'proposal'=>str_repeat('v',4000),
                'expected_benefit'=>str_repeat('o',2000),'allow_duplicate'=>true
            ]));
        }
        $first=$repo->listForOperator($creator,1);
        $second=$repo->listForOperator($creator,2);
        $oversized=$repo->listForOperator($creator,PHP_INT_MAX);
        if(count($first['ideas'])!==20||count($second['ideas'])>20
            ||$first['total']!==$before+25||$first['pages']<2
            ||$oversized['page']!==$oversized['pages']
            ||array_intersect(array_column($first['ideas'],'id'),array_column($second['ideas'],'id'))!==[]
            ||array_diff($largeIds,array_merge(array_column($first['ideas'],'id'),array_column($second['ideas'],'id')))!==[]){
            throw new RuntimeException('INNOVATION_IDEA_PAGINATION_FAILED');
        }
        echo "OFFICE_TEST_INNOVATION_IDEA_ACCEPTANCE_PASS\n";
    } finally {
        $find=$db->prepare('SELECT id FROM office_innovation_ideas WHERE idea_uuid IN ('.implode(',',array_fill(0,count($fixtureIds),'?')).')');
        $find->execute($fixtureIds);
        $ids=array_map('intval',$find->fetchAll(PDO::FETCH_COLUMN));
        if ($ids!==[]) {
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $db->prepare('DELETE FROM office_innovation_idea_events WHERE idea_id IN ('.$marks.')')->execute($ids);
            $db->prepare('DELETE FROM office_innovation_ideas WHERE id IN ('.$marks.')')->execute($ids);
        }
    }
}
