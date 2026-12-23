<?php
declare(strict_types=1);

// Called only after the existing empty, isolated MariaDB stock-ledger fixture.
function stockWorkspaceHttpTest(PDO $db):void
{
    if($db->query('SELECT DATABASE()')->fetchColumn()!=='office_stock_ledger_ci')throw new RuntimeException('Wrong stock HTTP fixture.');
    require_once dirname(__DIR__).'/src/Resources/OfficeStockWorkspace.php';
    require_once dirname(__DIR__).'/deployment/vps/stock-lot-metadata-migrate.php';
    stockExpect(stockLotMetadataMigrate($db,dirname(__DIR__),false)==='PENDING_LOT_METADATA','Lot metadata plan');
    stockExpect(stockLotMetadataMigrate($db,dirname(__DIR__),true)==='CREATED_REQUIRES_ACTIVATION','Lot metadata additive schema');
    stockExpect(stockLotMetadataMigrate($db,dirname(__DIR__),true)==='ALREADY_REGISTERED','Lot metadata migration repeat');
    // Bind the tested helper to the existing privileged VPS entry point. The
    // production script is not executed against any runtime database in CI.
    $installer=file_get_contents(dirname(__DIR__).'/deployment/vps/material-catalog-install.sh');
    $helper=file_get_contents(dirname(__DIR__).'/deployment/vps/stock-lot-metadata-migrate.php');
    stockExpect(is_string($installer)&&is_string($helper)&&str_contains($installer,sha1('blob '.strlen($helper)."\0".$helper))
        &&str_contains($installer,'--plan-lot-metadata|--apply-lot-metadata')
        &&str_contains($installer,'CONFIRM-OFFICE-TEST-STOCK-LOT-METADATA')
        &&str_contains($installer,"'lot-metadata'=>stockLotMetadataMigrate")
        &&strpos($installer,'gzip -t "$backup"')<strpos($installer,'php "$stage/run.php" --apply'),
        'Privileged installer selects the exact reviewed helper after verified backup');
    $db->exec('CREATE TABLE office_operator_accounts(id BIGINT UNSIGNED PRIMARY KEY,username VARCHAR(100) NOT NULL,active TINYINT NOT NULL,can_edit_crm TINYINT NOT NULL) ENGINE=InnoDB');
    $db->exec('CREATE TABLE office_operator_sessions(token_hash CHAR(64) PRIMARY KEY,operator_id BIGINT UNSIGNED NOT NULL,expires_at DATETIME NOT NULL,revoked_at DATETIME NULL) ENGINE=InnoDB');
    $db->exec('CREATE TABLE office_test_site_administrators(operator_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    $db->exec('CREATE TABLE office_module_permissions(operator_id VARCHAR(128) NOT NULL,module VARCHAR(32) NOT NULL,permission VARCHAR(32) NOT NULL,PRIMARY KEY(operator_id,module,permission)) ENGINE=InnoDB');
    $db->exec("INSERT INTO office_operator_accounts VALUES(10,'Beheerder',1,0),(30,'Magazijn',1,0),(31,'Lezer',1,0),(32,'Geen toegang',1,0),(33,'Inactief',0,0)");
    $db->exec("INSERT INTO office_test_site_administrators VALUES(10)");
    $db->exec("CREATE TABLE IF NOT EXISTS office_project_memberships(
        project_id BIGINT UNSIGNED NOT NULL,operator_id BIGINT UNSIGNED NOT NULL,
        permission VARCHAR(20) NOT NULL,PRIMARY KEY(project_id,operator_id)) ENGINE=InnoDB");
    $db->exec("INSERT IGNORE INTO office_projects(id,title) VALUES(19,'Fixture project 19'),(20,'Fixture project 20')");
    $db->exec("INSERT INTO office_project_memberships(project_id,operator_id,permission) VALUES(19,30,'read'),(20,30,'read')");
    $db->exec("INSERT INTO office_module_permissions VALUES('10','materials','read'),('31','stock','read'),('30','projects','read')");
    $tokens=[];$q=$db->prepare('INSERT INTO office_operator_sessions VALUES(?,?,?,NULL)');
    foreach([10,30,31,32,33] as $actor){$tokens[$actor]=hash('sha256','stock-fixture-token-'.$actor);$q->execute([hash('sha256',$tokens[$actor]),$actor,gmdate('Y-m-d H:i:s',time()+3600)]);}
    // The existing canonical article graph, never a second production catalogue.
    $db->exec('CREATE TABLE brebo_article(id BIGINT UNSIGNED PRIMARY KEY,code VARCHAR(191),description VARCHAR(500),base_unit VARCHAR(32),active TINYINT) ENGINE=InnoDB');
    $db->exec('CREATE TABLE brebo_supplier(id BIGINT UNSIGNED PRIMARY KEY,active TINYINT) ENGINE=InnoDB');
    $db->exec('CREATE TABLE brebo_supplier_article(id BIGINT UNSIGNED PRIMARY KEY,article_id BIGINT UNSIGNED,supplier_id BIGINT UNSIGNED,active TINYINT) ENGINE=InnoDB');
    $db->exec('CREATE TABLE brebo_article_price(id BIGINT UNSIGNED PRIMARY KEY,supplier_article_id BIGINT UNSIGNED,catalog_import_id BIGINT UNSIGNED) ENGINE=InnoDB');
    $db->exec('CREATE TABLE brebo_catalog_import(id BIGINT UNSIGNED PRIMARY KEY,status VARCHAR(20)) ENGINE=InnoDB');
    $db->exec('CREATE TABLE brebo_material_import_reviews(catalog_import_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    $db->exec("INSERT INTO brebo_article VALUES(1,'KIT-01','300 ml','st',1),(101,'HTTP-KIT','Montagekit <fixture>','st',1),(102,'UNREVIEWED','Geen review','st',1),(103,'INACTIVE','Inactief','st',0)");
    $db->exec("INSERT INTO brebo_supplier VALUES(1,1)");
    $db->exec("INSERT INTO brebo_supplier_article VALUES(1,1,1,1),(101,101,1,1),(102,102,1,1),(103,103,1,1)");
    $db->exec("INSERT INTO brebo_catalog_import VALUES(1,'actief'),(2,'actief')");
    $db->exec('INSERT INTO brebo_article_price VALUES(1,1,1),(101,101,1),(102,102,2),(103,103,1)');
    $db->exec('INSERT INTO brebo_material_import_reviews VALUES(1)');

    $dir=sys_get_temp_dir().'/stock-http-'.bin2hex(random_bytes(6));
    if(!mkdir($dir,0700))throw new RuntimeException('Cannot create fixture router.');
    $router=$dir.'/router.php';$target=realpath(dirname(__DIR__).'/public/office-stock.php');
    file_put_contents($router,"<?php\n\$_SERVER['HTTPS']='on';require ".var_export($target,true).";\n");
    $server=stream_socket_server('tcp://127.0.0.1:0',$err,$message);
    if($server===false)throw new RuntimeException('Cannot allocate local port.');
    $address=stream_socket_get_name($server,false);fclose($server);
    $secret=hash('sha256','fixture-stock-csrf');
    $env=getenv();
    foreach([
        'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>'stock.test',
        'OFFICE_TEST_STOCK_ENABLED'=>'enabled','OFFICE_TEST_STOCK_SCHEMA_VERIFIED'=>'enabled','OFFICE_STOCK_HTTP_FIXTURE'=>'enabled','OFFICE_TEST_STOCK_LOT_METADATA_ENABLED'=>'enabled',
        'OFFICE_TEST_STOCK_QUARANTINE_ENABLED'=>'enabled',
        'OFFICE_TEST_STOCK_CSRF_SECRET'=>$secret,
        'OFFICE_INTAKE_PDO_DSN'=>getenv('OFFICE_STOCK_CI_DSN'),'OFFICE_INTAKE_DB_USER'=>getenv('OFFICE_STOCK_CI_USER'),'OFFICE_INTAKE_DB_PASSWORD'=>getenv('OFFICE_STOCK_CI_PASSWORD'),
        'OFFICE_MATERIALS_CANONICAL_SCHEMA_VERIFIED'=>'enabled','OFFICE_MATERIALS_CANONICAL_PDO_DSN'=>getenv('OFFICE_STOCK_CI_DSN'),
        'OFFICE_MATERIALS_CANONICAL_DB_USER'=>getenv('OFFICE_STOCK_CI_USER'),'OFFICE_MATERIALS_CANONICAL_DB_PASSWORD'=>getenv('OFFICE_STOCK_CI_PASSWORD'),'OFFICE_MATERIALS_CANONICAL_TABLE_PREFIX'=>''
    ] as $key=>$value)$env[$key]=(string)$value;
    $process=proc_open([PHP_BINARY,'-S',$address,$router],[0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,null,$env);
    if(!is_resource($process))throw new RuntimeException('Cannot launch HTTP fixture.');
    fclose($pipes[0]);
    $admin='/office-test/instellingen/voorraad';$ops='/office-test/resources/voorraad';
    $send=static function(?int $actor,string $path,?array $post=null,?string $origin='https://stock.test')use($address,$tokens,$secret):array {
        $headers=['Host: stock.test'];
        if($actor!==null)$headers[]='Cookie: office_test_session='.$tokens[$actor];
        if($post!==null){
            $headers[]='Content-Type: application/x-www-form-urlencoded';
            if($origin!==null)$headers[]='Origin: '.$origin;
            if(!array_key_exists('csrf',$post)&&$actor!==null)$post['csrf']=hash_hmac('sha256','stock:'.parse_url($path,PHP_URL_PATH).':'.hash('sha256',$tokens[$actor]),$secret);
        }
        $context=stream_context_create(['http'=>['method'=>$post===null?'GET':'POST','header'=>implode("\r\n",$headers),
            'content'=>$post===null?'':http_build_query($post),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>5]]);
        $body=@file_get_contents('http://'.$address.$path,false,$context);
        $response=$http_response_header??[];
        if($body===false||!isset($response[0])||!preg_match('/\s([0-9]{3})\s/',$response[0],$m))throw new RuntimeException('HTTP fixture request failed.');
        return [(int)$m[1],$body,$response];
    };
    try{
        $ready=false;
        for($i=0;$i<80;$i++){if(($sock=@stream_socket_client('tcp://'.$address,$e,$s,.1))!==false){fclose($sock);$ready=true;break;}usleep(25000);}
        if(!$ready)throw new RuntimeException('HTTP fixture did not start.');
        stockExpect($send(null,$ops)[0]===401,'Stock anonymous denied');
        stockExpect($send(33,$ops)[0]===401,'Inactive actor denied');
        stockExpect($send(32,$ops)[0]===403,'No implicit stock access');
        stockExpect($send(10,$ops)[0]===403,'Site admin not implicitly stock operator');
        stockExpect($send(31,$admin)[0]===403,'Stock read cannot enter Beheer');
        [$status,$body]=$send(10,$admin);
        stockExpect($status===200&&str_contains($body,'Voorraadbeheer')&&str_contains($body,'HTTP-KIT')
            &&str_contains($body,'&lt;fixture&gt;')&&!str_contains($body,'UNREVIEWED')&&!str_contains($body,'INACTIVE'),'Beheer shows only reviewed active canonical articles and escapes source text');
        $create=['action'=>'location','code'=>'HTTP-MAG','name'=>'HTTP magazijn'];
        stockExpect($send(10,$admin,$create+['csrf'=>'invalid'])[0]===403,'Beheer CSRF enforced');
        stockExpect($send(10,$admin,$create,'https://other.test')[0]===403,'Beheer origin enforced');
        stockExpect($send(10,$admin,$create)[0]===303,'Site admin adds location');
        $location=(int)$db->query("SELECT id FROM office_stock_locations WHERE code='HTTP-MAG'")->fetchColumn();
        stockExpect($location>0,'Location persisted in existing ledger');
        stockExpect($send(31,$ops,$create)[0]===403,'Resources does not expose configuration POST');
        stockExpect($send(10,$admin,['action'=>'position','location'=>$location,'article'=>102])[0]===422,'Unreviewed article blocked server-side');
        stockExpect($send(10,$admin,['action'=>'position','location'=>$location,'article'=>101])[0]===303,'Reviewed canonical article linked');
        $position=(int)$db->query("SELECT id FROM office_stock_positions WHERE location_id=$location AND catalogue_article_id=101")->fetchColumn();
        $row=$db->query("SELECT article_code,physical_milli FROM office_stock_positions WHERE id=$position")->fetch(PDO::FETCH_ASSOC);
        stockExpect($row['article_code']==='HTTP-KIT'&&$row['physical_milli']===null,'Unknown opening quantity stays NULL');
        stockExpect($send(10,$admin,['action'=>'position','location'=>$location,'article'=>101])[0]===303
            &&(int)$db->query("SELECT COUNT(*) FROM office_stock_positions WHERE location_id=$location")->fetchColumn()===1,'Article link retry creates no duplicate');
        $policy=['action'=>'policy','position'=>$position,'mode'=>'min_max','min'=>'20','max'=>'60','revision'=>'0','reason'=>'Voorraadnorm'];
        stockExpect($send(10,$admin,array_replace($policy,['min'=>'61']))[0]===422,'Invalid min/max rejected');
        stockExpect($send(10,$admin,$policy)[0]===303,'Beheer stores min/max policy');
        stockExpect($send(10,$admin,$policy)[0]===422,'Stale policy revision rejected');
        $row=$db->query("SELECT min_milli,max_milli,revision FROM office_stock_policies WHERE position_id=$position")->fetch(PDO::FETCH_ASSOC);
        stockExpect((int)$row['min_milli']===20000&&(int)$row['max_milli']===60000&&(int)$row['revision']===1,'Exact policy persisted');
        $grant=['action'=>'permissions','target'=>30,'read'=>'1','count'=>'1','expected_read'=>'0','expected_count'=>'0','reason'=>'Magazijnfunctie'];
        stockExpect($send(10,$admin,array_replace($grant,['read'=>'0']))[0]===422,'Count right cannot stand alone');
        stockExpect($send(10,$admin,$grant)[0]===303,'Beheer explicitly grants stock read/count');
        stockExpect($send(10,$admin,$grant)[0]===422,'Stale permission change rejected');
        $ordinaryPosition=(int)$db->query("SELECT position_id FROM office_stock_reservations WHERE project_id=19 AND baseline_line_id=19 LIMIT 1")->fetchColumn();
        if($ordinaryPosition<1)throw new RuntimeException('Ordinary issued stock fixture unavailable.');
        $stock=stockFixtureService($db);
        $stock->returnIssued(10,19,19,$ordinaryPosition,1000,stockKey('http-quarantine-seed'),'HTTP damaged return',false,'fixture:damage-photo-http');
        [$status,$body]=$send(30,$ops);
        stockExpect($status===200&&str_contains($body,'Materiaal retourmelden')
            &&str_contains($body,'Beschadigd / quarantaine')&&str_contains($body,'Retouren en schadeafhandeling'),
            'Warehouse sees the return intake and quarantine queue, not a mechanic task');
        stockExpect($send(31,$ops,['action'=>'register_return','project'=>'19','baseline_line'=>'19','position'=>(string)$ordinaryPosition,
            'source_type'=>'ordinary','receipt'=>'','quantity'=>'1','condition'=>'damaged','evidence_ref'=>'fixture:unauthorized',
            'reason'=>'Onbevoegd','request_key'=>stockKey('http-unauthorized-return')])[0]===403,
            'Read-only user cannot register a material return');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_module_permissions WHERE operator_id='30' AND module='projects' AND permission='read'")->fetchColumn()===1,'Existing unrelated permissions preserved');
        [$status,$body]=$send(30,$ops.'?position='.$position);
        stockExpect($status===200&&str_contains($body,'Nog niet geteld')&&str_contains($body,'Fysieke telling registreren')
            &&!str_contains($body,'Artikel aan locatie koppelen')&&!str_contains($body,'Voorraadrechten'),'Resources shows operation only, unknown is visible');
        [$status,$body]=$send(31,$ops.'?position='.$position);
        stockExpect($status===200&&!str_contains($body,'Fysieke telling registreren'),'Read-only role has no count form');
        $count=['action'=>'count','position'=>$position,'quantity'=>'12,5','revision'=>'0','request_key'=>stockKey('http-count'),'reason'=>'Telling A'];
        stockExpect($send(31,$ops,$count)[0]===403,'Reader cannot count by crafted POST');
        stockExpect($send(30,$admin,$count)[0]===403,'Operator cannot enter settings');
        stockExpect($send(10,$admin,$count)[0]===403,'Admin route rejects operational count');
        stockExpect($send(30,$ops,$count+['csrf'=>'invalid'])[0]===403,'Count CSRF enforced');
        stockExpect($send(30,$ops,array_replace($count,['quantity'=>'1,2345']))[0]===422,'Exact precision enforced');
        stockExpect($send(30,$ops,$count)[0]===303&&$send(30,$ops,$count)[0]===303,'Count and replay both accepted without double posting');
        stockExpect((int)$db->query("SELECT physical_milli FROM office_stock_positions WHERE id=$position")->fetchColumn()===12500,'Resources physical count persisted');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_stock_events WHERE position_id=$position AND event_type='count'")->fetchColumn()===1,'Count history is idempotent');
        $damagedPost=['action'=>'register_return','project'=>'19','baseline_line'=>'19','position'=>(string)$ordinaryPosition,
            'source_type'=>'ordinary','receipt'=>'','quantity'=>'1','condition'=>'damaged',
            'evidence_ref'=>'fixture:damage-photo-http-2','reason'=>'Beschadigd retour magazijn',
            'request_key'=>stockKey('http-damaged-return')];
        stockExpect($send(30,$ops,$damagedPost)[0]===303,'Warehouse can register damaged material return');
        $qBefore=(int)$db->query("SELECT quarantined_milli FROM office_stock_positions WHERE id=$ordinaryPosition")->fetchColumn();
        stockExpect($qBefore===2000,'Damaged return is held in quarantine and not free stock');
        $releasePost=['action'=>'resolve_quarantine','project'=>'19','baseline_line'=>'19','position'=>(string)$ordinaryPosition,
            'quantity_milli'=>'1000','receipt'=>'','disposition'=>'release','evidence_ref'=>'fixture:inspection-http',
            'reason'=>'Herkeurd en vrijgegeven','request_key'=>stockKey('http-quarantine-release')];
        stockExpect($send(30,$ops,$releasePost)[0]===303,'Warehouse can release repaired quarantine after inspection');
        stockExpect((int)$db->query("SELECT quarantined_milli FROM office_stock_positions WHERE id=$ordinaryPosition")->fetchColumn()===1000,
            'Partial quarantine release leaves the remaining damaged quantity quarantined');
        [$status,$body]=$send(30,$ops.'?position='.$position);
        stockExpect($status===200&&str_contains($body,'Vrij onder minimum')&&str_contains($body,'Telling A')&&str_contains($body,'12,5'),'Real count and threshold shown; history visible');
        stockExpect($send(30,$ops,array_replace($count,['request_key'=>stockKey('http-stale'),'quantity'=>'5']))[0]===422,'Stale count rejected');
        // Admin and audit writes form one transaction.
        $db->exec("CREATE TRIGGER fixture_fail_stock_settings BEFORE INSERT ON office_stock_settings_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture settings rollback'");
        $failure=$send(10,$admin,array_replace($policy,['revision'=>'1','max'=>'100']));
        $db->exec('DROP TRIGGER fixture_fail_stock_settings');
        stockExpect($failure[0]===503&&(int)$db->query("SELECT max_milli FROM office_stock_policies WHERE position_id=$position")->fetchColumn()===60000,'Policy rollback if audit fails');
        $revoke=array_replace($grant,['read'=>'0','count'=>'0','expected_read'=>'1','expected_count'=>'1','reason'=>'Intrekken']);
        stockExpect($send(10,$admin,$revoke)[0]===303&&$send(30,$ops)[0]===403,'Revoked account denied next request');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_stock_settings_events WHERE subject_type='policy' AND subject_id=$position")->fetchColumn()===1,'Only successful policy change audited');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_stock_settings_events WHERE subject_type='permissions' AND subject_id=30")->fetchColumn()===2,'Grant and revoke audited');
        // Use an already received, project-held warehouse delivery from the
        // main stock fixture. No new or second quantity ledger is introduced.
        $held=$db->query("SELECT a.receipt_id,a.position_id,p.physical_milli,p.reserved_milli,p.revision
            FROM office_stock_receipt_allocations a JOIN office_stock_positions p ON p.id=a.position_id
            JOIN office_stock_locations l ON l.id=p.location_id WHERE l.code='STOCK-H' AND a.held_milli>0 ORDER BY a.receipt_id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        stockExpect(is_array($held),'Existing warehouse receipt fixture available');
        $lotPos=(int)$held['position_id'];$receipt=(int)$held['receipt_id'];$lotUrl=$admin.'?position='.$lotPos;
        $lotRead=$ops.'?position='.$lotPos;
        $snapshot=static fn()=> $db->query("SELECT physical_milli,reserved_milli,revision FROM office_stock_positions WHERE id=$lotPos")->fetch(PDO::FETCH_ASSOC);
        $beforeLot=$snapshot();
        $policyPost=['action'=>'lot_policy','position'=>$lotPos,'lot_revision'=>'0','method'=>'FEFO','reason'=>'Gecontroleerd etiketbeleid'];
        stockExpect($send(10,$lotUrl)[0]===200&&str_contains($send(10,$lotUrl)[1],'Nog niet ingesteld'),'Unknown lot policy remains unset');
        stockExpect($send(31,$lotRead,$policyPost)[0]===403,'Read-only cannot mutate lot policy');
        stockExpect($send(10,$admin,$policyPost,'https://other.test')[0]===403,'Lot policy origin protected');
        stockExpect($send(10,$admin,$policyPost+['csrf'=>'invalid'])[0]===403,'Lot policy CSRF protected');
        stockExpect($send(10,$admin,$policyPost)[0]===303,'FEFO article policy stored');
        stockExpect($send(10,$admin,$policyPost)[0]===422,'Stale lot policy rejected');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_stock_lot_policy_events WHERE catalogue_article_id=1")->fetchColumn()===1,'Only one policy event');
        $otherPos=(int)$db->query("SELECT id FROM office_stock_positions WHERE catalogue_article_id=1 AND id<>$lotPos LIMIT 1")->fetchColumn();
        stockExpect(str_contains($send(31,$ops.'?position='.$otherPos)[1],'FEFO'),'Same article policy visible across locations');
        $selected=$send(10,$lotUrl.'&lot_receipt='.$receipt);
        stockExpect($selected[0]===200&&str_contains($selected[1],'Partijbewijs ontvangst'),'Existing canonical receipt evidence form');
        $day=new DateTimeImmutable('today',new DateTimeZone('Europe/Amsterdam'));
        $proof=['action'=>'lot_evidence','position'=>$lotPos,'receipt'=>$receipt,'lot_revision'=>'0','single_lot'=>'1','lot_code'=>'LOT-<TEST>',
            'expiry_kind'=>'dated','expires_on'=>$day->modify('+40 days')->format('Y-m-d'),'quality_state'=>'verified_usable',
            'evidence_ref'=>'PRIVATE-FIXTURE-EVIDENCE','reason'=>'Label gecontroleerd'];
        stockExpect($send(31,$ops,$proof)[0]===403,'Reader cannot post evidence');
        stockExpect($send(10,$admin,array_replace($proof,['position'=>$otherPos]))[0]===422,'Receipt cannot attach to another position');
        stockExpect($send(10,$admin,array_replace($proof,['single_lot'=>'0']))[0]===422,'Unconfirmed mixed receipt cannot be usable');
        stockExpect($send(10,$admin,array_replace($proof,['expiry_kind'=>'not_applicable','expires_on'=>'']))[0]===422,'FEFO requires dated evidence');
        stockExpect($send(10,$admin,array_replace($proof,['expires_on'=>$day->format('Y-m-d')]))[0]===422,'Expiry on today not usable');
        stockExpect($send(10,$admin,array_replace($proof,['expires_on'=>'2027-02-30']))[0]===422,'Invalid calendar date rejected');
        stockExpect($send(10,$admin,$proof)[0]===303,'Verified receipt label saved');
        stockExpect($send(10,$admin,$proof)[0]===422,'Stale label revision rejected');
        [$lotStatus,$lotBody]=$send(31,$lotRead);
        stockExpect($lotStatus===200&&str_contains($lotBody,'LOT-&lt;TEST&gt;')&&str_contains($lotBody,'Label gecontroleerd')
            &&!str_contains($lotBody,'PRIVATE-FIXTURE-EVIDENCE')&&!str_contains($lotBody,'Partijbewijs opslaan'),'Reader sees escaped label and status, not private evidence or forms');
        stockExpect($snapshot()===$beforeLot,'Metadata does not affect stock balance, reservations or revision');
        $policyChange=array_replace($policyPost,['lot_revision'=>'1','method'=>'FIFO','reason'=>'Herbeoordeling methode']);
        stockExpect($send(10,$admin,$policyChange)[0]===303&&str_contains($send(31,$lotRead)[1],'Beleid / label opnieuw beoordelen'),'Policy change invalidates incompatible label display');
        $quarantine=array_replace($proof,['lot_revision'=>'1','quality_state'=>'quarantine','reason'=>'Afzonderen na controle']);
        stockExpect($send(10,$admin,$quarantine)[0]===303&&str_contains($send(31,$lotRead)[1],'Quarantaine'),'Quarantine revision visible');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_stock_lot_evidence_events WHERE receipt_id=$receipt")->fetchColumn()===2,'Prior label evidence remains in append-only history');
        stockExpect((int)$db->query("SELECT COUNT(*) FROM office_stock_lot_evidence_events WHERE receipt_id=$receipt AND actor_id=10")->fetchColumn()===2,'Author recorded on both label revisions');
        $db->exec("UPDATE office_development_migrations SET checksum=REPEAT('0',64) WHERE migration_id='stock-lot-metadata-20261213-v1'");
        try{
            stockExpect($send(10,$admin,array_replace($policyChange,['lot_revision'=>'2']))[0]===403,'Unverified migration blocks metadata writes');
            stockExpect($send(31,$lotRead)[0]===200&&str_contains($send(31,$lotRead)[1],'Partijregistratie nog niet geverifieerd'),'Existing stock read stays available on lot schema drift');
        }finally{
            $q=$db->prepare("UPDATE office_development_migrations SET checksum=? WHERE migration_id='stock-lot-metadata-20261213-v1'");
            $q->execute([hash_file('sha256',dirname(__DIR__).'/schema/office-stock-lot-metadata.sql')]);
        }
        stockExpect($snapshot()===$beforeLot,'All lot metadata writes leave physical quantities unchanged');
        echo "OFFICE_STOCK_LOT_METADATA_HTTP=PASS\n";
        echo "OFFICE_STOCK_WORKSPACE_HTTP=PASS\n";
    }finally{
        proc_terminate($process);proc_close($process);
        @unlink($router);@unlink($dir.'/server.log');@rmdir($dir);
    }
}
