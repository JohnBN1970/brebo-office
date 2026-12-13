<?php
declare(strict_types=1);
namespace Brebo\Office\Materials;

use PDO;
use DomainException;
use Throwable;

/**
 * Approved supplier layout revisions, separate from article/price publication.
 * A match is a mapping/settings proposal only; new source/date/semantics must
 * still be checked. Never learn from a sender, an unapproved row or a guess.
 */
final class MaterialSupplierProfileService
{
    private const TABLE='office_material_supplier_profile_revisions';
    private const SCHEMA_BLOB='f9de5adb364ecb0f82066dd92313c8a2b43f44d0';
    private const MIGRATION='material-supplier-profiles-20261213-v1';
    private const FIELDS=['supplier','article_code','description','price','unit','source_price_unit','use_per_price_unit','price_quantity','discount_percentage','currency'];
    private const SETTINGS=['currency','number_format','price_kind','default_price_quantity','default_discount'];

    public function __construct(private readonly PDO $db){}

    private function query(string $sql,array $args=[]):\PDOStatement
    {
        $q=$this->db->prepare($sql);$q->execute($args);return $q;
    }

    private static function json(array $data):string
    {
        return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }

    public function available(string $actor):bool
    {
        if(getenv('OFFICE_TEST_MATERIAL_SUPPLIER_PROFILES_ENABLED')!=='enabled')return false;
        try{
            (new OfficeMaterialAccess($this->db))->requireImport($actor);
            if(!(new MaterialSupplierRegistry($this->db,$actor))->sourceReady())return false;
            $sql=file_get_contents(dirname(__DIR__,2).'/schema/office-material-supplier-profiles.sql');
            if(!is_string($sql)||!hash_equals(self::SCHEMA_BLOB,sha1('blob '.strlen($sql)."\0".$sql)))return false;
            $actual=$this->query('SELECT checksum FROM office_development_migrations WHERE migration_id=?',[self::MIGRATION])->fetchColumn();
            if(!is_string($actual)||!hash_equals(hash('sha256',$sql),$actual))return false;
            $this->query('SELECT id,supplier_id,relation_id,layout_sha256,revision,profile_json,source_reference,source_sha256,archive_sha256,comparison_sha256,actor_operator_id,reason,created_at FROM '.self::TABLE.' LIMIT 0');
            return true;
        }catch(Throwable $e){return false;}
    }

    private function supplier(string $actor,int $id,array $proposal):array
    {
        if(!$this->available($actor)||$id<1)throw new DomainException('Leveranciersprofielen zijn niet vrijgegeven of niet toegestaan.');
        $registry=new MaterialSupplierRegistry($this->db,$actor);$relation=$registry->relationForSupplier($id);
        if($relation===null||$relation['status']!=='active'||(int)$relation['supplier_role']!==1
            ||$this->query('SELECT id FROM brebo_supplier WHERE id=? AND active=1',[$id])->fetchColumn()===false)
            throw new DomainException('Kies een actieve gekoppelde CRM-leverancier.');
        $source=$proposal['source']??null;
        if(!is_array($source)||($source['kind']??'')!=='mail_attachment_preview')throw new DomainException('Gebruik een gecontroleerd zakelijk mailvoorstel.');
        (new MaterialMailCatalogueSource($this->db))->verifyProposal($actor,$source);
        return ['supplier_id'=>$id,'relation_id'=>(int)$relation['id']];
    }

    private static function kind(string $scope):string
    {
        return match($scope){
            'partial_catalogue','complete_catalogue'=>'catalogue',
            'offer'=>'offer','invoice'=>'invoice',
            default=>throw new DomainException('Kies eerst de documentsoort.'),
        };
    }

    private static function table(array $proposal):array
    {
        $source=$proposal['source']??[];
        if(($source['kind']??'')!=='mail_attachment_preview')throw new DomainException('Geen zakelijke materiaalbron.');
        $format=strtolower(pathinfo((string)($source['entry']??''),PATHINFO_EXTENSION));
        if(!in_array($format,['csv','tsv','txt','xlsx','docx','pdf','jpg','jpeg','png','webp','heic','heif'],true))
            throw new DomainException('Dit bestandstype gebruikt geen generiek leveranciersprofiel.');
        // Excel: exactly one nonempty sheet. Never drop other recognized or
        // unresolved sheets when applying a remembered field mapping.
        $sheet=$proposal['profile_sheet']??null;
        if($format==='xlsx'&&(!is_string($sheet)||$sheet===''))throw new DomainException('Een profiel vereist één eenduidig Excel-werkblad.');
        if($format!=='xlsx')$sheet='';
        $matrix=$proposal['matrix']??null;
        if(!is_array($matrix)||$matrix===[]||count($matrix)>10000||strlen($sheet)>255)
            throw new DomainException('Een profiel vereist één controleerbare brontabel met kopregel.');
        return ['format'=>$format,'sheet'=>$sheet,'matrix'=>$matrix];
    }

    public static function supports(array $proposal):bool
    {
        try{self::table($proposal);return true;}catch(DomainException $e){return false;}
    }

    private static function cell(mixed $value):string
    {
        if(!is_string($value)&&!is_int($value)&&!is_float($value)&&$value!==null)throw new DomainException('Ongeldige broncel.');
        return trim((string)$value);
    }

    /** Header location, actual ordered column identities, source format,
     * worksheet and document kind together define a conservative match. */
    private static function layout(array $table,int $first,string $kind):array
    {
        if($first<2||$first>51)throw new DomainException('Een gecontroleerde kopregel binnen de eerste 50 regels is vereist.');
        $header=$table['matrix'][$first-2]??null;
        if(!is_array($header)||count($header)<4||count($header)>128)throw new DomainException('Kopregel is niet eenduidig.');
        $columns=[];$labels=[];
        foreach($header as$column=>$value){
            if(!is_int($column)||$column<0||$column>255)throw new DomainException('Bronkolom buiten de profielgrens.');
            $label=self::cell($value);
            if($label===''||!mb_check_encoding($label,'UTF-8')||mb_strlen($label)>200||preg_match('/[\x00-\x1f\x7f]/',$label))
                throw new DomainException('Iedere kolom moet een herkenbare kopregel hebben.');
            $key=mb_strtolower($label);
            if(isset($labels[$key]))throw new DomainException('Dubbele kolomkop; controleer de bronindeling handmatig.');
            $labels[$key]=true;$columns[$column]=$label;
        }
        ksort($columns,SORT_NUMERIC);
        return ['sha256'=>hash('sha256',self::json(['version'=>1,'format'=>$table['format'],'sheet'=>$table['sheet'],'kind'=>$kind,'first'=>$first,'columns'=>$columns])),
            'columns'=>array_keys($columns)];
    }

    private static function mapping(array $mapping,array $columns):array
    {
        if(!isset($mapping['article_code'],$mapping['description'],$mapping['price'],$mapping['unit']))
            throw new DomainException('Koppel minimaal artikelcode, omschrijving, prijs en gebruikseenheid.');
        $seen=[];
        foreach($mapping as$field=>$column){
            if(!in_array($field,self::FIELDS,true)||!is_int($column)||!in_array($column,$columns,true)||isset($seen[$column]))
                throw new DomainException('Veldkoppeling is niet eenduidig.');
            $seen[$column]=true;
        }
        ksort($mapping,SORT_STRING);return $mapping;
    }

    private static function settings(array $input):array
    {
        $result=[];
        foreach(self::SETTINGS as$key){
            if(!is_string($input[$key]??null)||strlen($input[$key])>40)throw new DomainException('Profielinstellingen zijn onvolledig.');
            $result[$key]=$input[$key];
        }
        if($result['currency']!=='EUR'||!in_array($result['number_format'],['auto','nl','international'],true)
            ||!in_array($result['price_kind'],['gross_before_discount','net_after_discount'],true))throw new DomainException('Profiel bevat onbekende prijssemantiek.');
        $normalizer=new MaterialImportRows();
        foreach(['default_price_quantity','default_discount']as$key){
            if($result[$key]==='')continue;
            $value=$normalizer->decimal($result[$key],$result['number_format']);
            if(($key==='default_price_quantity'&&bccomp($value,'0',6)<=0)
                ||($key==='default_discount'&&(bccomp($value,'100',6)>=0||($result['price_kind']==='net_after_discount'&&bccomp($value,'0',6)!==0))))
                throw new DomainException('Profiel bevat een ongeldige prijsbasis of korting.');
        }
        return $result;
    }

    private static function mapped(array $proposal,array $table,int $first,array $mapping,array $columns):array
    {
        $selected=[];
        foreach($table['matrix']as$index=>$row){
            if(!is_int($index)||!is_array($row))throw new DomainException('Ongeldige brontabel.');
            if($index<$first-1)continue;
            foreach($row as$column=>$value)if(self::cell($value)!==''&&!in_array($column,$columns,true))
                throw new DomainException('Bron bevat gegevens buiten de goedgekeurde kolomindeling.');
            $selected[$index]=$row;
        }
        $mapped=(new MaterialImportRows())->proposeTable($selected,$mapping);
        if($mapped['rows']===[])throw new DomainException('Geen gegevensregels na de gecontroleerde kopregel.');
        if($table['sheet']!=='')foreach($mapped['rows']as&$row)$row['source_row']=$table['sheet'].':'.$row['source_row'];
        unset($row);
        $warnings=array_filter($proposal['issues']??[],static fn($issue):bool=>is_string($issue)&&str_starts_with($issue,'Excel bevat formules:'));
        $mapped['issues']=array_values(array_unique(array_merge($mapped['issues'],$warnings)));
        $mapped['matrix']=$table['matrix'];$mapped['profile_first_data_row']=$first;
        $mapped['unmapped_tables']=[];
        return array_replace($proposal,$mapped);
    }

    /** Validate the entire selected table against the current mapping.
     * This pure validation does not require the optional profile schema. */
    public static function validateReviewedTable(array $proposal,string $scope):void
    {
        if(!empty($proposal['unmapped_tables']))throw new DomainException('Niet alle werkbladen zijn eenduidig beoordeeld.');
        foreach($proposal['issues']??[]as$warning)if(is_string($warning)&&str_starts_with($warning,'Excel bevat formules:'))
            throw new DomainException('Excel-formulewaarden moeten eerst in een gecontroleerde waardebron worden vastgelegd.');
        $table=self::table($proposal);$first=$proposal['profile_first_data_row']??null;
        if(!is_int($first))throw new DomainException('Controleer eerst de kopregel en veldkoppeling.');
        $layout=self::layout($table,$first,self::kind($scope));
        $mapping=self::mapping($proposal['mapping']??[],$layout['columns']);
        $mapped=self::mapped($proposal,$table,$first,$mapping,$layout['columns']);
        if(array_values($mapped['rows'])!=array_values($proposal['rows']??[]))
            throw new DomainException('De huidige selectie komt niet volledig overeen met de veldkoppeling.');
    }

    /** Apply only after an explicit supplier/document-kind choice and exact
     * layout match. Return no previous source text or previous price/date. */
    public function suggest(string $actor,int $supplierId,array $proposal,string $scope):array
    {
        $identity=$this->supplier($actor,$supplierId,$proposal);$table=self::table($proposal);$kind=self::kind($scope);
        $rows=$this->query('SELECT p.id,p.revision,p.layout_sha256,p.profile_json
            FROM '.self::TABLE.' p WHERE p.supplier_id=? AND p.relation_id=?
            AND NOT EXISTS(SELECT 1 FROM '.self::TABLE.' newer WHERE newer.supplier_id=p.supplier_id AND newer.layout_sha256=p.layout_sha256 AND newer.revision>p.revision)
            ORDER BY p.id DESC LIMIT 101',[$supplierId,$identity['relation_id']])->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>100)throw new DomainException('Te veel leveranciersprofielen; controleer de profielselectie.');
        $matches=[];
        foreach($rows as$row){
            if(!is_string($row['profile_json'])||strlen($row['profile_json'])>8192)throw new DomainException('Eerder profiel vereist controle.');
            $data=json_decode($row['profile_json'],true,16,JSON_THROW_ON_ERROR);
            if(!is_array($data)||($data['version']??null)!==1||!is_int($data['first_data_row']??null)||!is_array($data['mapping']??null)||!is_array($data['settings']??null))
                throw new DomainException('Eerder profiel vereist controle.');
            if(($data['kind']??null)!==$kind||($data['format']??null)!==$table['format']||($data['sheet']??null)!==$table['sheet'])continue;
            try{$layout=self::layout($table,$data['first_data_row'],$kind);}catch(DomainException $e){continue;}
            if(!hash_equals((string)$row['layout_sha256'],$layout['sha256']))continue;
            $mapping=self::mapping($data['mapping'],$layout['columns']);
            $settings=self::settings($data['settings']);
            $matches[]=['id'=>(int)$row['id'],'revision'=>(int)$row['revision'],
                'proposal'=>self::mapped($proposal,$table,$data['first_data_row'],$mapping,$layout['columns']),
                'settings'=>['supplier_id'=>$supplierId,'source_scope'=>$scope,'price_date'=>'','confirm_semantics'=>'','price_is_ex_vat'=>'']+$settings];
        }
        if(count($matches)!==1)throw new DomainException($matches===[]?'Geen goedgekeurd profiel voor deze bronindeling. Controleer de veldkoppeling.':'Meerdere passende profielen; controleer de bron handmatig.');
        return $matches[0];
    }

    /** Explicit administrator approval of a newly confirmed, current review.
     * Append a revision only when mapping/settings changed. No article writes. */
    public function save(string $actor,int $supplierId,array $proposal,array $options,string $expected,string $reason):array
    {
        $registry=new MaterialSupplierRegistry($this->db,$actor);
        if(!$registry->canManage())throw new DomainException('Alleen bevoegd leveranciersbeheer kan een profiel goedkeuren.');
        $reason=trim($reason);
        if(!preg_match('/^[a-f0-9]{64}$/D',$expected)||$reason===''||!mb_check_encoding($reason,'UTF-8')||mb_strlen($reason)>500||preg_match('/[\x00-\x1f\x7f]/',$reason))
            throw new DomainException('Bevestigde vergelijking en reden voor het profiel zijn vereist.');
        if($this->db->inTransaction())throw new DomainException('Profielgoedkeuring vereist een eigen transactie.');
        $identity=$this->supplier($actor,$supplierId,$proposal);
        $table=self::table($proposal);$first=$proposal['profile_first_data_row']??null;
        if(!is_int($first))throw new DomainException('Controleer eerst de kopregel en veldkoppeling.');
        $kind=self::kind((string)($options['source_scope']??''));$layout=self::layout($table,$first,$kind);
        $mapping=self::mapping($proposal['mapping']??[],$layout['columns']);
        $mapped=self::mapped($proposal,$table,$first,$mapping,$layout['columns']);
        if(array_values($mapped['rows'])!=array_values($proposal['rows']??[]))
            throw new DomainException('De huidige selectie komt niet volledig overeen met de veldkoppeling.');
        $settings=self::settings($options);
        $data=['version'=>1,'format'=>$table['format'],'sheet'=>$table['sheet'],'kind'=>$kind,'first_data_row'=>$first,'mapping'=>$mapping,'settings'=>$settings];
        $json=self::json($data);if(strlen($json)>8192)throw new DomainException('Profiel is te groot.');
        $source=$proposal['source'];
        try{
            $this->db->beginTransaction();
            if($this->query('SELECT id FROM brebo_supplier WHERE id=? AND active=1 FOR UPDATE',[$supplierId])->fetchColumn()===false
                ||$this->query('SELECT relation_id FROM office_material_supplier_events WHERE supplier_id=? AND relation_id=? FOR UPDATE',[$supplierId,$identity['relation_id']])->fetchColumn()===false
                ||$this->query('SELECT id FROM office_crm_relations WHERE id=? AND status=\'active\' FOR UPDATE',[$identity['relation_id']])->fetchColumn()===false
                ||$this->query('SELECT relation_id FROM office_crm_relation_roles WHERE relation_id=? AND role_code=\'supplier\' FOR UPDATE',[$identity['relation_id']])->fetchColumn()===false)
                throw new DomainException('Actuele leveranciersbinding ontbreekt.');
            if($this->query('SELECT a.id FROM office_operator_accounts a JOIN office_test_site_administrators s ON s.operator_id=a.id WHERE a.id=? AND a.active=1 FOR UPDATE',[$actor])->fetchColumn()===false
                ||count($this->query("SELECT permission FROM office_module_permissions WHERE operator_id=? AND module='materials' AND permission IN ('read','import') FOR UPDATE",[$actor])->fetchAll(PDO::FETCH_COLUMN))!==2)
                throw new DomainException('Actueel profielbeheerrecht ontbreekt.');
            if($this->query("SELECT x.mailbox_id FROM office_mail_attachments att JOIN office_mail_messages m ON m.id=att.message_id
                JOIN office_mail_mailboxes b ON b.id=m.mailbox_id AND b.active=1 AND b.mailbox_type='functional'
                JOIN office_mail_mailbox_access x ON x.mailbox_id=b.id AND x.operator_id=? AND x.can_read=1
                WHERE att.id=? FOR UPDATE",[$actor,$source['attachment_id']])->fetchColumn()===false)throw new DomainException('Actueel mailboxrecht ontbreekt.');
            if(!$registry->canManage()||$this->supplier($actor,$supplierId,$proposal)!==$identity)
                throw new DomainException('Bevoegdheid of leveranciersbinding is gewijzigd.');
            $plan=(new MaterialGenericPriceComparison($this->db))->compare($actor,$supplierId,$proposal,$options);
            if($plan['blocked']!==[]||!hash_equals($expected,$plan['sha256']))
                throw new DomainException('Bron of prijsvergelijking is gewijzigd of bevat blokkades. Controleer opnieuw.');
            $previous=$this->query('SELECT id,relation_id,revision,profile_json FROM '.self::TABLE.' WHERE supplier_id=? AND layout_sha256=? ORDER BY revision DESC LIMIT 1 FOR UPDATE',[$supplierId,$layout['sha256']])->fetch(PDO::FETCH_ASSOC);
            if($previous!==false&&(int)$previous['relation_id']!==$identity['relation_id'])throw new DomainException('Eerdere leveranciersidentiteit wijkt af.');
            if($previous!==false&&hash_equals((string)$previous['profile_json'],$json)){
                $this->db->commit();return ['id'=>(int)$previous['id'],'revision'=>(int)$previous['revision'],'status'=>'already_approved','plan'=>$plan];
            }
            $revision=$previous===false?1:(int)$previous['revision']+1;
            if($revision>4294967295)throw new DomainException('Profielrevisie buiten bereik.');
            $this->query('INSERT INTO '.self::TABLE.'(supplier_id,relation_id,layout_sha256,revision,profile_json,source_reference,source_sha256,archive_sha256,comparison_sha256,actor_operator_id,reason) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
                [$supplierId,$identity['relation_id'],$layout['sha256'],$revision,$json,$source['reference'],$source['sha256'],$source['archive_sha256'],$expected,$actor,$reason]);
            $id=(int)$this->db->lastInsertId();$this->db->commit();
            return ['id'=>$id,'revision'=>$revision,'status'=>'approved','plan'=>$plan];
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
}
