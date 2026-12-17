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
 * source review. No HTTP endpoint. No project, quotation, acceptance, current
 * draft or work-budget mutation. The original verified reader package must
 * remain in the private source store. Its identity is bound by this record.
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
  created_at DATETIME NOT NULL,
  PRIMARY KEY(version_id),
  UNIQUE KEY uq_external_calc_source(calculation_id,source_sha256),
  KEY ix_external_calc_date(calculation_id,modified_at_utc),
  FOREIGN KEY(version_id) REFERENCES calculation_versions(id),
  FOREIGN KEY(calculation_id) REFERENCES calculations(id),
  FOREIGN KEY(reviewed_by) REFERENCES office_operator_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL;

    public function __construct(private readonly PDO $db) {}

    private static function sha(mixed $value): bool
    {
        return is_string($value)&&preg_match('/^[a-f0-9]{64}$/D',$value)===1;
    }

    private static function require(bool $valid,string $reason):void
    {
        if (!$valid) throw new DomainException($reason);
    }

    private function assertTest():void
    {
        self::require(PHP_SAPI==='cli' && getenv('OFFICE_BASE_PATH')==='/office-test'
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
    private function verifyStored(int $version,int $native,array $c,array $checked,array $tail):void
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
            &&$savedVersion['status']===OfficeCalcVersionSelection::EXTERNAL_HISTORY
            &&bccomp((string)$savedVersion['direct_cost'],$checked['direct_total'],8)===0
            &&bccomp((string)$savedVersion['sales_price'],$tail['sale_ex_vat_display'],2)===0,
            'Native revisiegrondslag wijkt af na opslag.');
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
        $this->assertTest();
        self::require(min($draft,$actor)>0&&self::sha($reviewSha)&&!$this->db->inTransaction(),
            'Eigen geautoriseerde importtransactie vereist.');
        $this->db->beginTransaction();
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
                &&($before['version']['status']??null)==='draft',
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
            $revision=$r['revision'];
            self::require(($revision['calculation_id']??null)===$native
                &&($revision['source_sha256']??null)===$checked['source_sha256'],
                'Revisie hoort niet bij deze broncalculatie.');

            $q=$this->db->prepare('SELECT s.version_id,s.source_sha256,s.modified_at_utc,s.modified_origin,
                       s.calculation_id,s.commercial_json,s.commercial_sha256,s.source_manifest_sha256,s.review_sha256,v.calculation_id AS native_id,v.status
                FROM office_calc_external_version_sources s JOIN calculation_versions v ON v.id=s.version_id
                WHERE s.calculation_id=?'.$lock);
            $q->execute([$native]);
            $persisted=[];$already=null;
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                self::require((int)$row['native_id']===$native&&$row['status']===OfficeCalcVersionSelection::EXTERNAL_HISTORY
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
                // The exact confirmed private review binds raw structure and its
                // ordinal-to-native projection, not merely the financial total.
                self::require(hash_equals((string)$already['source_manifest_sha256'],$r['source_manifest_sha256'])
                    &&hash_equals((string)$already['review_sha256'],$reviewSha),
                    'Bestaande bronrevisie heeft een andere bevestigde reviewbinding.');
                $this->verifyStored((int)$already['version_id'],$native,$c,$checked,json_decode($commercialJson,true,32,JSON_THROW_ON_ERROR));
                $this->db->commit();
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
                'source_sha256'=>$checked['source_sha256'],'review_sha256'=>$reviewSha,'modified_at_utc'=>$date['modified_at_utc']];
            if ($structured) $after['external_history']+=['structure_archive_only'=>true,
                'source_record_count'=>$inventory['record_count'],'record_kinds'=>$inventory['record_kinds'],
                'native_priced_row_count'=>count($c['pairs']),'source_manifest_sha256'=>$r['source_manifest_sha256']];
            $audit->record($draft,$actor,'revision_saved',$structured
                ?'Historische bronstructuur gearchiveerd; alleen financiële projectie':'Historische externe calculatieversie toegevoegd',$before,$after);
            $this->db->commit();
            return ['status'=>'historical_revision_stored','version_id'=>$version,'version_no'=>$number,
                'active_version_changed'=>false,'approved_for_execution'=>false]
                +($structured?['structure_archive_only'=>true,'source_record_count'=>$inventory['record_count']]:[]);
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
