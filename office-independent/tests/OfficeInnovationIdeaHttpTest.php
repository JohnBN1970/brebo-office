<?php
declare(strict_types=1);

/** Real controller + Office session cookies + disposable MySQL, no VPS or business data. */
require_once __DIR__.'/../src/Approval/OfficeInnovationIdeaSchema.php';
use Brebo\Office\Approval\OfficeInnovationIdeaSchema;

$dsn=getenv('OFFICE_INNOVATION_CI_DSN');
$user=getenv('OFFICE_INNOVATION_CI_USER');
$password=getenv('OFFICE_INNOVATION_CI_PASSWORD');
if ($dsn!=='mysql:host=127.0.0.1;port=3307;dbname=brebo_office_test;charset=utf8mb4'
    || $user!=='innovation_ci' || $password!=='innovation_ci_fixture') {
    throw new RuntimeException('Dedicated disposable loopback innovation fixture required');
}
$db=new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test'
    || (int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0) {
    throw new RuntimeException('Empty innovation CI database required');
}
$root=dirname(__DIR__);
$dir=sys_get_temp_dir().'/office-innovation-http-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700)) throw new RuntimeException('Cannot create temporary fixture');
$process=null;
$created=[];
$checks=0;
$must=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException('INNOVATION_HTTP_FAILED='.$label);
    ++$checks;
};
try{
    $tables=[
        'office_operator_accounts'=>'CREATE TABLE office_operator_accounts (id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL,can_edit_crm TINYINT NOT NULL)',
        'office_operator_sessions'=>'CREATE TABLE office_operator_sessions (token_hash CHAR(64) PRIMARY KEY,operator_id BIGINT UNSIGNED,expires_at DATETIME,revoked_at DATETIME NULL)',
        'office_test_site_administrators'=>'CREATE TABLE office_test_site_administrators (operator_id VARCHAR(128) PRIMARY KEY)',
    ];
    foreach($tables as $table=>$sql){$db->exec($sql);$created[]=$table;}
    foreach(OfficeInnovationIdeaSchema::statements() as $sql){
        if(!preg_match('/^CREATE TABLE IF NOT EXISTS (office_innovation_idea(?:s|_events)) \(/',$sql,$m))
            throw new RuntimeException('Unexpected fixture table');
        $db->exec($sql);$created[]=$m[1];
    }
    $must(OfficeInnovationIdeaSchema::ready($db),'schema_ready');
    $db->exec('INSERT INTO office_operator_accounts VALUES (71,1,0),(72,1,0),(73,1,0)');
    $db->exec("INSERT INTO office_test_site_administrators VALUES ('73')");
    $tokens=[];
    $q=$db->prepare('INSERT INTO office_operator_sessions VALUES (?,?,?,NULL)');
    foreach([71,72,73] as $actor){
        $tokens[$actor]=bin2hex(random_bytes(32));
        $q->execute([hash('sha256',$tokens[$actor]),$actor,gmdate('Y-m-d H:i:s',time()+3600)]);
    }
    // Local fixture emulates only TLS termination; the handler itself remains unchanged.
    $router='<?php $_SERVER["HTTPS"]="on"; require '.var_export($root.'/public/office-innovation-ideas.php',true).';';
    file_put_contents($dir.'/router.php',$router);
    $listener=stream_socket_server('tcp://127.0.0.1:0');
    $must(is_resource($listener),'fixture_listener');
    $address=stream_socket_get_name($listener,false);fclose($listener);
    $env=[
        'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>'office-test.brebobv.nl',
        'OFFICE_VPS_TEST_ROUTER_ENABLED'=>'enabled','OFFICE_CRM_SESSION_MODE'=>'enabled',
        'OFFICE_TEST_INNOVATION_IDEAS_ENABLED'=>'enabled',
        'OFFICE_INTAKE_PDO_DSN'=>$dsn,'OFFICE_INTAKE_DB_USER'=>$user,'OFFICE_INTAKE_DB_PASSWORD'=>$password,
    ];
    $process=proc_open([PHP_BINARY,'-S',$address,$dir.'/router.php'],
        [0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,$root,$env);
    $must(is_resource($process),'fixture_server');fclose($pipes[0]);
    $started=false;
    for($i=0;$i<100;$i++){
        if($socket=@stream_socket_client('tcp://'.$address,$errno,$error,0.1)){fclose($socket);$started=true;break;}
        usleep(50000);
    }
    $must($started,'fixture_started');
    $request=static function(int $actor,?array $post=null,string $query='')use($address,$tokens):array{
        $h=curl_init('http://'.$address.'/office-test/ideeenbus'.$query);
        $headers=['Host: office-test.brebobv.nl','Connection: close'];
        if(isset($tokens[$actor]))$headers[]='Cookie: office_test_session='.$tokens[$actor];
        if($post!==null){
            $headers[]='Origin: https://office-test.brebobv.nl';
            $headers[]='Content-Type: application/x-www-form-urlencoded';
            curl_setopt($h,CURLOPT_POST,true);
            curl_setopt($h,CURLOPT_POSTFIELDS,http_build_query($post,'','&',PHP_QUERY_RFC3986));
        }
        curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>$headers,CURLOPT_PROXY=>'']);
        $body=curl_exec($h);
        if(!is_string($body))throw new RuntimeException('Innovation HTTP fixture transport failed');
        $status=(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE);curl_close($h);
        return [$status,$body];
    };
    $form=static function(string $html,string $action):array{
        $doc=new DOMDocument();$previous=libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8" ?>'.$html);
        libxml_clear_errors();libxml_use_internal_errors($previous);
        $xpath=new DOMXPath($doc);$result=[];
        foreach($xpath->query('//form[.//input[@name="form_action" and @value="'.$action.'"]]//input[@type="hidden"]') as $input){
            $result[$input->getAttribute('name')]=$input->getAttribute('value');
        }
        return $result;
    };
    [$status]=$request(0);$must($status===302,'anonymous_redirect');
    [$status,$html]=$request(71);
    $must($status===200&&str_contains($html,'Mijn ideeën'),'authenticated_owner_empty_register');
    $submit=$form($html,'submit');
    $must(isset($submit['request_id'],$submit['csrf']),'submit_form');
    $title='FICTIEF verbetering werkproces '.bin2hex(random_bytes(4));
    $submit+=['category'=>'process','title'=>$title,'problem'=>'Fictief procesprobleem voor acceptatie.',
        'proposal'=>'Fictieve verbetering met een gecontroleerde proef.','benefit'=>'Minder wachttijd.'];
    [$status]=$request(71,$submit);$must($status===303,'submit_redirect');
    [$status,$html]=$request(71);$must($status===200&&str_contains($html,$title),'owner_reads_saved_idea');
    [$status,$html]=$request(72);$must($status===200&&!str_contains($html,$title),'other_owner_cannot_read');
    [$status,$html]=$request(73);$must($status===200&&str_contains($html,'Innovatieboard')&&str_contains($html,$title),'admin_reads_board');
    $must($form($html,'transition')===[]&&$form($html,'feasibility_preview')===[]&&str_contains($html,'Dossier openen'),'compact_board_without_review_forms');
    $detailQuery='?page=1&idea='.$submit['request_id'];
    [$status,$html]=$request(73,null,$detailQuery);
    $must($status===200&&str_contains($html,$title)&&str_contains($html,'Terug naar innovatieboard'),'admin_opens_detail');
    [$otherStatus,$otherHtml]=$request(72,null,$detailQuery);
    $must($otherStatus===200&&!str_contains($otherHtml,$title)&&$form($otherHtml,'transition')===[],'other_owner_cannot_open_detail');
    [$ownerStatus,$ownerHtml]=$request(71,null,$detailQuery);
    $must($ownerStatus===200&&$form($ownerHtml,'transition')===[],'owner_cannot_open_admin_review');
    [$missingStatus,$missingHtml]=$request(73,null,'?page=1&idea='.str_repeat('f',32));
    $must($missingStatus===200&&$form($missingHtml,'transition')===[],'missing_detail_returns_board_without_review');
    $must(!str_contains($html,'data-save-state="saved"')&&str_contains($html,'Nog geen beoordeling opgeslagen'),'initial_dossier_never_claims_saved_review');
    [$forgedStatus,$forgedHtml]=$request(73,null,$detailQuery.'&updated='.$submit['request_id']);
    $must($forgedStatus===200&&!str_contains($forgedHtml,'data-save-state="saved"'),'query_flag_cannot_forge_saved_receipt');
    $review=$form($html,'transition');
    $must(isset($review['idea_id'],$review['event_id'],$review['csrf'],$review['expected_revision']),'review_form');
    $review+=['status'=>'screening','priority'=>'normal','assessment'=>'FICTIEF eerste haalbaarheidsnotitie.',
        'reason'=>'FICTIEF toetsmoment vastgelegd.'];
    [$status]=$request(72,$review);$must($status===403,'nonadmin_review_denied');
    [$status]=$request(73,$review);$must($status===303,'admin_review_saved');
    [$status,$html]=$request(73,null,$detailQuery);
    $must($status===200&&str_contains($html,'Besluitgeschiedenis')&&str_contains($html,$review['reason']),'history_rendered');
    $must(str_contains($html,'data-save-state="saved"')&&str_contains($html,'Laatste beoordeling opgeslagen')
        &&str_contains($html,'Revisie 2 · '.(string)$db->query('SELECT created_at FROM office_innovation_idea_events WHERE revision=2')->fetchColumn()),
        'saved_review_receipt_from_persisted_revision_and_timestamp');
    [$status,$html]=$request(71);$must($status===200&&str_contains($html,$review['assessment']),'owner_reads_review');
    $must((int)$db->query('SELECT COUNT(*) FROM office_innovation_ideas')->fetchColumn()===1,'one_idea');
    $must((int)$db->query('SELECT COUNT(*) FROM office_innovation_idea_events')->fetchColumn()===2,'two_events');
    [$status,$html]=$request(73,null,$detailQuery);
    $research=$form($html,'feasibility_preview');
    $must(isset($research['research_id'],$research['research_csrf'],$research['expected_revision']),'research_form');
    $must(!str_contains($html,'AI-onderzoeksconcept maken'),'AI_disabled_by_default');
    $must(!str_contains($html,'Openbare bronnen onderzoeken'),'web_disabled_by_default');
    [$status]=$request(72,$research+['mode'=>'local']);$must($status===403,'nonadmin_research_denied');
    [$status]=$request(73,array_replace($research,['mode'=>'local','expected_revision'=>'1']));$must($status===422,'stale_research_csrf_denied');
    [$status]=$request(73,$research+['mode'=>'ai','question'=>'Fictieve algemene onderzoeksvraag','public_scope_confirmed'=>'yes']);$must($status===422,'disabled_AI_POST_denied');
    [$status]=$request(73,$research+['mode'=>'web','criterion'=>'technical','question'=>'Fictieve openbare onderzoeksvraag','public_scope_confirmed'=>'yes','web_scope_confirmed'=>'yes']);$must($status===422,'disabled_web_POST_denied');
    [$status,$html]=$request(73,$research+['mode'=>'local']);
    $must($status===200&&str_contains($html,'Onderzoeksconcept voorbereid')&&str_contains($html,'Intellectueel eigendom')&&str_contains($html,'Kleinste toetsbare proef'),'local_research_preview');
    $must(str_contains($html,'data-save-state="draft"')&&!str_contains($html,'data-save-state="saved"'),'unsaved_preview_distinct_from_previous_receipt');
    $must((int)$db->query('SELECT COUNT(*) FROM office_innovation_idea_events')->fetchColumn()===2,'preview_does_not_write');
    $must($db->query('SELECT assessment FROM office_innovation_ideas')->fetchColumn()===$review['assessment'],'preview_preserves_saved_assessment');

    // Exercise the real read-only specialist service under the same disposable database.
    // The injected provider is a closure, never a request parameter or live AI service.
    require_once $root.'/src/Approval/OfficeInnovationFeasibility.php';
    $flags=['OFFICE_BASE_PATH'=>'/office-test','OFFICE_TEST_INNOVATION_IDEAS_ENABLED'=>'enabled',
        'OFFICE_TEST_AI_PROPOSALS_ENABLED'=>'enabled','OFFICE_TEST_AI_INNOVATION_ENABLED'=>'enabled',
        'OFFICE_TEST_AI_INNOVATION_PRIVACY_VERIFIED'=>'enabled','OFFICE_TEST_AI_INNOVATION_WEB_ENABLED'=>'enabled',
        'OFFICE_TEST_AI_INNOVATION_WEB_PRIVACY_VERIFIED'=>'enabled','OFFICE_INTEGRATION_SHARED_SECRET'=>str_repeat('z',32)];
    $old=[];foreach($flags as $key=>$value){$old[$key]=getenv($key);putenv($key.'='.$value);}
    try {
        $question='Fictieve algemene onderzoeksvraag';
        $expected=['kind'=>'innovation_feasibility','category'=>'process','question'=>$question,
            'questionSha256'=>hash('sha256',$question),'public_scope_confirmed'=>true];
        $criteria=array_fill_keys(array_keys(\Brebo\Office\Approval\OfficeInnovationFeasibility::CRITERIA),
            ['hypothesis'=>'Fictieve aanname.','counterpoint'=>'Fictief tegenargument.','verification'=>'Fictieve proef.']);
        $calls=0;
        $specialist=new \Brebo\Office\Approval\OfficeInnovationFeasibility(
            new \Brebo\Office\Approval\OfficeInnovationIdeaRepository($db),
            static function(array $payload)use($must,$expected,$criteria,&$calls):array{
                $must($payload===$expected,'only_cleared_question_and_category_leave_office');++$calls;
                return ['humanReviewRequired'=>true,'suggestedTools'=>[],'source'=>['category'=>$payload['category'],'questionSha256'=>$payload['questionSha256']],
                    'innovationFeasibility'=>['human_review_required'=>true,'criteria'=>$criteria]];
            });
        $input=$research+['mode'=>'ai','question'=>$question,'public_scope_confirmed'=>'yes'];
        $preview=$specialist->preview('73',hash('sha256',$tokens[73]),'https://office-test.brebobv.nl',$input);
        $must($calls===1&&str_contains($preview['note'],'AI-CONCEPT')&&str_contains($preview['note'],$question),'AI_preview_validated_without_external_transport');
        $must((int)$db->query('SELECT COUNT(*) FROM office_innovation_idea_events')->fetchColumn()===2,'AI_preview_no_automatic_write');
        $other=$input;
        $other['research_csrf']=\Brebo\Office\Approval\OfficeInnovationFeasibility::csrf(hash('sha256',$tokens[72]),$other['idea_id'],(int)$other['expected_revision'],$other['research_id']);
        $denied=false;try{$specialist->preview('72',hash('sha256',$tokens[72]),'https://office-test.brebobv.nl',$other);}catch(DomainException){$denied=true;}
        $must($denied&&$calls===1,'nonadmin_denied_before_AI');
        $webCalls=0;
        $webExpected=array_replace($expected,['kind'=>'innovation_web_research','criterion'=>'technical']);
        $webSpecialist=new \Brebo\Office\Approval\OfficeInnovationFeasibility(
            new \Brebo\Office\Approval\OfficeInnovationIdeaRepository($db),
            static function(array $payload)use($must,$webExpected,&$webCalls):array{
                $must($payload===$webExpected,'only_cleared_general_question_category_and_criterion_for_web');++$webCalls;
                return ['humanReviewRequired'=>true,'suggestedTools'=>[],'source'=>['category'=>$payload['category'],'questionSha256'=>$payload['questionSha256'],'criterion'=>$payload['criterion']],
                    'innovationWebResearch'=>['status'=>'sources_found','segments'=>[['text'=>'Fictieve bronbevinding.','citations'=>[1]]],
                        'sources'=>[['url'=>'https://example.org/research','title'=>'Fictieve bron']]]];
            });
        $webInput=array_replace($input,['mode'=>'web','criterion'=>'technical','web_scope_confirmed'=>'yes']);
        $webPreview=$webSpecialist->preview('73',hash('sha256',$tokens[73]),'https://office-test.brebobv.nl',$webInput);
        $must($webCalls===1&&str_contains($webPreview['note'],'https://example.org/research')&&$webPreview['research']['status']==='sources_found','web_preview_keeps_source_links');
        $must((int)$db->query('SELECT COUNT(*) FROM office_innovation_idea_events')->fetchColumn()===2
            &&$db->query('SELECT assessment FROM office_innovation_ideas')->fetchColumn()===$review['assessment'],'web_preview_no_automatic_write');
        $otherWeb=array_replace($other,['mode'=>'web','criterion'=>'technical','web_scope_confirmed'=>'yes']);
        $denied=false;try{$webSpecialist->preview('72',hash('sha256',$tokens[72]),'https://office-test.brebobv.nl',$otherWeb);}catch(DomainException){$denied=true;}
        $must($denied&&$webCalls===1,'nonadmin_denied_before_web');
    } finally {foreach($old as $key=>$value){if($value===false)putenv($key);else putenv($key.'='.$value);}}

    $doc=new DOMDocument();$previous=libxml_use_internal_errors(true);$doc->loadHTML('<?xml encoding="UTF-8" ?>'.$html);
    libxml_clear_errors();libxml_use_internal_errors($previous);
    $xpath=new DOMXPath($doc);$note=$xpath->query('//form[.//input[@name="form_action" and @value="transition"]]//textarea[@name="assessment"]')->item(0)->textContent;
    $must(str_contains($note,'INTERNE ONDERZOEKSOPZET'),'draft_in_existing_review_form');
    $save=$form($html,'transition')+['status'=>'feasibility','priority'=>'normal','assessment'=>$note,'reason'=>'Fictief handmatig beoordeeld.'];
    [$status]=$request(73,$save);$must($status===303,'human_research_save');
    $must((int)$db->query('SELECT COUNT(*) FROM office_innovation_idea_events')->fetchColumn()===3,'research_saved_once_in_existing_history');
    [$status,$savedHtml]=$request(73,null,$detailQuery);
    $must($status===200&&str_contains($savedHtml,'Haalbaarheidsbeoordeling')&&str_contains($savedHtml,'INTERNE ONDERZOEKSOPZET')&&str_contains($savedHtml,$save['reason']),'saved_dossier_reopens_with_history');
    [$status]=$request(73,$research+['mode'=>'local']);$must($status===409,'stale_research_revision_denied');
    // Save two manually reviewed, fictional source notes using the existing HTTP review form.
    // Readiness and archive tests never call an external provider.
    $criterionLabels=\Brebo\Office\Approval\OfficeInnovationFeasibility::webCriteria();
    $archiveNote=static function(string $criterion,int $revision)use($criterionLabels):string{
        return "WEBONDERZOEK — concept; bronnen nog niet onafhankelijk gecontroleerd\nIdeerevisie ".$revision.
            " · 2026-12-13 (UTC)\nCriterium: ".$criterionLabels[$criterion].
            "\nVrijgegeven vraag: Fictieve openbare vraag\n\nFictieve bronbevinding. [bron 1]\n\nBronnen (geraadpleegd 2026-12-13 UTC):\nBron 1: https://example.org/research";
    };
    $firstWeb=$form($savedHtml,'transition')+['status'=>'feasibility','priority'=>'normal','assessment'=>$archiveNote('technical',3),'reason'=>''];
    [$code]=$request(73,$firstWeb);$must($code===303,'human_web_note_saved');
    [$code,$archiveHtml]=$request(73,null,$detailQuery);
    $must($code===200&&str_contains($archiveHtml,'Opgeslagen onderzoeken · 1')&&str_contains($archiveHtml,'idea-saved-tag')
        &&str_contains($archiveHtml,'data-save-state="saved"'),'saved_web_note_visible_in_dossier');
    $secondWeb=$form($archiveHtml,'transition')+['status'=>'feasibility','priority'=>'normal','assessment'=>$archiveNote('risk',4),'reason'=>''];
    [$code]=$request(73,$secondWeb);$must($code===303,'second_criterion_saved');
    [$code,$archiveHtml]=$request(73,null,$detailQuery);
    $must($code===200&&str_contains($archiveHtml,'Opgeslagen onderzoeken · 2')&&str_contains($archiveHtml,'Revisie 4 ·')
        &&str_contains($archiveHtml,'Revisie 5 ·'),'separate_saved_criteria_retained');
    $repo=new \Brebo\Office\Approval\OfficeInnovationIdeaRepository($db);
    // More than the ten displayed history events: no loss of old criterion snapshots.
    for($revision=5;$revision<16;++$revision){
        $repo->transition('73',['actor_operator_id'=>73,'idea_uuid'=>$submit['request_id'],'event_uuid'=>bin2hex(random_bytes(16)),
            'status'=>'feasibility','priority'=>'normal','assessment'=>'FICTIEF latere algemene beoordeling.',
            'reason'=>'','expected_revision'=>$revision]);
    }
    $archive=$repo->researchArchive('73',$submit['request_id'],16,$criterionLabels);
    $must(array_keys($archive)===['technical','risk']&&(int)$archive['technical']['revision']===4
        &&(int)$archive['risk']['revision']===5,'archive_survives_ten_event_history_tail');
    [$code,$archiveHtml]=$request(73,null,$detailQuery);
    $must($code===200&&str_contains($archiveHtml,'Opgeslagen onderzoeken · 2')&&str_contains($archiveHtml,'Revisie 16 ·'),'archive_and_current_review_visible');
    $denied=false;try{$repo->researchArchive('72',$submit['request_id'],16,$criterionLabels);}catch(DomainException){$denied=true;}
    $must($denied,'nonadmin_archive_denied');
    $denied=false;try{$repo->researchArchive('73',$submit['request_id'],15,$criterionLabels);}catch(DomainException){$denied=true;}
    $must($denied,'stale_archive_revision_denied');
    // Real local scenario preview, manual save, report assembly and exports from the saved revision.
    $scenarioForm=$form($archiveHtml,'businesscase_preview');
    $must(isset($scenarioForm['research_csrf'],$scenarioForm['expected_revision']),'scenario_form_available');
    $scenarioForm+=['investment'=>'12000','annual_benefit'=>'8000','annual_cost'=>'2000','horizon'=>'5','assumptions'=>"Fictieve testgrondslag voor financiële berekening.\r\nNog onafhankelijk te toetsen."];
    $eventsBefore=(int)$db->query('SELECT COUNT(*) FROM office_innovation_idea_events')->fetchColumn();
    [$code]=$request(72,$scenarioForm);$must($code===403,'nonadmin_scenario_denied');
    [$code]=$request(73,array_replace($scenarioForm,['annual_cost'=>'']));$must($code===422,'missing_scenario_input_denied');
    $doc=new DOMDocument();$previous=libxml_use_internal_errors(true);$doc->loadHTML('<?xml encoding="UTF-8" ?>'.$archiveHtml);
    libxml_clear_errors();libxml_use_internal_errors($previous);
    $xpath=new DOMXPath($doc);
    $must($xpath->query('//section[@id="businesscase"]//textarea[@name="assumptions" and not(@required)]')->length===1
        &&$xpath->query('//a[@href="#businesscase"]')->length===1,'scenario_visible_and_notes_optional');
    $emptyScenario=array_replace($scenarioForm,['assumptions'=>'']);
    [$code,$emptyHtml]=$request(73,$emptyScenario);
    $must($code===200&&str_contains($emptyHtml,'Nog niet onderbouwd: geen grondslag of bronnen opgegeven.')
        &&str_contains($emptyHtml,'EUR 18.000,00')&&str_contains($emptyHtml,'data-save-state="draft"'),'scenario_empty_notes_calculates_without_inventing_basis');
    unset($emptyScenario['assumptions']);
    [$code,$emptyHtml]=$request(73,$emptyScenario);
    $must($code===200&&str_contains($emptyHtml,'Nog niet onderbouwd: geen grondslag of bronnen opgegeven.'),'scenario_omitted_optional_notes_calculates');
    [$code,$scenarioHtml]=$request(73,$scenarioForm);
    $must($code===200&&str_contains($scenarioHtml,'Businesscaseconcept berekend')&&str_contains($scenarioHtml,'data-save-state="draft"')
        &&str_contains($scenarioHtml,'EUR 18.000,00'),'local_scenario_preview');
    $must(str_contains($scenarioHtml,'data-scenario-state="draft"')&&str_contains($scenarioHtml,'€ 6.000,00')
        &&str_contains($scenarioHtml,'2,00 jaar')&&str_contains($scenarioHtml,'€ 18.000,00')
        &&str_contains($scenarioHtml,'value="12000,00"'),'draft_kpis_and_input_values_visible');
    $must((int)$db->query('SELECT COUNT(*) FROM office_innovation_idea_events')->fetchColumn()===$eventsBefore,'scenario_preview_no_write');
    $doc=new DOMDocument();$previous=libxml_use_internal_errors(true);$doc->loadHTML('<?xml encoding="UTF-8" ?>'.$scenarioHtml);
    libxml_clear_errors();libxml_use_internal_errors($previous);
    $xpath=new DOMXPath($doc);$scenarioNote=$xpath->query('//textarea[@name="assessment"]')->item(0)->textContent;
    $must(str_contains($scenarioNote,"Fictieve testgrondslag voor financiële berekening.\nNog onafhankelijk te toetsen.")&&!str_contains($scenarioNote,"\r"),'browser_multiline_assumptions_normalized');
    $scenarioSave=$form($scenarioHtml,'transition')+['status'=>'feasibility','priority'=>'normal','assessment'=>$scenarioNote,'reason'=>''];
    [$code]=$request(73,$scenarioSave);$must($code===303,'human_scenario_saved');
    [$code,$scenarioSaved]=$request(73,null,$detailQuery);
    $must($code===200&&str_contains($scenarioSaved,'Businesscase (opgeslagen)')&&str_contains($scenarioSaved,'Opgeslagen onderzoeken · 2')
        &&str_contains($scenarioSaved,'data-save-state="saved"'),'scenario_and_research_retained');
    $must(str_contains($scenarioSaved,'data-scenario-state="saved"')&&str_contains($scenarioSaved,'€ 18.000,00')
        &&str_contains($scenarioSaved,'Herberekend uit de opgeslagen scenarionotitie, revisie 17'),'saved_kpis_reopen_with_revision');
    [$code]=$request(73,$scenarioForm);$must($code===409,'stale_scenario_revision_denied');
    $reportQuery=$detailQuery.'&revision=17&view=feasibility-report';
    [$code,$reportHtml]=$request(73,null,$reportQuery);
    $must($code===200&&str_contains($reportHtml,'data-innovation-print="1"')&&str_contains($reportHtml,'Managementsamenvatting')
        &&str_contains($reportHtml,'2 van 10 criteria opgeslagen')&&str_contains($reportHtml,'EUR 18.000,00')
        &&str_contains($reportHtml,'https://example.org/research')&&str_contains($reportHtml,'Bronnen en herleidbaarheid')
        &&str_contains($reportHtml,'Open: nog geen herkenbare gerichte webnotitie'),'saved_report_includes_research_scenario_and_gaps');
    foreach([0,71,72] as $actor){
        [$code,$private]=$request($actor,null,$reportQuery);
        $must($code===($actor===0?302:403)&&!str_contains($private,$title),'report_access_denied_'.$actor);
    }
    [$code]=$request(73,null,$detailQuery.'&revision=16&view=feasibility-report');$must($code===409,'stale_report_denied');
    [$code]=$request(73,$scenarioForm,$reportQuery);$must($code===405,'report_view_never_executes_post');
    [$code,$pdfBytes]=$request(73,null,$detailQuery.'&revision=17&view=feasibility-pdf');
    $must($code===200&&str_starts_with($pdfBytes,'%PDF-1.4')&&str_contains($pdfBytes,'%%EOF')
        &&str_contains($pdfBytes,'18.000,00')&&str_contains($pdfBytes,'revisie 17'),'existing_pdf_renderer_exports_snapshot');
    [$code,$wordBytes]=$request(73,null,$detailQuery.'&revision=17&view=feasibility-word');
    $must($code===200&&str_starts_with($wordBytes,"PK\x03\x04"),'existing_word_renderer_exports_snapshot');
    $wordPath=$dir.'/scenario.docx';file_put_contents($wordPath,$wordBytes);
    $zip=new ZipArchive();$must($zip->open($wordPath)===true,'docx_container_valid');
    $xml=$zip->getFromName('word/document.xml');$zip->close();@unlink($wordPath);
    $must(is_string($xml)&&str_contains($xml,'18.000,00')&&str_contains($xml,'Bronnen en herleidbaarheid')&&str_contains($xml,'revisie 17'),'word_export_content');
    $must((int)$db->query('SELECT COUNT(*) FROM office_innovation_idea_events')->fetchColumn()===$eventsBefore+1,'report_exports_do_not_write');
    // Later notes do not erase an earlier saved businesscase.
    $repo->transition('73',['actor_operator_id'=>73,'idea_uuid'=>$submit['request_id'],'event_uuid'=>bin2hex(random_bytes(16)),
        'status'=>'feasibility','priority'=>'normal','assessment'=>'FICTIEF latere beoordeling na scenario.',
        'reason'=>'','expected_revision'=>17]);
    $savedScenario=$repo->savedBusinessCase('73',$submit['request_id'],18);
    $must((int)$savedScenario['revision']===17&&$savedScenario['assessment']===$scenarioNote,'scenario_survives_later_review');
    [$code,$reportHtml]=$request(73,null,$detailQuery.'&revision=18&view=feasibility-report');
    $must($code===200&&str_contains($reportHtml,'EUR 18.000,00')&&str_contains($reportHtml,'FICTIEF latere beoordeling na scenario.'),'later_report_preserves_scenario_and_current_review');
    // An unsubstantiated scenario can also be saved deliberately; the report retains the warning.
    [$code,$latestHtml]=$request(73,null,$detailQuery);
    $optionalForm=$form($latestHtml,'businesscase_preview')+['investment'=>'12000','annual_benefit'=>'8000','annual_cost'=>'2000','horizon'=>'5'];
    [$code,$optionalHtml]=$request(73,$optionalForm);
    $must($code===200&&str_contains($optionalHtml,'Nog niet onderbouwd:'),'optional_scenario_preview_for_save');
    $doc=new DOMDocument();$previous=libxml_use_internal_errors(true);$doc->loadHTML('<?xml encoding="UTF-8" ?>'.$optionalHtml);
    libxml_clear_errors();libxml_use_internal_errors($previous);
    $xpath=new DOMXPath($doc);
    $optionalNote=$xpath->query('//textarea[@name="assessment"]')->item(0)->textContent;
    [$code]=$request(73,$form($optionalHtml,'transition')+['status'=>'feasibility','priority'=>'normal','assessment'=>$optionalNote,'reason'=>'']);
    $must($code===303,'optional_scenario_explicit_save');
    [$code,$optionalReport]=$request(73,null,$detailQuery.'&revision=19&view=feasibility-report');
    $must($code===200&&str_contains($optionalReport,'Nog niet onderbouwd: geen grondslag of bronnen opgegeven.')
        &&str_contains($optionalReport,'EUR 18.000,00'),'optional_scenario_report_preserves_unknown_basis');
    // A manually edited inconsistent note remains readable, but does not publish misleading KPI cards.
    $repo->transition('73',['actor_operator_id'=>73,'idea_uuid'=>$submit['request_id'],'event_uuid'=>bin2hex(random_bytes(16)),
        'status'=>'feasibility','priority'=>'normal','assessment'=>str_replace('EUR 18.000,00','EUR 999.000,00',$optionalNote),
        'reason'=>'','expected_revision'=>19]);
    [$code,$inconsistentHtml]=$request(73,null,$detailQuery);
    $must($code===200&&!str_contains($inconsistentHtml,'data-scenario-state="saved"')
        &&str_contains($inconsistentHtml,'niet eenduidig herberekenbaar'),'edited_inconsistent_note_does_not_create_kpis');
    echo "OFFICE_INNOVATION_IDEA_HTTP=PASS checks=".$checks."\n";
}finally{
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    foreach(array_reverse($created) as $table)$db->exec('DROP TABLE '.$table);
    @unlink($dir.'/router.php');@unlink($dir.'/server.log');@rmdir($dir);
}
