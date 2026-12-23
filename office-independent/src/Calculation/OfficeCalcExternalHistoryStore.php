<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;
use PDO;

require_once __DIR__.'/OfficeCalcVersionSelection.php';
require_once __DIR__.'/OfficeCalcExternalRevisionPlan.php';
require_once __DIR__.'/OfficeCalcExternalImportPreflight.php';
require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
require_once __DIR__.'/../Approval/OfficeTestSiteAdministratorAccess.php';

/**
 * Append an immutable, inactive native historical version after a server-side
 * source review. A separately gated explicit confirmation can make a stored
 * native revision quotable (read-only), never customer-accepted. The trusted
 * Deal controller can join the two steps atomically. No project, quotation,
 * acceptance or work-budget mutation here. The
 * original verified reader package must remain in the private source store.
 *
 * The supplied loader MUST be a trusted server adapter which reads an already
 * confirmed private review, not a browser/provider payload or request flags.
 * That adapter and real source-review confirmation are separate release gates.
 */
final class OfficeCalcExternalHistoryStore
{
    public const SCHEMA = <<<'SQL'
CREATE TABLE office_calc_external_version_sources (
  version_id BIGINT UNSIGNED NOT NULL,
  calculation_id BIGINT UNSIGNED NOT NULL,
  source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_manifest_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  modified_at_utc VARCHAR(27) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  modified_origin VARCHAR(24) NOT NULL,
  mapping_version VARCHAR(64) NOT NULL,
  review_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  commercial_json LONGTEXT NOT NULL,
  commercial_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reviewed_by BIGINT UNSIGNED NOT NULL,
  confirmed_by BIGINT UNSIGNED NULL,
  confirmed_at DATETIME NULL,
  confirmed_rows_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY(version_id),
  UNIQUE KEY uq_external_calc_source(calculation_id,source_sha256),
  KEY ix_external_calc_date(calculation_id,modified_at_utc),
  FOREIGN KEY(version_id) REFERENCES calculation_versions(id),
  FOREIGN KEY(calculation_id) REFERENCES calculations(id),
  FOREIGN KEY(reviewed_by) REFERENCES office_operator_accounts(id),
  FOREIGN KEY(confirmed_by) REFERENCES office_operator_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;

    public function __construct(private readonly PDO $db) {}

    /** Serialize the global source-hash check without a second registry table. */
    private array $sourceLocks=[];

    private function acquireSourceLock():void
    {
        if($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')return;
        // One short critical section avoids cross-Deal races and InnoDB
        // gap-lock deadlocks on the existing source table (no global hash index).
        $name='brebo_office_calc_source_registry';
        $q=$this->db->prepare('SELECT GET_LOCK(?,10)');
        $q->execute([$name]);
        if((int)$q->fetchColumn()!==1)throw new DomainException('De bronregistratie is bezet. Probeer het opnieuw.');
        $this->sourceLocks[$name]=true;
    }

    private function releaseSourceLocks():void
    {
        if($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'){$this->sourceLocks=[];return;}
        foreach(array_keys($this->sourceLocks) as $name){
            try{$q=$this->db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$name]);}
            finally{unset($this->sourceLocks[$name]);}
        }
    }

    private static function sha(mixed $value): bool
    {
        return is_string($value)&&preg_match('/^[a-f0-9]{64}$/D',$value)===1;
    }

    private static function require(bool $valid,string $reason):void
    {
        if (!$valid) throw new DomainException($reason);
    }

    private function assertTest(bool $confirmedUpload=false):void
    {
        self::require((PHP_SAPI==='cli'||($confirmedUpload&&getenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_CALC_EXTERNAL_PREVIEW_ENABLED')==='enabled')) && getenv('OFFICE_BASE_PATH')==='/office-test'
            && getenv('OFFICE_TEST_CALC_EXTERNAL_HISTORY_ENABLED')==='enabled'
            && getenv('OFFICE_CALC_EXTERNAL_HISTORY_SCHEMA_VERIFIED')==='enabled'
            && getenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED')==='enabled'
            && getenv('OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED')==='enabled'
            && getenv('OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED')==='enabled'
            && getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled'
            && extension_loaded('bcmath'),'Externe historie is nog niet vrijgegeven.');
        $driver=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver==='mysql') {
            self::require(in_array($this->db->query('SELECT DATABASE()')->fetchColumn(),
                ['brebo_office_test','u213420663_office_test','calc_workbench_ci'],true),'Geisoleerde testdatabase vereist.');
        } elseif ($driver==='sqlite') {
            $dbs=$this->db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
            self::require(count($dbs)===1&&$dbs[0]['name']==='main'&&$dbs[0]['file']==='','Alleen in-memory testfixture toegestaan.');
        } else throw new DomainException('Testdatabase vereist.');
    }

    private static function decimal(mixed $value,int $scale):string
    {
        self::require(is_string($value)&&preg_match('/^(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,'.$scale.'})?$/D',$value)===1,
            'Ongeldige commerciële bronwaarde.');
        return $value;
    }

    private static function commercial(array $c,array $checked):string
    {
        $tail=$c['source_commercial_evidence']??null;
        self::require(is_array($tail)&&($tail['contract']??null)==='office-calc-access-commercial-evidence-v1'
            &&($tail['source_sha256']??null)===$checked['source_sha256']
            &&($tail['source_commercial_trace_reconciled']??null)===true
            &&is_array($tail['tail_rows']??null)&&array_is_list($tail['tail_rows'])
            &&count($tail['tail_rows'])>=6&&count($tail['tail_rows'])<=1000,
            'Gecontroleerde commerciële bronstaart vereist.');
        foreach (['native_commercial_binding_verified','source_identity_verified','canonical_import_performed','import_approved'] as $key)
            self::require(($tail[$key]??null)===false,'Onjuiste bronreviewgrens.');
        $direct=self::decimal($tail['direct_source_decimal']??null,24);
        self::require(bccomp($direct,$checked['direct_total'],24)===0,'Commerciële grondslag wijkt af.');
        $ex=self::decimal($tail['sale_ex_vat_display']??null,2);
        $vat=self::decimal($tail['vat_display']??null,2);
        $incl=self::decimal($tail['sale_incl_vat_display']??null,2);
        self::require(bccomp(bcadd($ex,$vat,2),$incl,2)===0&&bccomp($ex,'9999999999.99',2)<=0,
            'Commerciële eindtotalen wijken af.');
        $json=json_encode($tail,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        self::require(strlen($json)<=2000000,'Commerciële bronstaart te groot.');
        return $json;
    }

    /** Validate exact native readback, also on an idempotent retry. */
    private function verifyStored(int $version,int $native,array $c,array $checked,array $tail,
        string $expectedStatus=OfficeCalcVersionSelection::EXTERNAL_HISTORY):void
    {
        // Reconcile readback of stored fields before any commit; never
        // assume a DB driver preserved precision or source metadata.
        $q=$this->db->prepare('SELECT * FROM calculation_lines WHERE version_id=? ORDER BY sort_order,id');
        $q->execute([$version]);$saved=$q->fetchAll(PDO::FETCH_ASSOC);
        self::require(count($saved)===count($c['pairs']),'Native regels ontbreken.');
        $pairs=$c['pairs'];
        foreach ($saved as $index=>$row) {
            $original=$pairs[$index]['row'];
            $prefix=bccomp($original['labour_unit_cost'],'0',4)>0?'L':'M';
            self::require((int)$row['sort_order']===$index+1&&$row['parent_id']===null
                &&$row['code']===$prefix.':ext-'.($index+1),'Native regelidentiteit gewijzigd.');
            foreach (['line_type','description','unit','source_details','calc_labor_driver'] as $key)
                self::require($row[$key]===$original[$key],'Native bronveld wijkt af na opslag.');
            foreach (['quantity',...array_values(OfficeCalcLineRules::COSTS),'calc_labor_norm','calc_labor_hours','calc_labor_hourly_rate'] as $key) {
                if ($original[$key]===null) self::require($row[$key]===null,'Native nullwaarde gewijzigd.');
                else self::require($row[$key]!==null&&bccomp((string)$row[$key],$original[$key],24)===0,'Native precisie gewijzigd.');
                $row[$key]=$original[$key]; // validated exact representation; PDO may omit trailing zeroes in fixtures
            }
            $pairs[$index]['row']=$row;
        }
        OfficeCalcExternalImportPreflight::review($c['source_sha256'],$c['mapping_version'],$pairs,$c['source_totals']);
        $q=$this->db->prepare('SELECT calculation_id,status,direct_cost,sales_price FROM calculation_versions WHERE id=?');
        $q->execute([$version]);$savedVersion=$q->fetch(PDO::FETCH_ASSOC);
        self::require(is_array($savedVersion)&&(int)$savedVersion['calculation_id']===$native
            &&$savedVersion['status']===$expectedStatus
            &&bccomp((string)$savedVersion['direct_cost'],$checked['direct_total'],8)===0
            &&bccomp((string)$savedVersion['sales_price'],$tail['sale_ex_vat_display'],2)===0,
            'Native revisiegrondslag wijkt af na opslag.');
    }

    /** Exact commercial snapshot for the existing quotation engine. No native
     * percentage approximation, recalculation, customer acceptance or writes.
     * Reads are available to authenticated quotation callers under their lock.
     */
    public static function confirmedCommercialSnapshot(PDO $db,int $version):array
    {
        self::require($db->inTransaction()&&getenv('OFFICE_BASE_PATH')==='/office-test'
            &&getenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED')==='enabled'
            &&getenv('OFFICE_CALC_EXTERNAL_HISTORY_SCHEMA_VERIFIED')==='enabled'
            &&extension_loaded('bcmath'),'Externe bronprijs is niet vrijgegeven.');
        $driver=$db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if($driver==='mysql') self::require(in_array($db->query('SELECT DATABASE()')->fetchColumn(),
            ['brebo_office_test','u213420663_office_test','calc_workbench_ci'],true),'Testdatabase vereist.');
        elseif($driver==='sqlite') {
            $dbs=$db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
            self::require(count($dbs)===1&&$dbs[0]['name']==='main'&&$dbs[0]['file']==='','Alleen in-memory testfixture toegestaan.');
        } else throw new DomainException('Testdatabase vereist.');
        $q=$db->prepare('SELECT s.*,v.version_no,v.status,v.direct_cost,v.sales_price FROM office_calc_external_version_sources s
            JOIN calculation_versions v ON v.id=s.version_id AND v.calculation_id=s.calculation_id WHERE s.version_id=?');
        $q->execute([$version]);$s=$q->fetch(PDO::FETCH_ASSOC);
        self::require(is_array($s)&&$s['status']===OfficeCalcVersionSelection::EXTERNAL_CONFIRMED
            &&(int)$s['confirmed_by']>0&&is_string($s['confirmed_at'])&&$s['confirmed_at']!==''
            &&self::sha($s['confirmed_rows_sha256'])&&self::sha($s['review_sha256'])
            &&self::sha($s['source_sha256'])&&self::sha($s['commercial_sha256'])&&self::sha($s['source_manifest_sha256'])
            &&hash_equals($s['commercial_sha256'],hash('sha256',(string)$s['commercial_json'])),
            'Bevestigde externe bronbinding ontbreekt of is beschadigd.');
        $q=$db->prepare('SELECT * FROM calculation_lines WHERE version_id=? ORDER BY sort_order,id');
        $q->execute([$version]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        self::require(count($rows)>0&&hash_equals($s['confirmed_rows_sha256'],hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))),
            'Bevestigde bronregels zijn gewijzigd.');
        $tail=json_decode($s['commercial_json'],true,32,JSON_THROW_ON_ERROR);
        $direct=self::decimal($tail['direct_source_decimal']??null,24);
        $sale=self::decimal($tail['sale_ex_vat_display']??null,2);
        $vat=self::decimal($tail['vat_display']??null,2);$incl=self::decimal($tail['sale_incl_vat_display']??null,2);
        self::require(($tail['source_sha256']??null)===$s['source_sha256']&&($tail['source_commercial_trace_reconciled']??null)===true
            &&bccomp($direct,(string)$s['direct_cost'],24)===0&&bccomp($sale,(string)$s['sales_price'],2)===0
            &&bccomp(bcadd($sale,$vat,2),$incl,2)===0&&bccomp($sale,'0',2)>0&&bccomp($sale,'9999999999.99',2)<=0,
            'Bevestigde commerciële waarden wijken af.');
        $binding=['source_sha256'=>$s['source_sha256'],'source_manifest_sha256'=>$s['source_manifest_sha256'],
            'review_sha256'=>$s['review_sha256'],'commercial_sha256'=>$s['commercial_sha256'],'rows_sha256'=>$s['confirmed_rows_sha256']];
        return ['calculation_version_id'=>$version,'calculation_version'=>(int)$s['version_no'],
            'method'=>'external_confirmed_source','basis'=>'Exact bevestigde originele commerciële bron; geen native herberekening',
            'sales_price_ex_vat'=>bcadd($sale,'0',2),'amount_ex_vat_cents'=>(int)bcmul($sale,'100',0),
            'direct_cost_ex_vat'=>bcadd($direct,'0',8),'vat_amount'=>bcadd($vat,'0',2),'sale_incl_vat'=>bcadd($incl,'0',2),
            'external_source'=>$binding,'source_hash'=>hash('sha256',json_encode($binding,JSON_THROW_ON_ERROR))];
    }

    /** Verified read-only view of the existing canonical external version.
     * Caller establishes session/CRM access; no alternate source or mutation. */
    public static function confirmedWorkbench(PDO $db,int $draft,int $actor,callable $rights,?\Brebo\Office\Documents\OfficeArchiveUpload $uploads=null):?array
    {
        require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
        (new OfficeCalcCrmDraftAccess($db))->assertCanManage($actor,$draft,$rights);
        self::require(!$db->inTransaction(),'Ongeldige werkbanktransactie.');
        $db->beginTransaction();
        try {
            $q=$db->prepare('SELECT c.id,d.opportunity_id FROM calculations c JOIN office_calc_crm_drafts d ON d.calculation_id=c.office_calculation_id WHERE d.id=? AND d.project_id IS NULL AND c.office_project_id IS NULL');
            $q->execute([$draft]);$identity=$q->fetch(PDO::FETCH_ASSOC);
            $version=is_array($identity)?OfficeCalcVersionSelection::current($db,(int)$identity['id']):null;
            if(($version['status']??null)!==OfficeCalcVersionSelection::EXTERNAL_CONFIRMED){$db->commit();return null;}
            $versionId=(int)$version['id'];
            $summary=self::confirmedCommercialSnapshot($db,$versionId);
            $q=$db->prepare('SELECT modified_at_utc,modified_origin,reviewed_by,confirmed_by,commercial_json FROM office_calc_external_version_sources WHERE version_id=?');
            $q->execute([$versionId]);$revision=$q->fetch(PDO::FETCH_ASSOC);
            $q=$db->prepare('SELECT * FROM calculation_lines WHERE version_id=? ORDER BY sort_order,id');
            $q->execute([$versionId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            self::require(is_array($revision)&&hash_equals($summary['external_source']['rows_sha256'],hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))),
                'Bevestigde bronregels zijn gewijzigd.');
            self::require(hash_equals($summary['external_source']['commercial_sha256'],hash('sha256',(string)$revision['commercial_json'])),
                'Bevestigde commerciële bronstaart is gewijzigd.');
            $commercial=json_decode($revision['commercial_json'],true,32,JSON_THROW_ON_ERROR);
            $tail=$commercial['tail_rows']??null;
            self::require(is_array($tail)&&array_is_list($tail)&&count($tail)>=6&&count($tail)<=1000,
                'Bevestigde commerciële bronstaart ontbreekt.');
            $q=$db->prepare('SELECT v.id AS version_id,v.version_no,v.status,s.modified_at_utc,s.modified_origin,
                       s.source_sha256,s.reviewed_by,s.confirmed_by,s.review_sha256
                FROM office_calc_external_version_sources s JOIN calculation_versions v ON v.id=s.version_id
                WHERE s.calculation_id=? ORDER BY s.modified_at_utc,v.version_no');
            $q->execute([(int)$identity['id']]);$sourceHistory=$q->fetchAll(PDO::FETCH_ASSOC);
            foreach($sourceHistory as &$sourceItem){
                $sourceItem['can_promote']=(int)$sourceItem['reviewed_by']===$actor
                    &&($sourceItem['confirmed_by']===null||(int)$sourceItem['confirmed_by']===$actor);
                unset($sourceItem['reviewed_by'],$sourceItem['confirmed_by'],$sourceItem['review_sha256']);
            }
            unset($sourceItem);
            unset($revision['commercial_json']);
            $hours='0.0000';
            foreach($rows as $row){$hours=bcadd($hours,(string)($row['calc_labor_hours']??'0'),4);}
            $db->commit();
            $structure=null;
            // Financial visibility is not expanded into permission to read source
            // text belonging to another uploader. Missing evidence is explicit.
            if((int)$revision['reviewed_by']===$actor&&(int)$revision['confirmed_by']===$actor){
                try {
                    if($uploads===null&&getenv('OFFICE_CALC_PREVIEW_UPLOAD_ROOT')){
                        require_once __DIR__.'/../Documents/OfficeArchiveUpload.php';
                        $uploads=new \Brebo\Office\Documents\OfficeArchiveUpload(getenv('OFFICE_CALC_PREVIEW_UPLOAD_ROOT'));
                    }
                    $review=$uploads?->readCalcConfirmation((string)$actor,(int)$identity['opportunity_id'],$summary['external_source']['review_sha256']);
                    if($review!==null)$structure=self::workbenchStructure($review,$summary['external_source'],$draft,(int)$identity['id'],$rows);
                } catch(\DomainException|\RuntimeException|\JsonException $e){$structure=null;}
            }
            unset($revision['reviewed_by'],$revision['confirmed_by']);
            return ['summary'=>$summary,'revision'=>$revision,'lines'=>$rows,'hours'=>$hours,'deal_id'=>(int)$identity['opportunity_id'],
                'structure'=>$structure,'tail'=>$tail,'source_history'=>$sourceHistory];
        } catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    /** Source-only presentation; does not add financial or editable native rows. */
    private static function workbenchStructure(array $review,array $binding,int $draft,int $native,array $rows):array
    {
        $source=$review['structure_evidence']??null;
        self::require(($review['contract']??null)==='office-calc-confirmed-external-structure-archive-v1'
            &&($review['draft_id']??null)===$draft&&($review['native_calculation_id']??null)===$native
            &&($review['structure_archive_confirmed']??null)===true&&is_array($source)
            &&($source['source_sha256']??null)===$binding['source_sha256']
            &&($source['source_manifest_sha256']??null)===$binding['source_manifest_sha256'],'Bronstructuur wijkt af.');
        OfficeCalcExternalImportPreflight::reviewStructure($source);
        $pairs=$source['native_candidate']['pairs'];
        self::require(count($pairs)===count($rows),'Bronregels ontbreken.');
        $price=[];
        foreach($pairs as $i=>$pair){
            $row=$rows[$i];$prefix=bccomp($pair['row']['labour_unit_cost'],'0',4)>0?'L':'M';
            self::require($row['code']===$prefix.':ext-'.($i+1)&&$row['description']===$pair['row']['description'],'Bronregel wijkt af.');
            $price[(int)substr($pair['source_key'],5)]=$row;
        }
        $clean=static fn(string $v):string=>$v==='__OFFICE_NULL_REVIEW__'?'':$v;
        $nodes=[];$children=[];
        foreach($source['records'] as $link){
            $id=$link['ordinal'];$r=$source['source_records'][$id-1];$kind=$link['kind'];
            if($kind==='closure_candidate')continue;
            $nodes[$id]=['kind'=>$kind,'description'=>$clean($r['omschrijving']??''),'memo'=>$clean($r['memotekst']??''),
                'source_code'=>$clean($r['stuurcode']??''),'group'=>$r['groep'],'paragraph'=>$r['paragraaf'],
                'position'=>$clean($r['volgnr']??''),'tabs'=>$clean($r['tabs']??''),'financial'=>$price[$id]??null];
            $children[$link['parent_ordinal']??0][]=$id;
        }
        $sort=static function(int $a,int $b)use($nodes):int{
            $x=$nodes[$a];$y=$nodes[$b];
            foreach(['group','paragraph','position','tabs'] as $key){
                $c=strnatcmp($x[$key],$y[$key]);if($c!==0)return $c;
            }
            return $a<=>$b;
        };
        $ordered=[];
        $walk=static function(int $parent)use(&$walk,&$ordered,$children,$nodes,$sort):array{
            $ids=$children[$parent]??[];usort($ids,$sort);
            $total='0.0000';$complete=true;
            foreach($ids as $id){
                $node=$nodes[$id];$position=count($ordered);$ordered[]=$node;
                [$hours,$known]=$walk($id);
                $line=$node['financial'];
                if($line!==null){
                    $value=$line['calc_labor_hours']??null;
                    if($value!==null&&$value!=='')$hours=bcadd($hours,(string)$value,4);
                    elseif(bccomp((string)$line['labour_unit_cost'],'0',4)!==0)$known=false;
                }
                $ordered[$position]['hours']=$hours;
                $ordered[$position]['hours_complete']=$known;
                $total=bcadd($total,$hours,4);$complete=$complete&&$known;
            }
            return [$total,$complete];
        };
        $walk(0);
        self::require(count($ordered)===count($nodes),'Bronstructuur is onvolledig.');
        return $ordered;
    }

    /** Authenticated Deal controller only: exact received upload + explicit
     * operator confirmation, no calculation editor, one canonical transaction.
     * The browser supplies IDs, original date/price and consent, never rows.
     */
    public function importConfirmedUpload(int $deal,int $dealRevision,int $actor,string $job,string $previewSha,
        string $modifiedUtc,string $sale,callable $rights,\Brebo\Office\Documents\OfficeArchiveUpload $uploads):array
    {
        $this->assertTest(true);
        self::require(getenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_CALC_EXTERNAL_PREVIEW_ENABLED')==='enabled'
            &&getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')==='enabled'
            &&min($deal,$dealRevision,$actor)>0&&self::sha($previewSha)
            &&preg_match('/^[a-f0-9]{32}$/D',$job)===1&&!$this->db->inTransaction(),
            'Externe import is niet vrijgegeven.');
        $this->db->beginTransaction();
        try {
            $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$this->db->prepare('SELECT revision,stage,status FROM office_crm_opportunities WHERE id=?'.$lock);
            $q->execute([$deal]);$d=$q->fetch(PDO::FETCH_ASSOC);
            self::require(is_array($d)&&(int)$d['revision']===$dealRevision&&$d['status']==='open'
                &&in_array($d['stage'],['prospect','opportunity','proposal','negotiation'],true)
                &&$rights($this->db,$actor,$deal)===true,'Actuele open Deal en CRM-recht vereist.');
            $q=$this->db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1'.$lock);
            $q->execute([$actor]);self::require($q->fetchColumn()!==false
                &&(new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($this->db))->isAuthorized((string)$actor,true),
                'Bevoegde Office-test beheerder vereist.');

            // Re-read and hash-check the complete original package before any
            // canonical write. Browser fields never contain native rows.
            $embeddedRevision=null;
            $evidenceJson=$uploads->loadCalcPreviewEvidence((string)$actor,$deal,$dealRevision,$job,$previewSha,true,$embeddedRevision);
            if($embeddedRevision!==null) {
                self::require($modifiedUtc===''||$modifiedUtc===$embeddedRevision['modified_at_utc'],
                    'Handmatige datum wijkt af van interne WpCalc-datum.');
                $sourceRevision=$embeddedRevision;
            } else {
                self::require($modifiedUtc!=='','Originele wijzigingsdatum ontbreekt; bevestig een UTC-bestandsdatum.');
                $sourceRevision=['modified_at_utc'=>$modifiedUtc,'modified_origin'=>'filesystem_modified'];
            }
            $e=json_decode($evidenceJson,true,32,JSON_THROW_ON_ERROR);
            $candidate=$e['native_candidate'];$sourcePrice=$candidate['source_commercial_evidence']['sale_ex_vat_display'];
            self::require(bccomp(self::decimal($sale,2),$sourcePrice,2)===0&&bccomp($sale,'0',2)>0,
                'Bevestig de exacte oorspronkelijke verkoopwaarde.');

            $q=$this->db->prepare('SELECT id,calculation_id,project_id FROM office_calc_crm_drafts WHERE opportunity_id=?'.$lock);
            $q->execute([$deal]);$drafts=$q->fetchAll(PDO::FETCH_ASSOC);
            self::require(count($drafts)<=1,'Kies eerst expliciet één canonieke calculatie.');
            $newDraft=$drafts===[];
            if($newDraft) {
                $this->db->exec('INSERT INTO office_calc_calculations(project_id) VALUES(NULL)');
                $identity=(int)$this->db->lastInsertId();
                $q=$this->db->prepare('INSERT INTO office_calc_crm_drafts(opportunity_id,crm_revision,created_by,project_id,calculation_id) VALUES(?,?,?,NULL,?)');
                $q->execute([$deal,$dealRevision,$actor,$identity]);$draft=(int)$this->db->lastInsertId();
                require_once __DIR__.'/../Crm/OfficeOrderNumbers.php';
                \Brebo\Office\Crm\OfficeOrderNumbers::reserve($this->db,'calculation_id',$identity);
            } else {
                $draft=(int)$drafts[0]['id'];$identity=(int)$drafts[0]['calculation_id'];
                self::require($drafts[0]['project_id']===null,'Calculatie is al overgedragen.');
            }

            $audit=new OfficeCalcDraftCollaboration($this->db);
            self::require($audit->canEdit($actor,$draft),'Calculatie is niet beschikbaar voor deze beheerder.');
            $state=$audit->state($draft);
            if($newDraft) {
                self::require($state['calculation']===null,'Nieuwe Deal heeft al een native calculatie-identiteit.');
                $q=$this->db->prepare("INSERT INTO calculations(office_project_id,office_calculation_id,code,title,status) VALUES(NULL,?,?,?,'draft')");
                $q->execute([$identity,'CRM-DRAFT-'.$draft,'CRM calculatie #'.$draft]);
                $native=(int)$this->db->lastInsertId();
                OfficeCalcVersionSelection::initialNumber($this->db,$native);
                $q=$this->db->prepare("INSERT INTO calculation_versions(calculation_id,version_no,status) VALUES(?,1,'draft')");
                $q->execute([$native]);
            } else {
                self::require(is_array($state['calculation'])&&$state['version']!==null
                    &&($state['calculation']['status']??null)==='draft'
                    &&in_array(($state['version']['status']??null),['draft',OfficeCalcVersionSelection::EXTERNAL_CONFIRMED],true),
                    'De bestaande calculatie is vergrendeld of niet beschikbaar voor een bronrevisie.');
                $native=(int)$state['calculation']['id'];
            }

            $state=$audit->state($draft);
            $review=['contract'=>'office-calc-confirmed-external-structure-archive-v1','draft_id'=>$draft,'native_calculation_id'=>$native,
                'reviewed_by'=>$actor,'deal_revision'=>$dealRevision,'source_retained'=>true,'identity_confirmed'=>true,'mapping_complete'=>false,
                'archive_only'=>true,'structure_archive_confirmed'=>true,'source_manifest_sha256'=>$e['source_manifest_sha256'],
                'upload_job_id'=>$job,'preview_review_sha256'=>$previewSha,
                'revision'=>['calculation_id'=>$native,'source_sha256'=>$e['source_sha256'],...$sourceRevision],
                'structure_evidence'=>$e];
            $raw=json_encode($review,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            $reviewSha=hash('sha256',$raw);$loader=static fn()=>$raw;

            if(!$newDraft) {
                // A later upload is a source revision of the SAME canonical
                // calculation. It is archived and audited, but never replaces
                // the active editable/confirmed revision or creates a new Deal
                // draft, calculation identity, quote or project.
                $stored=$this->appendInternal($draft,$actor,$audit->token($state),$reviewSha,$rights,$loader,true);
                if($stored['status']!=='already_registered')
                    $uploads->retainCalcConfirmation((string)$actor,$deal,$dealRevision,$job,$previewSha,$reviewSha,$raw);
                $stored['draft_id']=$draft;
                $stored['active_version_changed']=false;
                $stored['approved_for_execution']=false;
                $stored['customer_accepted']=false;
                $this->db->commit();
                return $stored;
            }

            self::require($state['lines']===[]&&($state['version']['status']??null)==='draft',
                'Bestaande actieve calculatie wordt niet overschreven.');
            $stored=$this->appendInternal($draft,$actor,$audit->token($state),$reviewSha,$rights,$loader,true);
            $result=$this->confirmInternal($draft,$actor,$stored['version_id'],$audit->token($audit->state($draft)),$reviewSha,$sale,$rights,$loader,true);
            // Retain the exact wrapper before commit. A failed commit may leave
            // private evidence, never a partial active financial version.
            $uploads->retainCalcConfirmation((string)$actor,$deal,$dealRevision,$job,$previewSha,$reviewSha,$raw);
            $result['draft_id']=$draft;
            $this->db->commit();return $result;
        } catch (\Throwable $e) {
            if($this->db->inTransaction())$this->db->rollBack();throw $e;
        } finally {
            $this->releaseSourceLocks();
        }
    }

    /**
     * Explicit second step: promote a privately reviewed historical source to
     * the read-only, quotable financial basis of an otherwise empty Deal.
     * A source price confirmation is NOT CRM/customer acceptance. The normal
     * quotation approval, issuance, delivery and project handoff still apply.
     */
    public function confirmForQuotation(int $draft,int $actor,int $version,string $expectedRevision,
        string $reviewSha,string $confirmedSaleExVat,callable $rights,callable $loadConfirmedPrivateReview):array
    {
        return $this->confirmInternal($draft,$actor,$version,$expectedRevision,$reviewSha,$confirmedSaleExVat,$rights,$loadConfirmedPrivateReview,false);
    }

    private function confirmInternal(int $draft,int $actor,int $version,string $expectedRevision,
        string $reviewSha,string $confirmedSaleExVat,callable $rights,callable $loadConfirmedPrivateReview,bool $joined):array
    {
        $this->assertTest($joined);
        self::require(getenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED')==='enabled'
            &&min($draft,$actor,$version)>0&&self::sha($reviewSha)&&$this->db->inTransaction()===$joined,
            'Externe financiële vrijgave is niet beschikbaar.');
        if (!$joined) $this->db->beginTransaction();
        try {
            $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.$lock);
            $q->execute([$draft]);self::require($q->fetchColumn()!==false,'Calculatie ontbreekt.');
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor,$draft,$rights);
            $audit=new OfficeCalcDraftCollaboration($this->db);
            self::require($audit->canEdit($actor,$draft)
                &&(new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($this->db))->isAuthorized((string)$actor,true),
                'Bronvrijgave vereist beheer- en calculatierechten.');
            $before=$audit->state($draft);$audit->expect($expectedRevision,$before);
            $native=(int)($before['calculation']['id']??0);
            self::require($native>0&&($before['calculation']['status']??null)==='draft'
                &&($before['version']['status']??null)==='draft'&&$before['lines']===[],
                'Bronvrijgave vereist een lege, niet-geaccepteerde actieve calculatie.');
            $q=$this->db->prepare('SELECT id FROM calculations WHERE id=?'.$lock);
            $q->execute([$native]);self::require($q->fetchColumn()!==false,'Canonieke identiteit ontbreekt.');
            $q=$this->db->prepare("SELECT COUNT(*) FROM calculation_versions WHERE calculation_id=? AND status<>?");
            $q->execute([$native,OfficeCalcVersionSelection::EXTERNAL_HISTORY]);
            self::require((int)$q->fetchColumn()===1,'Bestaande native revisiehistorie mag niet worden vervangen.');
            // Never replace an already used Deal cost basis, even if its active
            // draft now happens to be empty. Any existing quote blocks this path.
            $q=$this->db->prepare('SELECT COUNT(*) FROM office_quotation_budget_bindings WHERE draft_id=?');
            $q->execute([$draft]);self::require((int)$q->fetchColumn()===0,'Bestaande offertegrondslag mag niet worden vervangen.');
            $q=$this->db->prepare('SELECT s.*,v.status AS version_status FROM office_calc_external_version_sources s
                JOIN calculation_versions v ON v.id=s.version_id AND v.calculation_id=s.calculation_id
                WHERE s.calculation_id=? ORDER BY s.modified_at_utc DESC'.$lock);
            $q->execute([$native]);$sources=$q->fetchAll(PDO::FETCH_ASSOC);$selected=$sources[0]??null;
            self::require(is_array($selected)&&(int)$selected['version_id']===$version
                &&$selected['version_status']===OfficeCalcVersionSelection::EXTERNAL_HISTORY
                &&$selected['confirmed_by']===null&&$selected['confirmed_at']===null&&$selected['confirmed_rows_sha256']===null
                &&hash_equals((string)$selected['review_sha256'],$reviewSha),
                'Kies de meest recente onbevestigde bronrevisie.');
            foreach($sources as $source) self::require($source['version_status']===OfficeCalcVersionSelection::EXTERNAL_HISTORY,
                'Een eerder vrijgegeven bron moet via formeel revisiebeheer worden vervangen.');
            $raw=$loadConfirmedPrivateReview($draft,(int)$selected['reviewed_by'],$reviewSha);
            self::require(is_string($raw)&&strlen($raw)<=8000000&&hash_equals($reviewSha,hash('sha256',$raw)),
                'Bewaar de bevestigde, ongewijzigde private bronreview.');
            $review=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
            $structured=($review['contract']??null)==='office-calc-confirmed-external-structure-archive-v1';
            self::require(($structured||($review['contract']??null)==='office-calc-confirmed-external-review-v1')
                &&($review['draft_id']??null)===$draft&&($review['native_calculation_id']??null)===$native
                &&($review['reviewed_by']??null)===(int)$selected['reviewed_by']&&($review['source_retained']??null)===true
                &&($review['identity_confirmed']??null)===true
                &&($review['source_manifest_sha256']??null)===$selected['source_manifest_sha256'],
                'Bronidentiteit of private bewaring wijkt af.');
            if ($structured) {
                OfficeCalcExternalImportPreflight::reviewStructure($review['structure_evidence']);
                $candidate=$review['structure_evidence']['native_candidate'];
            } else $candidate=$review['candidate'];
            $checked=OfficeCalcExternalImportPreflight::review($candidate['source_sha256'],$candidate['mapping_version'],
                $candidate['pairs'],$candidate['source_totals']);
            self::require($checked['source_sha256']===$selected['source_sha256']&&$checked['mapping_version']===$selected['mapping_version'],
                'Bronbinding wijkt af.');
            $budget=OfficeCalcExternalImportPreflight::reviewWorkBudgetProjection($candidate,$checked);
            $tailJson=self::commercial($candidate,$checked);$tail=json_decode($tailJson,true,32,JSON_THROW_ON_ERROR);
            self::require(hash_equals((string)$selected['commercial_sha256'],hash('sha256',$tailJson))
                &&hash_equals((string)$selected['commercial_json'],$tailJson)
                &&bccomp(self::decimal($confirmedSaleExVat,2),$tail['sale_ex_vat_display'],2)===0
                &&bccomp($confirmedSaleExVat,'0',2)>0,'Bevestig exact de verkoopwaarde uit de originele bron.');
            $this->verifyStored($version,$native,$candidate,$checked,$tail);
            $q=$this->db->prepare('SELECT * FROM calculation_lines WHERE version_id=? ORDER BY sort_order,id');
            $q->execute([$version]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            $rowsHash=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            $q=$this->db->prepare("UPDATE office_calc_external_version_sources SET confirmed_by=?,confirmed_at=?,confirmed_rows_sha256=?
                WHERE version_id=? AND confirmed_by IS NULL");
            $q->execute([$actor,gmdate('Y-m-d H:i:s'),$rowsHash,$version]);self::require($q->rowCount()===1,'Bronvrijgave is gewijzigd.');
            $q=$this->db->prepare("UPDATE calculation_versions SET status=? WHERE id=? AND calculation_id=? AND status=?");
            $q->execute([OfficeCalcVersionSelection::EXTERNAL_CONFIRMED,$version,$native,OfficeCalcVersionSelection::EXTERNAL_HISTORY]);
            self::require($q->rowCount()===1,'Bronrevisie is gewijzigd.');
            $after=$audit->state($draft);
            self::require((int)$after['version']['id']===$version&&$after['lines']===$rows,'Vrijgegeven bron is niet de actuele native revisie.');
            $after['external_confirmation']=['version_id'=>$version,'review_sha256'=>$reviewSha,'source_sha256'=>$checked['source_sha256'],
                'commercial_sha256'=>$selected['commercial_sha256'],'rows_sha256'=>$rowsHash,'budget_projection'=>$budget,
                'financial_scope_only'=>$structured,'customer_accepted'=>false];
            $audit->record($draft,$actor,'revision_saved','Externe financiële bron en originele verkoopwaarde bevestigd; geen klantacceptatie',$before,$after);
            if (!$joined) $this->db->commit();
            return ['status'=>'external_confirmed','version_id'=>$version,'version_no'=>(int)$after['version']['version_no'],
                'active_version_changed'=>true,'approved_for_execution'=>false,'customer_accepted'=>false,'work_budget_line_count'=>$budget['financial_line_count']];
        } catch (\Throwable $e) {
            if (!$joined && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * The loader returns the exact confirmed review JSON. Its SHA binds the
     * source package, canonical identity, reviewer, date and native mapping.
     * The simple contract still requires a COMPLETE canonical projection.
     * A separately confirmed archive-only contract may retain a complete raw
     * structure in the trusted private review, with only priced native rows.
     * Neither contract creates an active or approved calculation.
     */
    public function append(int $draft,int $actor,string $expectedRevision,string $reviewSha,
        callable $rights,callable $loadConfirmedPrivateReview):array
    {
        return $this->appendInternal($draft,$actor,$expectedRevision,$reviewSha,$rights,$loadConfirmedPrivateReview,false);
    }

    private function appendInternal(int $draft,int $actor,string $expectedRevision,string $reviewSha,
        callable $rights,callable $loadConfirmedPrivateReview,bool $joined):array
    {
        $this->assertTest($joined);
        self::require(min($draft,$actor)>0&&self::sha($reviewSha)&&$this->db->inTransaction()===$joined,
            'Eigen geautoriseerde importtransactie vereist.');
        if (!$joined) $this->db->beginTransaction();
        try {
            $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.$lock);
            $q->execute([$draft]);
            self::require($q->fetchColumn()!==false,'Calculatie ontbreekt.');
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor,$draft,$rights);
            $audit=new OfficeCalcDraftCollaboration($this->db);
            self::require($audit->canEdit($actor,$draft)
                &&(new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($this->db))->isAuthorized((string)$actor,true),
                'Bronimport vereist bestaande beheer- en calculatierechten.');
            $before=$audit->state($draft);
            $audit->expect($expectedRevision,$before);
            $native=(int)($before['calculation']['id']??0);
            self::require($native>0&&($before['calculation']['status']??null)==='draft'
                &&in_array(($before['version']['status']??null),['draft',OfficeCalcVersionSelection::EXTERNAL_CONFIRMED],true),
                'Eerst een bestaande actieve, niet-geaccepteerde calculatie vereist.');
            $q=$this->db->prepare('SELECT id FROM calculations WHERE id=?'.$lock);
            $q->execute([$native]);
            self::require($q->fetchColumn()!==false,'Canonieke identiteit ontbreekt.');

            $raw=$loadConfirmedPrivateReview($draft,$actor,$reviewSha);
            self::require(is_string($raw)&&strlen($raw)<=8000000&&hash_equals($reviewSha,hash('sha256',$raw)),
                'Bevestigde private bronreview ontbreekt of is gewijzigd.');
            $r=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
            $structured=is_array($r)&&($r['contract']??null)==='office-calc-confirmed-external-structure-archive-v1';
            self::require(is_array($r)&&($structured||($r['contract']??null)==='office-calc-confirmed-external-review-v1')
                &&($r['draft_id']??null)===$draft&&($r['native_calculation_id']??null)===$native
                &&($r['reviewed_by']??null)===$actor&&($r['source_retained']??null)===true
                &&($r['identity_confirmed']??null)===true
                &&self::sha($r['source_manifest_sha256']??null)&&is_array($r['revision']??null)
                &&($structured
                    ? (($r['mapping_complete']??null)===false&&($r['archive_only']??null)===true
                        &&($r['structure_archive_confirmed']??null)===true&&is_array($r['structure_evidence']??null)
                        &&!array_key_exists('candidate',$r))
                    : (($r['mapping_complete']??null)===true&&is_array($r['candidate']??null)
                        &&!array_key_exists('structure_evidence',$r))),
                'Bronidentiteit, volledige mapping of archiefreview, en private bewaring vereisen bevestiging.');
            $inventory=null;
            if ($structured) {
                $envelope=$r['structure_evidence'];
                self::require(($envelope['source_manifest_sha256']??null)===$r['source_manifest_sha256'],
                    'Private bronmanifestbinding wijkt af.');
                $inventory=OfficeCalcExternalImportPreflight::reviewStructure($envelope);
                $c=$envelope['native_candidate'];
            } else $c=$r['candidate'];
            self::require(($c['contract']??null)==='office-calc-access-native-candidate-v1'
                &&($c['mapping_version']??null)==='access-v29-simple-direct-candidate-v1'
                &&($c['rate_scope']??null)==='file_level_candidate_only'
                &&is_array($c['pairs']??null)
                &&($structured||(($c['unprojected_data_ordinals']??null)===[]
                    &&($c['source_row_count']??null)===count($c['pairs']))),
                'Onvolledige bronprojectie buiten de bevestigde structuurarchiefroute mag niet worden opgeslagen.');
            foreach (['source_identity_verified','source_rule_semantics_verified','commercial_reconciled',
                      'canonical_import_performed','import_approved'] as $key)
                self::require(($c[$key]??null)===false,'Onjuiste kandidaatreviewgrens.');
            $checked=OfficeCalcExternalImportPreflight::review($c['source_sha256'],$c['mapping_version'],$c['pairs'],$c['source_totals']);
            $commercialJson=self::commercial($c,$checked);
            $reviewContent=$structured?$r['structure_evidence']:$c;
            $reviewContentSha=hash('sha256',json_encode($reviewContent,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            $revision=$r['revision'];
            self::require(($revision['calculation_id']??null)===$native
                &&($revision['source_sha256']??null)===$checked['source_sha256'],
                'Revisie hoort niet bij deze broncalculatie.');
            // Keep the lock until the outer upload transaction commits, so two
            // concurrent Deals cannot both pass the global duplicate check.
            $this->acquireSourceLock();
            // The same exact .calc bytes may belong to only one canonical Office
            // calculation. A second Deal must link to that calculation instead
            // of silently creating a duplicate identity.
            $q=$this->db->prepare('SELECT calculation_id FROM office_calc_external_version_sources WHERE source_sha256=? LIMIT 1'
                .$lock);
            $q->execute([$checked['source_sha256']]);$globalIdentity=$q->fetchColumn();
            self::require($globalIdentity===false||(int)$globalIdentity===$native,
                'Deze .calc-bron is al gekoppeld aan een andere Office-calculatie. Koppel de bestaande calculatie; maak geen duplicaat.');

            $q=$this->db->prepare('SELECT s.version_id,s.source_sha256,s.modified_at_utc,s.modified_origin,
                       s.calculation_id,s.mapping_version,s.commercial_json,s.commercial_sha256,s.source_manifest_sha256,s.review_sha256,v.calculation_id AS native_id,v.status
                FROM office_calc_external_version_sources s JOIN calculation_versions v ON v.id=s.version_id
                WHERE s.calculation_id=?'.$lock);
            $q->execute([$native]);
            $persisted=[];$already=null;
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                self::require((int)$row['native_id']===$native
                    &&in_array($row['status'],[OfficeCalcVersionSelection::EXTERNAL_HISTORY,OfficeCalcVersionSelection::EXTERNAL_CONFIRMED],true)
                    &&hash_equals((string)$row['commercial_sha256'],hash('sha256',(string)$row['commercial_json'])),
                    'Bestaande externe bronbinding is niet intact.');
                $persisted[]=['calculation_id'=>$native,'version_id'=>(int)$row['version_id'],
                    'source_sha256'=>$row['source_sha256'],'modified_at_utc'=>$row['modified_at_utc'],
                    'modified_origin'=>$row['modified_origin']];
                if ($row['source_sha256']===$checked['source_sha256']) $already=$row;
            }
            $plan=OfficeCalcExternalRevisionPlan::plan($native,$persisted,[$revision]);
            self::require($plan['status']==='chronology_proposed','Bronrevisiedatum vereist beoordeling.');
            if ($already!==null) {
                self::require(hash_equals((string)$already['commercial_sha256'],hash('sha256',$commercialJson)),
                    'Bestaande bronrevisie heeft andere commerciële bronwaarden.');
                // Exact source bytes are the idempotency key, but the complete
                // source structure must also match. A new staging job may change
                // the envelope; it may never silently replace text, notes or hierarchy.
                self::require((string)$already['mapping_version']===$checked['mapping_version']
                    &&hash_equals((string)$already['source_manifest_sha256'],(string)$r['source_manifest_sha256']),
                    'Bestaande bronrevisie heeft een andere bronmanifest- of mappingbinding.');
                $q=$this->db->prepare('SELECT after_json FROM office_calc_crm_draft_changes WHERE draft_id=? AND event_kind=? ORDER BY id DESC');
                $q->execute([$draft,'revision_saved']);$priorContentSha=null;$priorReviewSha=null;
                foreach($q->fetchAll(PDO::FETCH_COLUMN) as $auditJson){
                    $event=json_decode((string)$auditJson,true);
                    $binding=$event['external_history']??null;
                    if(is_array($binding)&&($binding['source_sha256']??null)===$checked['source_sha256']){
                        $priorContentSha=$binding['review_content_sha256']??null;
                        $priorReviewSha=$binding['review_sha256']??null;
                        break;
                    }
                }
                self::require(is_string($priorContentSha)
                    ? hash_equals($priorContentSha,$reviewContentSha)
                    : is_string($priorReviewSha)&&hash_equals($priorReviewSha,$reviewSha),
                    'De volledige bronstructuur wijkt af van de eerder vastgelegde revisie.');
                $this->verifyStored((int)$already['version_id'],$native,$c,$checked,
                    json_decode($commercialJson,true,32,JSON_THROW_ON_ERROR),(string)$already['status']);
                if (!$joined) {$this->db->commit();$this->releaseSourceLocks();}
                return ['status'=>'already_registered','version_id'=>(int)$already['version_id'],
                    'active_version_changed'=>false,'approved_for_execution'=>false]
                    +($structured?['structure_archive_only'=>true,'source_record_count'=>$inventory['record_count']]:[]);
            }
            self::require(count($plan['proposals'])===1,'Unieke bronrevisie vereist.');
            $date=$plan['proposals'][0];
            $number=OfficeCalcVersionSelection::nextNumber($this->db,$native);
            $tail=json_decode($commercialJson,true,32,JSON_THROW_ON_ERROR);
            $q=$this->db->prepare('INSERT INTO calculation_versions(calculation_id,version_no,status,direct_cost,sales_price)
                VALUES(?,?,?,?,?)');
            $q->execute([$native,$number,OfficeCalcVersionSelection::EXTERNAL_HISTORY,$checked['direct_total'],$tail['sale_ex_vat_display']]);
            $version=(int)$this->db->lastInsertId();
            self::require($version>0,'Revisie-opslag mislukt.');
            $insert=$this->db->prepare('INSERT INTO calculation_lines(version_id,parent_id,sort_order,line_type,code,description,unit,
                quantity,labour_unit_cost,material_unit_cost,equipment_unit_cost,subcontracting_unit_cost,other_unit_cost,
                calc_labor_norm,calc_labor_hours,calc_labor_hourly_rate,calc_labor_driver,source_details)
                VALUES(?,NULL,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $sort=0;
            foreach ($c['pairs'] as $pair) {
                $row=$pair['row'];
                self::require(mb_strlen($row['description'])<=500&&mb_strlen($row['unit'])<=32,
                    'Bronregel past niet verliesvrij in de native opslag.');
                $prefix=bccomp($row['labour_unit_cost'],'0',4)>0?'L':'M';
                $insert->execute([$version,++$sort,'item',$prefix.':ext-'.$sort,$row['description'],$row['unit'],
                    $row['quantity'],$row['labour_unit_cost'],$row['material_unit_cost'],$row['equipment_unit_cost'],
                    $row['subcontracting_unit_cost'],$row['other_unit_cost'],$row['calc_labor_norm'],$row['calc_labor_hours'],
                    $row['calc_labor_hourly_rate'],$row['calc_labor_driver'],$row['source_details']]);
            }
            $this->verifyStored($version,$native,$c,$checked,$tail);
            $q=$this->db->prepare('INSERT INTO office_calc_external_version_sources
                (version_id,calculation_id,source_sha256,source_manifest_sha256,modified_at_utc,modified_origin,
                mapping_version,review_sha256,commercial_json,commercial_sha256,reviewed_by,created_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([$version,$native,$checked['source_sha256'],$r['source_manifest_sha256'],$date['modified_at_utc'],
                $date['modified_origin'],$checked['mapping_version'],$reviewSha,$commercialJson,hash('sha256',$commercialJson),$actor,gmdate('Y-m-d H:i:s')]);
            $after=$audit->state($draft);
            self::require($audit->token($before)===$audit->token($after),'Actieve calculatie is onverwacht gewijzigd.');
            $after['external_history']=['version_id'=>$version,'version_no'=>$number,
                'source_sha256'=>$checked['source_sha256'],'review_sha256'=>$reviewSha,
                'review_content_sha256'=>$reviewContentSha,'modified_at_utc'=>$date['modified_at_utc']];
            if ($structured) $after['external_history']+=['structure_archive_only'=>true,
                'source_record_count'=>$inventory['record_count'],'record_kinds'=>$inventory['record_kinds'],
                'native_priced_row_count'=>count($c['pairs']),'source_manifest_sha256'=>$r['source_manifest_sha256']];
            $audit->record($draft,$actor,'revision_saved',$structured
                ?'Historische bronstructuur gearchiveerd; alleen financiële projectie':'Historische externe calculatieversie toegevoegd',$before,$after);
            if (!$joined) {$this->db->commit();$this->releaseSourceLocks();}
            return ['status'=>'historical_revision_stored','version_id'=>$version,'version_no'=>$number,
                'active_version_changed'=>false,'approved_for_execution'=>false]
                +($structured?['structure_archive_only'=>true,'source_record_count'=>$inventory['record_count']]:[]);
        } catch (\Throwable $e) {
            if (!$joined && $this->db->inTransaction()) $this->db->rollBack();
            if(!$joined)$this->releaseSourceLocks();
            throw $e;
        }
    }
}
