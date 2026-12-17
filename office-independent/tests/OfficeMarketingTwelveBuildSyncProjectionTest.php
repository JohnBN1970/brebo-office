<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingTwelveBuildSyncProjection.php';
use Brebo\Office\Marketing\OfficeMarketingTwelveBuildSyncProjection;

$expect = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$db = new class('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]) extends PDO {
    public bool $readOnly = false;
    public int $reads = 0;
    private function track(string $sql): void {
        if (!$this->readOnly) return;
        if (!preg_match('/^\s*SELECT\b/i', $sql)) throw new RuntimeException('Unexpected write.');
        $this->reads++;
    }
    public function query(string $query, ?int $fetchMode=null, mixed ...$args): PDOStatement|false {
        $this->track($query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$args);
    }
    public function prepare(string $query, array $options=[]): PDOStatement|false {
        $this->track($query);
        return parent::prepare($query,$options);
    }
    public function exec(string $statement): int|false {
        $this->track($statement);
        return parent::exec($statement);
    }
};
$model = new OfficeMarketingTwelveBuildSyncProjection($db);
$db->readOnly = true;
$expect($model->snapshot(false)['state']==='unavailable' && $db->reads===0, 'Disabled access performed a query.');
$expect($model->snapshot(true)['state']==='unavailable', 'Missing schema reported as available.');
$db->readOnly = false;
$db->exec('CREATE TABLE office_twelvebuild_sync_state (id INTEGER PRIMARY KEY,generation INTEGER,last_success_at TEXT,recent_count INTEGER,archive_count INTEGER)');
$db->exec('CREATE TABLE office_twelvebuild_invitations(external_id TEXT PRIMARY KEY,collection TEXT,source_status TEXT,source_last_updated TEXT,project_name TEXT,contractor_name TEXT,contractor_coc TEXT,first_seen_at TEXT,last_seen_at TEXT,seen_generation INTEGER)');
$db->exec('INSERT INTO office_twelvebuild_sync_state VALUES(1,0,NULL,0,0)');
$db->readOnly = true;
$expect($model->snapshot(true)['state']==='not_synced', 'Unrun sync reported as live/empty.');
$db->readOnly = false;
$db->exec("UPDATE office_twelvebuild_sync_state SET generation=2,last_success_at='2026-12-16 07:55:00',recent_count=1,archive_count=10");
$insert=$db->prepare('INSERT INTO office_twelvebuild_invitations VALUES(?,?,?,?,?,?,?,?,?,?)');
foreach(range(1,12) as $id) {
    $insert->execute([(string)$id,$id===11?'recent':'archive','fixture-status','1760000000',
        $id===11?'<script>Fictief</script>':'Fictief project '.$id,'Fictieve aannemer','00123456',
        '2026-12-16 07:30:00','2026-12-16 07:55:00',$id===12?1:2]);
}
$db->readOnly=true;
$db->reads=0;
$data=$model->snapshot(true);
$expect($data['state']==='synced' && $data['counts']===['recent'=>1,'archive'=>10,'history'=>1,'stored'=>12,'current'=>11], 'Counts or history split incorrect.');
$expect(count($data['groups']['recent'])===1 && count($data['groups']['archive'])===10 && count($data['groups']['history'])===1, 'Wrong group membership.');
$expect($db->reads===6,'Unbounded per-row queries.');
$data['relation_candidates']=['12build:11'=>['state'=>'candidate','relation_id'=>1,'display_name'=>'<script>Fictieve relatie</script>']];
$html=OfficeMarketingTwelveBuildSyncProjection::render($data);
$expect(str_contains($html,'data-relation-state="candidate"')&&str_contains($html,'&lt;script&gt;Fictieve relatie&lt;/script&gt;'),'Candidate label missing or unsafe.');
$expect(str_contains($html,'data-provider-metric="current"') && str_contains($html,'>11</strong>'), 'Current count not rendered.');
$expect(str_contains($html,'&lt;script&gt;') && !str_contains($html,'<script>') && !str_contains($html,'<form') && !str_contains($html,'style='), 'View contains unsafe or mutable content.');
$expect(str_contains($html,'00123456') && str_contains($html,'CRM-overdracht is nog niet vrijgegeven.'), 'Source value or review boundary missing.');
$expect(substr_count($html,'data-provider-id=')===12, 'Provider rows not all visible.');
$expect(str_contains($html,'class="mk-provider-board"')
    &&substr_count($html,'class="mk-panel mk-intake mk-provider-column"')===3
    &&substr_count($html,'<summary>Brongegevens en CRM-beoordeling</summary>')===12,
    'Compact source cohort board or expandable CRM context missing.');
$expect(substr_count($html,'Aanvraag openen')===12 && str_contains($html,'?aanvraag=11'), 'Clickable invitation cards missing.');
$filtered=$data;
$filtered['filter']=['url'=>'/office-test/marketing/12build','search'=>'Fictief project 2','cohort'=>'archive'];
$filteredHtml=OfficeMarketingTwelveBuildSyncProjection::render($filtered);
$expect(substr_count($filteredHtml,'data-provider-id=')===1
    &&str_contains($filteredHtml,'data-provider-id="2"')&&!str_contains($filteredHtml,'data-provider-cohort="recent"')
    &&str_contains($filteredHtml,'method="get"')&&str_contains($filteredHtml,'>11</strong>'),
    'Read-only search changed stored counts, escaped its cohort or exposed wrong records.');
$filtered['filter']['search']='<script>no match</script>';
$noMatch=OfficeMarketingTwelveBuildSyncProjection::render($filtered);
$expect(!str_contains($noMatch,'data-provider-id=')&&!str_contains($noMatch,'<script>')
    &&str_contains($noMatch,'&lt;script&gt;no match&lt;/script&gt;')
    &&str_contains($noMatch,'Geen treffers'),'Search did not escape its value or show a genuine no-match state.');
$before=$db->reads;
$expect($model->detail('11',false)['state']==='unavailable' && $db->reads===$before, 'Disabled detail queried source.');
$expect($model->detail('01',true)['state']==='not_found' && $db->reads===$before, 'Noncanonical identity queried source.');
foreach (['11'=>'recent','1'=>'archive','12'=>'history'] as $id=>$cohort) {
    $detail=$model->detail((string)$id,true);
    $expect($detail['state']==='available' && $detail['cohort']===$cohort, 'Detail cohort incorrect.');
}
$expect($model->detail('999',true)['state']==='not_found','Unknown invitation returned data.');
$detailHtml=OfficeMarketingTwelveBuildSyncProjection::renderDetail($model->detail('11',true),'/office-test/marketing/12build');
$expect(str_contains($detailHtml,'&lt;script&gt;Fictief&lt;/script&gt;') && !str_contains($detailHtml,'<script>')
    && str_contains($detailHtml,'data-documents-state="unverified"') && str_contains($detailHtml,'data-communication-state="unverified"')
    && !str_contains($detailHtml,'<form'), 'Detail not escaped, read-only or honest about unverified documents.');
$data['handoff']=['csrf'=>'fixture-token','url'=>'/office-test/marketing/12build','disciplines'=>['bouw'=>'Bouw']];
$reviewHtml=OfficeMarketingTwelveBuildSyncProjection::render($data);
$expect(substr_count($reviewHtml,'<form ')===1 && str_contains($reviewHtml,'name="fingerprint"')
    && str_contains($reviewHtml,'name="confirmed"') && str_contains($reviewHtml,'name="disciplines[]"'),'Only one current review form should exist.');
$db->readOnly=false;
$db->exec('UPDATE office_twelvebuild_sync_state SET recent_count=99');
$db->readOnly=true;
$bad=$model->snapshot(true);
$expect($bad['state']==='unavailable' && $bad['counts']===null && !str_contains(OfficeMarketingTwelveBuildSyncProjection::render($bad),'data-provider-id='), 'Inconsistent snapshot leaked partial rows.');
echo "12Build Marketing provider projection fixtures passed\n";
