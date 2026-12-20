<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use DomainException;
use PDO;
use Throwable;

require_once __DIR__.'/OfficeCalcVersionSelection.php';
require_once __DIR__.'/OfficeCalcExternalRevisionPlan.php';
require_once __DIR__.'/OfficeCalcExternalImportPreflight.php';
require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
require_once __DIR__.'/OfficeCalcHeadingRepository.php';
require_once __DIR__.'/OfficeCalcLineRules.php';
require_once __DIR__.'/../Approval/OfficeTestSiteAdministratorAccess.php';

/**
 * Explicitly copy one immutable .calc source revision into a new editable
 * native Office version. The original source version, quote bindings and
 * private source package remain unchanged. No project or budget handoff.
 */
final class OfficeCalcExternalRevisionPromoter
{
    private const SOURCE_KEY = '_office_external_source_v1';

    public function __construct(private readonly PDO $db) {}

    private function require(bool $valid,string $reason):void
    {
        if(!$valid)throw new DomainException($reason);
    }

    private function assertTest():void
    {
        $this->require((PHP_SAPI==='cli'||(getenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED')==='enabled'
                &&getenv('OFFICE_TEST_CALC_EXTERNAL_PREVIEW_ENABLED')==='enabled'))
            &&getenv('OFFICE_BASE_PATH')==='/office-test'
            &&getenv('OFFICE_TEST_CALC_EXTERNAL_HISTORY_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_CALC_EXTERNAL_CONFIRM_ENABLED')==='enabled'
            &&getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_CALC_EXTERNAL_HISTORY_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED')==='enabled'
            &&getenv('OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_CALC_LABOR_SCHEMA_VERIFIED')==='enabled'
            &&extension_loaded('bcmath'),'Omzetten naar een native revisie is nog niet vrijgegeven.');
        $driver=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if($driver==='mysql'){
            $this->require(in_array($this->db->query('SELECT DATABASE()')->fetchColumn(),
                ['brebo_office_test','u213420663_office_test','calc_workbench_ci'],true),
                'Geïsoleerde Office-testdatabase vereist.');
        }elseif($driver==='sqlite'){
            $dbs=$this->db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
            $this->require(count($dbs)===1&&$dbs[0]['name']==='main'&&$dbs[0]['file']==='',
                'Alleen een in-memory testfixture is toegestaan.');
        }else throw new DomainException('Testdatabase vereist.');
    }

    private static function commercial(array $candidate,array $checked):string
    {
        $tail=$candidate['source_commercial_evidence']??null;
        if(!is_array($tail)||($tail['contract']??null)!=='office-calc-access-commercial-evidence-v1'
            ||($tail['source_sha256']??null)!==$checked['source_sha256']
            ||($tail['source_commercial_trace_reconciled']??null)!==true
            ||!is_array($tail['tail_rows']??null)||!array_is_list($tail['tail_rows'])
            ||count($tail['tail_rows'])<6||count($tail['tail_rows'])>1000)
            throw new DomainException('De oorspronkelijke commerciële bronstaart ontbreekt.');
        foreach(['native_commercial_binding_verified','source_identity_verified','canonical_import_performed','import_approved'] as $key)
            if(($tail[$key]??null)!==false)throw new DomainException('Onjuiste commerciële bronreview.');
        foreach(['direct_source_decimal'=>24,'sale_ex_vat_display'=>2,'vat_display'=>2,'sale_incl_vat_display'=>2] as $key=>$scale){
            $value=$tail[$key]??null;
            if(!is_string($value)||!preg_match('/^(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,'.$scale.'})?$/D',$value))
                throw new DomainException('Ongeldige oorspronkelijke commerciële waarde.');
        }
        if(bccomp($tail['direct_source_decimal'],$checked['direct_total'],24)!==0
            ||bccomp(bcadd($tail['sale_ex_vat_display'],$tail['vat_display'],2),$tail['sale_incl_vat_display'],2)!==0
            ||bccomp($tail['sale_ex_vat_display'],'0',2)<=0
            ||bccomp($tail['sale_ex_vat_display'],'9999999999.99',2)>0)
            throw new DomainException('Commerciële bronbedragen sluiten niet aan.');
        $json=json_encode($tail,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if(strlen($json)>2000000)throw new DomainException('De commerciële bronstaart is te groot.');
        return $json;
    }

    private function tableColumns(string $table):array
    {
        if(!in_array($table,['calculation_lines'],true))throw new DomainException('Ongeldige doeltabel.');
        if($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $q=$this->db->query('PRAGMA table_info('.$table.')');
            return array_fill_keys(array_column($q->fetchAll(PDO::FETCH_ASSOC),'name'),true);
        }
        $q=$this->db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);
        return array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
    }

    private function insertLine(int $version,array $values,array $columns):int
    {
        $required=['version_id','parent_id','sort_order','line_type','code','description','unit','quantity',
            'labour_unit_cost','material_unit_cost','equipment_unit_cost','subcontracting_unit_cost','other_unit_cost','source_details'];
        foreach($required as $field)if(!array_key_exists($field,$columns))throw new DomainException('Native Calc-kolom ontbreekt: '.$field.'.');
        $values['version_id']=$version;
        $insert=[];
        foreach($values as $key=>$value)if(isset($columns[$key])&&$key!=='id')$insert[$key]=$value;
        foreach($required as $field)if(!array_key_exists($field,$insert))throw new DomainException('Native Calc-veld ontbreekt: '.$field.'.');
        $names=array_keys($insert);
        $quoted=array_map(static fn(string $name):string=>chr(96).$name.chr(96),$names);
        $sql='INSERT INTO calculation_lines('.implode(',',$quoted).') VALUES('.implode(',',array_fill(0,count($names),'?')).')';
        $q=$this->db->prepare($sql);$q->execute(array_values($insert));
        $id=(int)$this->db->lastInsertId();
        if($id<1)throw new DomainException('Native calculatieregel kon niet worden aangemaakt.');
        return $id;
    }

    private function linePrefix(array $row):string
    {
        foreach(['labour_unit_cost'=>'L','material_unit_cost'=>'M','equipment_unit_cost'=>'E',
            'subcontracting_unit_cost'=>'S','other_unit_cost'=>'O'] as $field=>$prefix){
            if(bccomp((string)($row[$field]??'0'),'0',4)>0)return $prefix;
        }
        return 'M';
    }

    private function sourceDetails(array $row,array $record,int $ordinal,string $sourceSha,int $sourceVersion):string
    {
        $details=json_decode((string)($row['source_details']??''),true,32,JSON_THROW_ON_ERROR);
        if(!is_array($details)||!is_array($details[OfficeCalcLineRules::KEY]??null))
            throw new DomainException('De oorspronkelijke regelinstellingen zijn niet volledig.');
        $details[self::SOURCE_KEY]=[
            'source_sha256'=>$sourceSha,'source_version_id'=>$sourceVersion,'source_ordinal'=>$ordinal,
            'source_rectype'=>(string)($record['rectype']??'0'),
            'source_group'=>(string)($record['groep']??''),
            'source_paragraph'=>(string)($record['paragraaf']??''),
            'source_position'=>(string)($record['volgnr']??''),
            'source_tabs'=>(string)($record['tabs']??''),
            'source_code'=>(string)($record['stuurcode']??''),
            'memo'=>(string)($record['memotekst']??''),
            'source_unit'=>(string)($record['eenheid']??''),
            'source_quantity'=>(string)($record['aantal']??''),
            'source_price'=>(string)($record['prijs']??''),
            'source_cost_per_unit'=>(string)($record['kosteneh']??''),
            'source_norm'=>(string)($record['norm']??''),
            'source_minutes'=>(string)($record['minuten']??''),
        ];
        $json=json_encode($details,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if(strlen($json)>65000)throw new DomainException('De bronnotitie is te groot voor de bewerkbare calculatieregel.');
        return $json;
    }

    private function noteDetails(array $record,int $ordinal,string $sourceSha,int $sourceVersion,int $part,int $parts):string
    {
        $details=[
            OfficeCalcLineRules::KEY=>['type'=>'note','vat_percent'=>'21.00'],
            self::SOURCE_KEY=>[
                'source_sha256'=>$sourceSha,'source_version_id'=>$sourceVersion,'source_ordinal'=>$ordinal,
                'source_rectype'=>(string)($record['rectype']??'0'),
                'source_group'=>(string)($record['groep']??''),
                'source_paragraph'=>(string)($record['paragraaf']??''),
                'source_position'=>(string)($record['volgnr']??''),
                'source_tabs'=>(string)($record['tabs']??''),
                'source_code'=>(string)($record['stuurcode']??''),
                'memo'=>$part===1?(string)($record['memotekst']??''):'',
                'source_fragment_index'=>$part,'source_fragment_count'=>$parts,
                'source_unit'=>(string)($record['eenheid']??''),
                'source_quantity'=>(string)($record['aantal']??''),
                'source_price'=>(string)($record['prijs']??''),
                'source_cost_per_unit'=>(string)($record['kosteneh']??''),
                'source_norm'=>(string)($record['norm']??''),
                'source_minutes'=>(string)($record['minuten']??''),
            ],
        ];
        $json=json_encode($details,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if(strlen($json)>65000)throw new DomainException('De bronnotitie is te groot voor de bewerkbare calculatie.');
        return $json;
    }

    /** Native descriptions are limited to 500 characters. A source text
     * remains a single logical note; all its ordered, individually editable
     * fragments preserve the entire text without creating any financial line. */
    private static function noteText(array $record,int $ordinal):string
    {
        $description=(string)($record['omschrijving']??'');
        if($description==='__OFFICE_NULL_REVIEW__')$description='';
        $memo=(string)($record['memotekst']??'');
        if(trim($description)===''&&$memo!==''&&$memo!=='__OFFICE_NULL_REVIEW__')$description=$memo;
        if(trim($description)==='')$description='Bronnotitie '.$ordinal;
        if(!mb_check_encoding($description,'UTF-8')||strlen($description)>65000)
            throw new DomainException('Een brontekstregel overschrijdt de veilige bronlimiet.');
        return $description;
    }

    private function verifyRows(array $candidate,array $rows,array $version,array $source):void
    {
        if(count($rows)!==count($candidate['pairs']))throw new DomainException('Het aantal oorspronkelijke financiële regels wijkt af.');
        foreach($candidate['pairs'] as $index=>$pair){
            $row=$rows[$index];$original=$pair['row'];
            $prefix=bccomp((string)$original['labour_unit_cost'],'0',4)>0?'L':'M';
            if((int)$row['sort_order']!==$index+1||$row['parent_id']!==null||$row['line_type']!=='item'
                ||$row['code']!==$prefix.':ext-'.($index+1)
                ||$row['description']!==$original['description']||$row['unit']!==$original['unit']
                ||$row['calc_labor_driver']!==($original['calc_labor_driver']??null)
                ||$row['source_details']!==$original['source_details'])
                throw new DomainException('De oorspronkelijke financiële bronregel is gewijzigd.');
            foreach(['quantity','labour_unit_cost','material_unit_cost','equipment_unit_cost',
                'subcontracting_unit_cost','other_unit_cost','calc_labor_norm','calc_labor_hours',
                'calc_labor_hourly_rate'] as $field){
                if(array_key_exists($field,$original)){
                    if($original[$field]===null){
                        if($row[$field]!==null)throw new DomainException('De oorspronkelijke financiële bron-nullwaarde is gewijzigd: '.$field.'.');
                    }elseif($row[$field]===null||bccomp((string)$row[$field],(string)$original[$field],24)!==0){
                        throw new DomainException('De oorspronkelijke financiële bronwaarde is gewijzigd: '.$field.'.');
                    }
                }
            }
        }
        if((int)$version['calculation_id']!==(int)$source['calculation_id']
            ||bccomp((string)$version['direct_cost'],(string)$candidate['source_totals']['direct_total'],8)!==0
            ||bccomp((string)$version['sales_price'],(string)$candidate['source_commercial_evidence']['sale_ex_vat_display'],2)!==0)
            throw new DomainException('De geselecteerde bronrevisie is niet meer exact.');
        if($version['status']===OfficeCalcVersionSelection::EXTERNAL_CONFIRMED){
            $hash=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            if(!is_string($source['confirmed_rows_sha256']??null)||!hash_equals($source['confirmed_rows_sha256'],$hash))
                throw new DomainException('De bevestigde bronregels zijn gewijzigd.');
        }
    }

    private function wasPromoted(int $draft,int $sourceVersion,string $sourceSha):bool
    {
        $q=$this->db->prepare('SELECT after_json FROM office_calc_crm_draft_changes WHERE draft_id=? AND event_kind=? ORDER BY id DESC');
        $q->execute([$draft,'revision_saved']);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $raw){
            $event=json_decode((string)$raw,true);
            $binding=$event['external_promotion']??null;
            if(is_array($binding)&&(int)($binding['source_version_id']??0)===$sourceVersion
                &&($binding['source_sha256']??null)===$sourceSha)return true;
        }
        return false;
    }

    private function isPromotedNativeVersion(int $draft,int $version):bool
    {
        $q=$this->db->prepare('SELECT after_json FROM office_calc_crm_draft_changes WHERE draft_id=? AND event_kind=? ORDER BY id DESC');
        $q->execute([$draft,'revision_saved']);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $raw){
            $event=json_decode((string)$raw,true);
            $binding=$event['external_promotion']??null;
            if(is_array($binding)&&(int)($binding['native_version_id']??0)===$version)return true;
        }
        return false;
    }

    public function promote(int $draft,int $actor,int $sourceVersion,string $expectedRevision,
        callable $rights,\Brebo\Office\Documents\OfficeArchiveUpload $uploads):array
    {
        $this->assertTest();
        if(min($draft,$actor,$sourceVersion)<1||$this->db->inTransaction())
            throw new DomainException('Ongeldige bronrevisieomzetting.');
        $this->db->beginTransaction();
        try{
            $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$this->db->prepare('SELECT d.id,d.opportunity_id,d.crm_revision,d.project_id,d.calculation_id,c.id AS native_id,c.status AS calculation_status
                FROM office_calc_crm_drafts d JOIN office_calc_calculations oc ON oc.id=d.calculation_id
                JOIN calculations c ON c.office_calculation_id=oc.id
                WHERE d.id=?'.$lock);
            $q->execute([$draft]);$identity=$q->fetch(PDO::FETCH_ASSOC);
            $this->require(is_array($identity)&&(int)$identity['native_id']>0&&$identity['project_id']===null
                &&$identity['calculation_status']==='draft','Alleen een niet-overgedragen Deal-calculatie kan worden omgezet.');
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor,$draft,$rights);
            $audit=new OfficeCalcDraftCollaboration($this->db);
            $this->require($audit->canEdit($actor,$draft)
                &&(new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($this->db))->isAuthorized((string)$actor,true),
                'Bestaande beheer- en calculatierechten zijn vereist.');
            $before=$audit->state($draft);$audit->expect($expectedRevision,$before);
            $native=(int)$identity['native_id'];
            $current=$before['version']??null;
            $currentCanAdvance=is_array($current)&&(
                $current['status']===OfficeCalcVersionSelection::EXTERNAL_CONFIRMED
                ||($current['status']==='draft'&&$this->isPromotedNativeVersion($draft,(int)$current['id']))
            );
            $this->require($currentCanAdvance,
                'De actieve versie is geen bevestigde bronbasis of eerdere bronconversie. Een niet-gerelateerde actieve conceptversie wordt niet verdrongen.');
            $q=$this->db->prepare('SELECT s.*,v.version_no,v.status AS version_status,v.direct_cost,v.sales_price
                FROM office_calc_external_version_sources s JOIN calculation_versions v
                  ON v.id=s.version_id AND v.calculation_id=s.calculation_id
                WHERE s.version_id=? AND s.calculation_id=?'.$lock);
            $q->execute([$sourceVersion,$native]);$source=$q->fetch(PDO::FETCH_ASSOC);
            $this->require(is_array($source)&&in_array($source['version_status'],
                [OfficeCalcVersionSelection::EXTERNAL_HISTORY,OfficeCalcVersionSelection::EXTERNAL_CONFIRMED],true),
                'De gekozen bronrevisie hoort niet bij deze Deal-calculatie.');
            $this->require((int)$source['reviewed_by']===$actor
                &&($source['confirmed_by']===null||(int)$source['confirmed_by']===$actor),
                'Alleen de oorspronkelijke bronbeoordelaar kan deze bronstructuur omzetten.');
            $this->require(!$this->wasPromoted($draft,$sourceVersion,(string)$source['source_sha256']),
                'Deze bronrevisie is al omgezet naar een bewerkbare native revisie.');
            $review=$uploads->readCalcConfirmation((string)$actor,(int)$identity['opportunity_id'],(string)$source['review_sha256']);
            $this->require(is_array($review)&&($review['draft_id']??null)===$draft
                &&($review['native_calculation_id']??null)===$native
                &&($review['reviewed_by']??null)===$actor&&($review['source_retained']??null)===true
                &&($review['identity_confirmed']??null)===true
                &&($review['source_manifest_sha256']??null)===$source['source_manifest_sha256']
                &&is_array($review['revision']??null),
                'De oorspronkelijke, hashgebonden bronreview is niet beschikbaar.');
            // The archive retains the exact original UTC notation; the source
            // registry stores the canonical six-decimal representation. Reuse
            // the same strict chronology parser rather than compare raw text or
            // accept a tolerance, changed timestamp, origin or source identity.
            $chronology=OfficeCalcExternalRevisionPlan::plan($native,[],[$review['revision']]);
            $revision=$chronology['proposals'][0]??null;
            $this->require($chronology['status']==='chronology_proposed'
                &&count($chronology['proposals'])===1&&is_array($revision)
                &&$revision['source_sha256']===$source['source_sha256']
                &&$revision['modified_at_utc']===$source['modified_at_utc']
                &&$revision['modified_origin']===$source['modified_origin'],
                'De oorspronkelijke bronrevisiedatum of bronidentiteit wijkt af.');
            $dealRevision=$review['deal_revision']??(int)$identity['crm_revision'];
            $this->require(is_int($dealRevision)&&$dealRevision>0,
                'De oorspronkelijke Deal-revisie van de bronupload ontbreekt.');
            $verifiedEmbeddedRevision=null;
            $verifiedEvidenceJson=$uploads->loadCalcPreviewEvidence((string)$actor,(int)$identity['opportunity_id'],
                $dealRevision,(string)$review['upload_job_id'],(string)$review['preview_review_sha256'],true,$verifiedEmbeddedRevision);
            $verifiedEvidence=json_decode($verifiedEvidenceJson,true,32,JSON_THROW_ON_ERROR);
            $structured=($review['contract']??null)==='office-calc-confirmed-external-structure-archive-v1';
            $candidate=$structured?($review['structure_evidence']['native_candidate']??null):($review['candidate']??null);
            $this->require(is_array($verifiedEvidence)
                &&($verifiedEvidence['source_sha256']??null)===$source['source_sha256']
                &&($verifiedEvidence['source_manifest_sha256']??null)===$source['source_manifest_sha256']
                &&($verifiedEvidence['native_candidate']??null)===$candidate
                &&(!$structured||$verifiedEvidence===$review['structure_evidence'])
                &&($verifiedEmbeddedRevision===null
                    ||(($review['revision']['modified_at_utc']??null)===$verifiedEmbeddedRevision['modified_at_utc']
                        &&($review['revision']['modified_origin']??null)===$verifiedEmbeddedRevision['modified_origin']))
                &&($verifiedEvidence['import_approved']??null)===false
                &&($verifiedEvidence['canonical_import_performed']??null)===false,
                'Het oorspronkelijke .calc-bestand of de volledige bronreview is gewijzigd.');
            $this->require(is_array($candidate)
                &&($candidate['contract']??null)==='office-calc-access-native-candidate-v1'
                &&($candidate['mapping_version']??null)===$source['mapping_version']
                &&($candidate['rate_scope']??null)==='file_level_candidate_only'
                &&is_array($candidate['pairs']??null)&&is_array($candidate['source_totals']??null),
                'De bron bevat geen bevestigde native kandidaatgegevens.');
            foreach(['source_identity_verified','source_rule_semantics_verified','commercial_reconciled',
                'canonical_import_performed','import_approved'] as $gate)
                $this->require(($candidate[$gate]??null)===false,'De bronreview claimt een niet-uitgevoerde verificatiestap.');
            if($structured){
                $this->require(($review['mapping_complete']??null)===false
                    &&($review['archive_only']??null)===true&&($review['structure_archive_confirmed']??null)===true
                    &&($review['structure_evidence']['source_manifest_sha256']??null)===$source['source_manifest_sha256'],
                    'De volledige bronstructuur is niet expliciet bevestigd.');
                OfficeCalcExternalImportPreflight::reviewStructure($review['structure_evidence']);
            }else{
                $this->require(($review['contract']??null)==='office-calc-confirmed-external-review-v1'
                    &&($review['mapping_complete']??null)===true
                    &&($candidate['unprojected_data_ordinals']??null)===[] 
                    &&($candidate['source_row_count']??null)===count($candidate['pairs']),
                    'De bron bevat niet alle financiële regels.');
            }
            $checked=OfficeCalcExternalImportPreflight::review($candidate['source_sha256'],$candidate['mapping_version'],
                $candidate['pairs'],$candidate['source_totals']);
            $this->require($checked['source_sha256']===$source['source_sha256']
                &&$checked['mapping_version']===$source['mapping_version']
                &&($review['revision']['source_sha256']??null)===$source['source_sha256']
                &&($review['revision']['calculation_id']??null)===$native,
                'De geselecteerde bronrevisie is niet aan deze calculatie gebonden.');
            $commercialJson=self::commercial($candidate,$checked);
            $expectedCommercial=json_decode($commercialJson,true,32,JSON_THROW_ON_ERROR);
            $storedCommercial=json_decode((string)$source['commercial_json'],true,32,JSON_THROW_ON_ERROR);
            $this->require(hash_equals((string)$source['commercial_sha256'],hash('sha256',(string)$source['commercial_json']))
                &&$storedCommercial===$expectedCommercial,
                'De oorspronkelijke commerciële bronwaarden zijn gewijzigd.');
            $q=$this->db->prepare('SELECT * FROM calculation_versions WHERE id=? AND calculation_id=?');
            $q->execute([$sourceVersion,$native]);$sourceVersionRow=$q->fetch(PDO::FETCH_ASSOC);
            $q=$this->db->prepare('SELECT * FROM calculation_lines WHERE version_id=? ORDER BY sort_order,id');
            $q->execute([$sourceVersion]);$sourceRows=$q->fetchAll(PDO::FETCH_ASSOC);
            $this->require(is_array($sourceVersionRow),'De oorspronkelijke native bronversie ontbreekt.');
            $this->verifyRows($candidate,$sourceRows,$sourceVersionRow,$source);
            $pairByOrdinal=[];$storedByOrdinal=[];
            foreach($candidate['pairs'] as $index=>$pair){
                $ordinal=$structured?(int)substr((string)$pair['source_key'],5):($index+1);
                $pairByOrdinal[$ordinal]=$pair;
                $storedByOrdinal[$ordinal]=$sourceRows[$index];
            }
            $number=OfficeCalcVersionSelection::nextNumber($this->db,$native);
            $q=$this->db->prepare("INSERT INTO calculation_versions(calculation_id,version_no,status,direct_cost,sales_price)
                VALUES(?,?,'draft',?,NULL)");
            $q->execute([$native,$number,$checked['direct_total']]);$targetVersion=(int)$this->db->lastInsertId();
            $this->require($targetVersion>0,'Nieuwe native revisie kon niet worden aangemaakt.');
            $columns=$this->tableColumns('calculation_lines');
            $headingRepository=new OfficeCalcHeadingRepository($this->db);
            $headingByOrdinal=[];$headingCount=0;$noteCount=0;$noteFragments=0;$lineCount=0;$insertedRows=[];
            if($structured){
                $evidence=$review['structure_evidence'];$records=$evidence['records'];$rawRecords=$evidence['source_records'];
                foreach($records as $link){
                    $ordinal=(int)$link['ordinal'];$record=$rawRecords[$ordinal-1];$kind=$link['kind'];
                    if($kind==='group_candidate'||$kind==='paragraph_candidate'){
                        $code=$kind==='group_candidate'?'G-'.$ordinal:'P-'.$ordinal;
                        $sourceCode=$kind==='group_candidate'?(string)$record['groep']:(string)$record['paragraaf'];
                        $label=$kind==='group_candidate'?'Hoofdstuk ':'Paragraaf ';
                        $description=trim((string)($record['omschrijving']??''));
                        if($description==='__OFFICE_NULL_REVIEW__')$description='';
                        $title=$label.$sourceCode.($description!==''?' · '.$description:'');
                        $sourceCodeText=(string)($record['stuurcode']??'');
                        $memoText=(string)($record['memotekst']??'');
                        if(!in_array($sourceCodeText,['','__OFFICE_NULL_REVIEW__'],true))$title.=' · Broncode '.$sourceCodeText;
                        if(!in_array($memoText,['','__OFFICE_NULL_REVIEW__'],true))$title.=' · Memo '.$memoText;
                        if(mb_strlen($title)>200)throw new DomainException('Een hoofdstuk- of paragraaftitel inclusief broncode/memo is langer dan de native limiet van 200 tekens.');
                        $parent=null;
                        if($kind==='paragraph_candidate'){
                            $parentOrdinal=(int)$link['parent_ordinal'];
                            $parent=$headingByOrdinal[$parentOrdinal]??null;
                            if(!is_int($parent))throw new DomainException('De bovenliggende hoofdstukgroep ontbreekt.');
                        }
                        $headingByOrdinal[$ordinal]=$headingRepository->add($targetVersion,'free',$code,$title,$ordinal*10,$parent);
                        ++$headingCount;
                    }elseif($kind==='priced_leaf'){
                        $pair=$pairByOrdinal[$ordinal]??null;$row=$storedByOrdinal[$ordinal]??null;
                        if(!is_array($pair)||!is_array($row))throw new DomainException('Een geprijsde bronregel ontbreekt.');
                        $row['id']=null;$row['version_id']=$targetVersion;$row['parent_id']=null;
                        $row['sort_order']=$lineCount+1;$row['code']=$this->linePrefix($row).':ext-'.$ordinal;
                        $row['source_details']=$this->sourceDetails($row,$record,$ordinal,(string)$source['source_sha256'],$sourceVersion);
                        $lineId=$this->insertLine($targetVersion,$row,$columns);
                        $parentOrdinal=(int)$link['parent_ordinal'];$parent=$headingByOrdinal[$parentOrdinal]??null;
                        if(!is_int($parent))throw new DomainException('Een bronregel heeft geen eindparagraaf.');
                        $headingRepository->assign($targetVersion,$parent,$lineId);
                        $saved=$row;$saved['id']=$lineId;$saved['version_id']=$targetVersion;$insertedRows[]=$saved;
                        ++$lineCount;
                    }elseif($kind==='nonfinancial_leaf_candidate'){
                        $description=self::noteText($record,$ordinal);
                        $fragments=mb_str_split($description,500,'UTF-8');
                        $fragmentCount=count($fragments);
                        $parentOrdinal=(int)$link['parent_ordinal'];$parent=$headingByOrdinal[$parentOrdinal]??null;
                        if(!is_int($parent))throw new DomainException('Een bronnotitie heeft geen eindparagraaf.');
                        foreach($fragments as $index=>$fragment){
                            $part=$index+1;
                            $row=['parent_id'=>null,'sort_order'=>$lineCount+1,'line_type'=>'item',
                                'code'=>'M:ext-'.$ordinal.($fragmentCount>1?'-p'.$part:''),
                                'description'=>$fragment,'unit'=>'tekst','quantity'=>'1.0000',
                                'labour_unit_cost'=>'0.0000','material_unit_cost'=>'0.0000','equipment_unit_cost'=>'0.0000',
                                'subcontracting_unit_cost'=>'0.0000','other_unit_cost'=>'0.0000','calc_labor_norm'=>null,
                                'calc_labor_hours'=>null,'calc_labor_hourly_rate'=>null,'calc_labor_driver'=>null,
                                'source_details'=>$this->noteDetails($record,$ordinal,(string)$source['source_sha256'],$sourceVersion,$part,$fragmentCount)];
                            $lineId=$this->insertLine($targetVersion,$row,$columns);
                            $headingRepository->assign($targetVersion,$parent,$lineId);
                            $row['id']=$lineId;$row['version_id']=$targetVersion;$insertedRows[]=$row;
                            ++$noteFragments;++$lineCount;
                        }
                        ++$noteCount;
                    }
                    // Closure records are source end markers. The exact original
                    // record remains in the immutable private archive; no priced
                    // or editable row is invented for a structural terminator.
                }
            }else{
                foreach($candidate['pairs'] as $index=>$pair){
                    $ordinal=$index+1;$row=$sourceRows[$index];
                    $row['id']=null;$row['version_id']=$targetVersion;$row['parent_id']=null;
                    $row['sort_order']=$lineCount+1;$row['code']=$this->linePrefix($row).':ext-'.$ordinal;
                    $record=['rectype'=>'0','groep'=>'','paragraaf'=>'','volgnr'=>(string)$ordinal,'tabs'=>'0'];
                    $row['source_details']=$this->sourceDetails($row,$record,$ordinal,(string)$source['source_sha256'],$sourceVersion);
                    $lineId=$this->insertLine($targetVersion,$row,$columns);
                    $row['id']=$lineId;$row['version_id']=$targetVersion;$insertedRows[]=$row;
                    ++$lineCount;
                }
            }
            $q=$this->db->prepare('SELECT * FROM calculation_lines WHERE version_id=? ORDER BY sort_order,id');
            $q->execute([$targetVersion]);$newRows=$q->fetchAll(PDO::FETCH_ASSOC);
            $totals=OfficeCalcLineRules::summarize($newRows);
            $hours='0.0000';$optionHours='0.0000';
            foreach($newRows as $row){
                $rule=OfficeCalcLineRules::project($row);
                $lineHours=(string)($row['calc_labor_hours']??'0');
                if($rule['included'])$hours=bcadd($hours,$lineHours,4);
                elseif($rule['rule_type']==='option')$optionHours=bcadd($optionHours,$lineHours,4);
            }
            $expectedLines=count($candidate['pairs']);
            $expectedHeadings=0;
            if($structured){
                $expectedLines=count($candidate['pairs']);
                $expectedNoteCount=0;
                foreach($review['structure_evidence']['records'] as $node){
                    if($node['kind']!=='nonfinancial_leaf_candidate')continue;
                    $sourceOrdinal=(int)$node['ordinal'];
                    $description=self::noteText($review['structure_evidence']['source_records'][$sourceOrdinal-1],$sourceOrdinal);
                    $expectedLines+=intdiv(mb_strlen($description,'UTF-8')+499,500);
                    ++$expectedNoteCount;
                }
                $this->require($expectedNoteCount===$noteCount,'De oorspronkelijke notitieregels ontbreken.');
                $expectedHeadings=count(array_filter($review['structure_evidence']['records'],
                    static fn(array $node):bool=>in_array($node['kind'],['group_candidate','paragraph_candidate'],true)));
            }
            // Check the actual persisted text, sequence and provenance too;
            // comparing only totals would miss truncation of nonfinancial text.
            $this->require(count($newRows)===count($insertedRows),'Native regels ontbreken na opslag.');
            foreach($newRows as $index=>$stored){
                $inserted=$insertedRows[$index];
                $this->require((int)$stored['id']===$inserted['id']
                    &&(int)$stored['sort_order']===(int)$inserted['sort_order']
                    &&$stored['code']===$inserted['code']
                    &&$stored['description']===$inserted['description']
                    &&$stored['unit']===$inserted['unit']
                    &&$stored['source_details']===$inserted['source_details'],
                    'Native regeltekst, volgorde of bronherkomst wijkt af na opslag.');
            }
            $componentsMatch=true;
            foreach($checked['component_totals'] as $component=>$amount)
                if(bccomp($totals['component_totals'][$component],$amount,8)!==0)$componentsMatch=false;
            $this->require($lineCount===$expectedLines&&$headingCount===$expectedHeadings
                &&count($newRows)===$expectedLines&&$componentsMatch
                &&bccomp($totals['direct_total'],$checked['direct_total'],8)===0
                &&bccomp($totals['options_total'],$checked['options_total'],8)===0
                &&bccomp($hours,(string)$candidate['source_totals']['labor_hours'],4)===0
                &&bccomp($optionHours,(string)$candidate['source_totals']['option_labor_hours'],4)===0,
                'De nieuwe bewerkbare regels sluiten niet aan op de oorspronkelijke kostensoorten, uren of structuur.');
            $this->db->prepare('UPDATE calculation_versions SET direct_cost=?,sales_price=NULL WHERE id=? AND status=?')
                ->execute([$totals['direct_total'],$targetVersion,'draft']);
            $after=$audit->state($draft);
            $after['external_promotion']=['source_version_id'=>$sourceVersion,'source_version_no'=>(int)$source['version_no'],
                'source_sha256'=>$source['source_sha256'],'source_manifest_sha256'=>$source['source_manifest_sha256'],
                'review_sha256'=>$source['review_sha256'],'source_modified_at_utc'=>$source['modified_at_utc'],
                'native_version_id'=>$targetVersion,'native_version_no'=>$number,'line_count'=>$lineCount,
                'heading_count'=>$headingCount,'note_count'=>$noteCount,'note_fragment_count'=>$noteFragments,'commercial_sale_price_copied'=>false];
            $audit->record($draft,$actor,'revision_saved','Externe .calc-bron expliciet omgezet naar een nieuwe bewerkbare native revisie; bronrevisie en bestaande offerte behouden',$before,$after);
            $this->db->commit();
            return ['status'=>'native_revision_created','draft_id'=>$draft,'version_id'=>$targetVersion,
                'version_no'=>$number,'source_version_id'=>$sourceVersion,'line_count'=>$lineCount,
                'heading_count'=>$headingCount,'note_count'=>$noteCount,'note_fragment_count'=>$noteFragments,'active_version_changed'=>true,
                'commercial_sale_price_copied'=>false];
        }catch(Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $error;
        }
    }
}
