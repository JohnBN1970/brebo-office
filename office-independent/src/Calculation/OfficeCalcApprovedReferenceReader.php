<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
use PDO;

require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
require_once __DIR__.'/OfficeCalcLineRules.php';
require_once __DIR__.'/../Project/OfficeNativeProjectAccess.php';
require_once __DIR__.'/../Quotation/OfficeIssuedQuotationReader.php';
require_once __DIR__.'/../Crm/OfficeOrderNumbers.php';

/** Read-only bridge from an approved quotation to its exact, existing calculation source. */
final class OfficeCalcApprovedReferenceReader
{
    private const PAGE_SIZE = 25;
    private const EVENTS = "'line_created','line_deleted','line_saved','revision_saved'";

    public function __construct(private readonly PDO $db) {}

    public static function available(): bool
    {
        foreach (['OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED',
            'OFFICE_QUOTATIONS_SCHEMA_VERIFIED','OFFICE_CRM_ORDER_QUOTATION_SCHEMA_VERIFIED'] as $flag) {
            if (getenv($flag) !== 'enabled') return false;
        }
        return true;
    }

    /** Caller owns the comparison transaction; both sides require independent authorization. */
    private function target(int $draft, int $actor, callable $rights): void
    {
        if (!self::available() || !$this->db->inTransaction() || min($draft,$actor)<1) {
            throw new DomainException('Goedgekeurde referenties zijn niet beschikbaar.');
        }
        (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor,$draft,$rights);
        if (!(new OfficeCalcDraftCollaboration($this->db))->canEdit($actor,$draft)) {
            throw new DomainException('Geen toegang tot deze calculatie.');
        }
    }

    private static function projectsAvailable(): bool
    {
        return getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')==='enabled'
            && getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')==='enabled';
    }

    /** A project membership permits only its exact accepted, issued and hash-bound source. */
    private function acceptedProjectSource(): string
    {
        $revision=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            ? "(t.accepted_revision COLLATE BINARY = ('quotation-' || b.quotation_id || '-v' || b.quotation_version || '-' || b.cost_sha256))"
            : "(BINARY t.accepted_revision = BINARY CONCAT('quotation-',b.quotation_id,'-v',b.quotation_version,'-',b.cost_sha256))";
        $basis='';
        $multi=getenv('OFFICE_CRM_DEAL_MULTI_CALC_SCHEMA_VERIFIED')==='enabled';
        $basisVerified=getenv('OFFICE_DEAL_ACCEPTED_QUOTATION_BASIS_SCHEMA_VERIFIED')==='enabled';
        if($multi&&!$basisVerified)return '0=1';
        if($basisVerified){
            $basis=' AND EXISTS (SELECT 1 FROM office_deal_accepted_quotation_basis ab
                WHERE ab.transfer_id=t.id AND ab.quotation_id=b.quotation_id AND ab.quotation_version=b.quotation_version
                    AND ab.calculation_id=d.calculation_id AND ab.calculation_version=b.calculation_version)';
        }
        return 'n.quotation_id IS NOT NULL AND n.calculation_version=b.calculation_version AND s.calculation_id=d.calculation_id
            AND EXISTS (SELECT 1 FROM office_calc_crm_acceptance_transfers t
                WHERE t.office_project_id=d.project_id AND t.crm_opportunity_id=d.opportunity_id AND t.calculation_id=d.calculation_id
                    AND '.$revision.$basis.')';
    }

    /** SQL filters permissions before even a source title enters the selection list. */
    private function sourceQuery(int $actor, int $draft): array
    {
        $acl = '(d.project_id IS NULL AND c.office_project_id IS NULL AND (d.created_by=? OR EXISTS
            (SELECT 1 FROM office_calc_crm_draft_collaborators k WHERE k.draft_id=d.id AND k.operator_id=?)))';
        $parameters = [$actor,$draft,$actor,$actor];
        if (self::projectsAvailable()) {
            $acl .= ' OR (d.project_id IS NOT NULL AND (c.office_project_id IS NULL OR c.office_project_id=d.project_id)
                AND ('.$this->acceptedProjectSource().')
                AND EXISTS (SELECT 1 FROM office_projects p JOIN office_project_memberships m ON m.project_id=p.id
                    WHERE p.id=d.project_id AND m.operator_id=? AND m.permission IN (\'read\',\'manage\')))';
            $parameters[]=$actor;
        }
        $sql = ' FROM office_quotation_budget_bindings b
            JOIN office_quotation_versions v ON v.quotation_id=b.quotation_id AND v.version=b.quotation_version
            JOIN office_quotations q ON q.id=b.quotation_id AND q.opportunity_id=b.opportunity_id
            JOIN office_calc_crm_drafts d ON d.id=b.draft_id AND d.opportunity_id=b.opportunity_id
            JOIN office_crm_opportunities o ON o.id=d.opportunity_id
            JOIN calculations c ON c.office_calculation_id=d.calculation_id
            JOIN calculation_versions cv ON cv.calculation_id=c.id AND cv.version_no=b.calculation_version
            JOIN office_operator_accounts a ON a.id=? AND a.active=1 AND a.can_edit_crm=1
            LEFT JOIN office_order_quotation_numbers n ON n.quotation_id=v.quotation_id AND n.quotation_version=v.version
            LEFT JOIN office_order_number_series s ON s.id=n.series_id
            WHERE d.id<>? AND ('.$acl.') AND (
                (q.version=v.version AND q.status IN (\'approved\',\'sent\',\'accepted\')
                    AND q.approved_by IS NOT NULL AND q.approved_at IS NOT NULL
                    AND q.approved_by<>q.created_by AND q.approved_by<>v.created_by)
                OR n.quotation_id IS NOT NULL)';
        return [$sql,$parameters];
    }

    /** Project-scoped source query for maintenance knowledge; no target draft or CRM edit permission is required. */
    private function projectSourceQuery(int $actor,int $project):array
    {
        if(!self::available()||!self::projectsAvailable()||!(new \Brebo\Office\Project\OfficeNativeProjectAccess($this->db))->canRead($actor,$project))
            throw new DomainException('Goedgekeurde calculatiebronnen zijn niet toegankelijk voor dit project.');
        $sql=' FROM office_quotation_budget_bindings b
            JOIN office_quotation_versions v ON v.quotation_id=b.quotation_id AND v.version=b.quotation_version
            JOIN office_quotations q ON q.id=b.quotation_id AND q.opportunity_id=b.opportunity_id
            JOIN office_calc_crm_drafts d ON d.id=b.draft_id AND d.opportunity_id=b.opportunity_id
            JOIN office_crm_opportunities o ON o.id=d.opportunity_id
            JOIN calculations c ON c.office_calculation_id=d.calculation_id
            JOIN calculation_versions cv ON cv.calculation_id=c.id AND cv.version_no=b.calculation_version
            JOIN office_operator_accounts a ON a.id=? AND a.active=1
            LEFT JOIN office_order_quotation_numbers n ON n.quotation_id=v.quotation_id AND n.quotation_version=v.version
            LEFT JOIN office_order_number_series s ON s.id=n.series_id
            WHERE d.project_id=? AND (c.office_project_id IS NULL OR c.office_project_id=d.project_id)
                AND ('.$this->acceptedProjectSource().')
                AND EXISTS (SELECT 1 FROM office_projects p JOIN office_project_memberships m ON m.project_id=p.id
                    WHERE p.id=d.project_id AND m.operator_id=? AND m.permission IN (\'read\',\'manage\'))
                AND ((q.version=v.version AND q.status IN (\'approved\',\'sent\',\'accepted\')
                    AND q.approved_by IS NOT NULL AND q.approved_at IS NOT NULL
                    AND q.approved_by<>q.created_by AND q.approved_by<>v.created_by)
                    OR n.quotation_id IS NOT NULL)';
        return [$sql,[$actor,$project,$actor]];
    }

    private function assertProjectRead(int $actor,int $project):void
    {
        if($actor<1||$project<1||!self::available()||!self::projectsAvailable()
            ||!(new \Brebo\Office\Project\OfficeNativeProjectAccess($this->db))->canRead($actor,$project))
            throw new DomainException('Goedgekeurde calculatiebronnen zijn niet toegankelijk voor dit project.');
    }

    private const COLUMNS = 'b.quotation_id,b.quotation_version,b.opportunity_id,b.draft_id,b.calculation_version,b.cost_json,b.cost_sha256,
        v.snapshot_json,v.snapshot_sha256,v.created_by AS version_creator,q.created_by AS quotation_creator,
        q.version AS current_version,q.status AS current_status,q.approved_by,q.approved_at,
        q.calculation_id AS header_calculation,q.calculation_version AS header_calculation_version,
        d.project_id,d.calculation_id AS office_calculation_id,c.id AS native_id,cv.id AS native_version_id,
        n.series_id,n.offer_revision,n.calculation_version AS registered_calculation_version,n.snapshot_sha256 AS registered_sha256,
        s.calculation_id AS registered_calculation_id,o.currency AS opportunity_currency';

    public function options(int $draft, int $actor, callable $rights, int $page=1, string $search=''): array
    {
        $this->target($draft,$actor,$rights);
        if ($page<1 || $page>100000 || mb_strlen($search)>120) throw new DomainException('Ongeldige referentieselectie.');
        $search=trim($search);
        [$sql,$parameters]=$this->sourceQuery($actor,$draft);
        if ($search!=='') {
            $sql.=' AND (o.title LIKE ? ESCAPE \'!\' OR q.title LIKE ? ESCAPE \'!\' OR b.quotation_id=? OR (n.series_id=? AND n.offer_revision=?))';
            $term='%'.str_replace(['!','%','_'],['!!','!%','!_'],$search).'%';
            $number=preg_match('/^O-([0-9]{6,18})-([0-9]{2,9})$/D',$search,$match)===1;
            array_push($parameters,$term,$term,ctype_digit($search)?$search:'0',$number?(int)$match[1]:0,$number?(int)$match[2]:0);
        }
        $q=$this->db->prepare('SELECT COUNT(*)'.$sql);$q->execute($parameters);
        $count=(int)$q->fetchColumn();$pages=max(1,(int)ceil($count/self::PAGE_SIZE));$page=min($page,$pages);
        $q=$this->db->prepare('SELECT '.self::COLUMNS.$sql.' ORDER BY b.quotation_id DESC,b.quotation_version DESC LIMIT '.self::PAGE_SIZE.' OFFSET '.(($page-1)*self::PAGE_SIZE));
        $q->execute($parameters);
        $options=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $option=$this->option($row);
            try {
                [$snapshot,$cost]=$this->verifyBinding($row);
                $option['label'].=' · '.(string)($snapshot['title']??'');
                $option['unavailable']=!is_string($cost['source_hash']??null) || !preg_match('/^[a-f0-9]{64}$/D',$cost['source_hash']);
                if ($option['unavailable']) $option['label'].=' · historische bronhash ontbreekt';
            } catch (DomainException) {
                $option['unavailable']=true;$option['label'].=' · broncontrole niet geslaagd';
            }
            $options[]=$option;
        }
        return ['options'=>$options,'page'=>$page,'pages'=>$pages,'count'=>$count,'search'=>$search];
    }

    private function option(array $row): array
    {
        $number=$row['series_id']===null?'Offerte #'.$row['quotation_id'].' · versie '.$row['quotation_version']:
            \Brebo\Office\Crm\OfficeOrderNumbers::format('O',(int)$row['series_id'],(int)$row['offer_revision']);
        return ['selector'=>'approved:'.$row['quotation_id'].':'.$row['quotation_version'],
            'label'=>$number.' · calculatie '.$row['office_calculation_id'].'/'.$row['calculation_version'],
            'event'=>null,'kind'=>'reference'];
    }

    /** Exact quote-version identity; no request-provided draft, amounts or approval status. */
    public function read(int $draft, int $actor, callable $rights, string $selector): array
    {
        $this->target($draft,$actor,$rights);
        if (!preg_match('/^approved:([1-9][0-9]{0,17}):([1-9][0-9]{0,8})$/D',$selector,$match)) {
            throw new DomainException('Kies een geldige goedgekeurde referentie.');
        }
        [$sql,$parameters]=$this->sourceQuery($actor,$draft);
        $q=$this->db->prepare('SELECT '.self::COLUMNS.$sql.' AND b.quotation_id=? AND b.quotation_version=?');
        $q->execute([...$parameters,$match[1],$match[2]]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1) throw new DomainException('Deze goedgekeurde referentie is niet beschikbaar binnen je toegangsrechten.');
        $row=$rows[0];
        // Project membership replaces old draft collaboration after a verified transfer.
        if ($row['project_id']!==null && !(new \Brebo\Office\Project\OfficeNativeProjectAccess($this->db))->canRead($actor,(int)$row['project_id'])) {
            throw new DomainException('Geen toegang tot het referentieproject.');
        }
        [$snapshot,$cost]=$this->verifyBinding($row);
        if (!is_string($cost['source_hash']??null) || !preg_match('/^[a-f0-9]{64}$/D',$cost['source_hash'])) {
            throw new DomainException('Deze oudere offerte bevat geen controleerbare bronhash voor hoeveelheden, normen en prijzen.');
        }
        $q=$this->db->prepare('SELECT o.currency FROM office_calc_crm_drafts d JOIN office_crm_opportunities o ON o.id=d.opportunity_id WHERE d.id=?');
        $q->execute([$draft]);$currency=$q->fetchColumn();
        if (!is_string($snapshot['currency']??null) || !preg_match('/^[A-Z]{3}$/D',$snapshot['currency']) || $snapshot['currency']!==$currency) {
            throw new DomainException('De valuta van de referentie en de actuele calculatie verschillen. Bedragen worden niet omgerekend.');
        }
        $direct=self::decimal($snapshot['direct_cost_ex_vat']??null);
        [$lines,$event]=$this->sourceLines($row,$cost['source_hash'],$direct);
        $sum='0.00000000';$expected=[];
        foreach ($lines as $line) {
            $projection=OfficeCalcLineRules::project($line);$sum=bcadd($sum,$projection['direct_total'],8);
            if (!$projection['included'] || bccomp($projection['effective_quantity'],'0',4)===0) continue;
            foreach ($projection['unit_costs'] as $kind=>$unit) {
                if (bccomp($unit,'0',4)===0) continue;
                $expected[]=['line_id'=>(string)$line['id'].'-'.$kind,'quantity_decimal'=>$projection['effective_quantity'],
                    'cost_type'=>$kind,'unit_cost_decimal'=>$unit,'description'=>(string)$line['description']];
            }
        }
        if (bccomp($sum,$direct,8)!==0 || $expected!==($cost['lines']??null)) {
            throw new DomainException('De exacte bronregels en de vastgelegde kostengrondslag komen niet overeen.');
        }
        $state=['calculation'=>['id'=>(int)$row['native_id']],
            'version'=>['id'=>(int)$row['native_version_id'],'calculation_id'=>(int)$row['native_id'],
                'version_no'=>(int)$row['calculation_version'],'direct_cost'=>$direct], 'lines'=>$lines];
        $amount=$snapshot['amount_ex_vat_cents']??null;
        if ((!is_int($amount)&&!is_string($amount)) || !preg_match('/^[0-9]{1,14}$/D',(string)$amount)) {
            throw new DomainException('Het vastgelegde offertebedrag ontbreekt.');
        }
        $state['version']['sales_price']=bcdiv((string)$amount,'100',2);
        $commercial=$snapshot['commercial_breakdown']??null;
        if ($commercial!==null) $this->commercialState($state,$commercial,$row,$amount,$direct);
        // Heading links and canonical status are outside the approved source hash. Never backfill them.
        $point=$this->option($row);
        $point['label'].=' · '.(string)($snapshot['title']??'');
        $point+=['state'=>$state,'verified'=>true,'reference'=>[
            'draft_id'=>(int)$row['draft_id'],'opportunity_id'=>(int)$row['opportunity_id'],
            'quotation_id'=>(int)$row['quotation_id'],'quotation_version'=>(int)$row['quotation_version'],
            'project_id'=>$row['project_id']===null?null:(int)$row['project_id'],
            'approval'=>$row['series_id']!==null?'Eerder goedgekeurd; exacte offerteversie uitgegeven':'Goedgekeurde actuele offerteversie',
            'evidence'=>$event===null?'Bestaande bronregels komen exact overeen met de vastgelegde offertebron.':'Vastgelegde calculatieregistratie #'.$event['id'].' komt exact overeen met de offertebron.',
            'source_hash'=>$cost['source_hash'],'snapshot_sha256'=>$row['snapshot_sha256'],'currency'=>$snapshot['currency']]];
        return $point;
    }

    /** Search exact approved/issued quotation versions already transferred to this project. */
    public function projectOptions(int $project,int $actor,int $page=1,string $search=''):array
    {
        $this->assertProjectRead($actor,$project);
        if($page<1||$page>100000||mb_strlen($search)>120)throw new DomainException('Ongeldige projectbronselectie.');
        [$sql,$parameters]=$this->projectSourceQuery($actor,$project);$search=trim($search);
        if($search!==''){
            $sql.=' AND (o.title LIKE ? ESCAPE \'!\' OR q.title LIKE ? ESCAPE \'!\' OR b.quotation_id=? OR (n.series_id=? AND n.offer_revision=?))';
            $term='%'.str_replace(['!','%','_'],['!!','!%','!_'],$search).'%';
            $number=preg_match('/^O-([0-9]{6,18})-([0-9]{2,9})$/D',$search,$match)===1;
            array_push($parameters,$term,$term,ctype_digit($search)?$search:'0',$number?(int)$match[1]:0,$number?(int)$match[2]:0);
        }
        $q=$this->db->prepare('SELECT COUNT(*)'.$sql);$q->execute($parameters);
        $count=(int)$q->fetchColumn();$pages=max(1,(int)ceil($count/self::PAGE_SIZE));$page=min($page,$pages);
        $q=$this->db->prepare('SELECT '.self::COLUMNS.$sql.' ORDER BY b.quotation_id DESC,b.quotation_version DESC LIMIT '.self::PAGE_SIZE.' OFFSET '.(($page-1)*self::PAGE_SIZE));
        $q->execute($parameters);$options=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $option=$this->option($row);
            try{
                [$snapshot,$cost]=$this->verifyBinding($row);
                $option['label'].=' · '.(string)($snapshot['title']??'');
                $option['unavailable']=!is_string($cost['source_hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$cost['source_hash']);
                if($option['unavailable'])$option['label'].=' · historische bronhash ontbreekt';
            }catch(DomainException){
                $option['unavailable']=true;$option['label'].=' · broncontrole niet geslaagd';
            }
            $options[]=$option;
        }
        return ['options'=>$options,'page'=>$page,'pages'=>$pages,'count'=>$count,'search'=>$search];
    }

    /** Read an exact project-approved quotation source without requiring a target calculation draft. */
    public function readForProject(int $project,int $actor,string $selector):array
    {
        $this->assertProjectRead($actor,$project);
        if(!preg_match('/^approved:([1-9][0-9]{0,17}):([1-9][0-9]{0,8})$/D',$selector,$match))
            throw new DomainException('Kies een geldige goedgekeurde projectreferentie.');
        $owned=!$this->db->inTransaction();
        if($owned)$this->db->beginTransaction();
        try{
            [$sql,$parameters]=$this->projectSourceQuery($actor,$project);
            $q=$this->db->prepare('SELECT '.self::COLUMNS.$sql.' AND b.quotation_id=? AND b.quotation_version=?');
            $q->execute([...$parameters,$match[1],$match[2]]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($rows)!==1)throw new DomainException('Deze offerteversie is niet toegankelijk binnen dit project.');
            $row=$rows[0];[$snapshot,$cost]=$this->verifyBinding($row);
            if(!is_string($cost['source_hash']??null)||!preg_match('/^[a-f0-9]{64}$/D',$cost['source_hash']))
                throw new DomainException('Deze offerte bevat geen controleerbare bronhash voor hoeveelheden, normen en prijzen.');
            if(!is_string($snapshot['currency']??null)||!preg_match('/^[A-Z]{3}$/D',$snapshot['currency'])
                ||$snapshot['currency']!==$row['opportunity_currency'])
                throw new DomainException('De valuta van de goedgekeurde offertebron is niet consistent.');
            $direct=self::decimal($snapshot['direct_cost_ex_vat']??null);
            [$lines,$event]=$this->sourceLines($row,$cost['source_hash'],$direct);
            $sum='0.00000000';$expected=[];
            foreach($lines as $line){
                $projection=OfficeCalcLineRules::project($line);$sum=bcadd($sum,$projection['direct_total'],8);
                if(!$projection['included']||bccomp($projection['effective_quantity'],'0',4)===0)continue;
                foreach($projection['unit_costs'] as $kind=>$unit){
                    if(bccomp($unit,'0',4)===0)continue;
                    $expected[]=['line_id'=>(string)$line['id'].'-'.$kind,'quantity_decimal'=>$projection['effective_quantity'],
                        'cost_type'=>$kind,'unit_cost_decimal'=>$unit,'description'=>(string)$line['description']];
                }
            }
            if(bccomp($sum,$direct,8)!==0||$expected!==($cost['lines']??null))
                throw new DomainException('De exacte bronregels en de vastgelegde kostengrondslag komen niet overeen.');
            $point=$this->option($row);$point['label'].=' · '.(string)($snapshot['title']??'');
            $point+=['state'=>['calculation'=>['id'=>(int)$row['native_id']],
                'version'=>['id'=>(int)$row['native_version_id'],'calculation_id'=>(int)$row['native_id'],
                    'version_no'=>(int)$row['calculation_version'],'direct_cost'=>$direct],
                'lines'=>$lines],
                'verified'=>true,'reference'=>[
                    'draft_id'=>(int)$row['draft_id'],'opportunity_id'=>(int)$row['opportunity_id'],
                    'quotation_id'=>(int)$row['quotation_id'],'quotation_version'=>(int)$row['quotation_version'],
                    'project_id'=>(int)$row['project_id'],
                    'approval'=>$row['series_id']!==null?'Eerder goedgekeurd; exacte offerteversie uitgegeven':'Goedgekeurde actuele offerteversie',
                    'evidence'=>$event===null?'Bestaande bronregels komen exact overeen met de vastgelegde offertebron.':'Vastgelegde calculatieregistratie #'.$event['id'].' komt exact overeen met de offertebron.',
                    'source_hash'=>$cost['source_hash'],'snapshot_sha256'=>$row['snapshot_sha256'],'currency'=>$snapshot['currency']]];
            if($owned)$this->db->commit();
            return $point;
        }catch(\Throwable $error){
            if($owned&&$this->db->inTransaction())$this->db->rollBack();
            throw $error;
        }
    }

    private function verifyBinding(array $row): array
    {
        $snapshot=self::json((string)$row['snapshot_json'],(string)$row['snapshot_sha256']);
        $cost=self::json((string)$row['cost_json'],(string)$row['cost_sha256']);
        if (($cost['native_calculation_id']??null)!==(int)$row['native_id']
            || ($cost['native_version_id']??null)!==(int)$row['native_version_id']
            || (int)($snapshot['source']['deal_id']??0)!==(int)$row['opportunity_id']
            || (int)($snapshot['source']['draft_id']??0)!==(int)$row['draft_id']
            || (int)($snapshot['source']['calculation_version']??0)!==(int)$row['calculation_version']) {
            throw new DomainException('De offerte is niet aan één exacte calculatiebron gekoppeld.');
        }
        if ($row['series_id']!==null) {
            if ((int)$row['registered_calculation_id']!==(int)$row['office_calculation_id']
                || (int)$row['registered_calculation_version']!==(int)$row['calculation_version']) {
                throw new DomainException('De uitgegeven offerte verwijst naar een andere calculatie.');
            }
            (new \Brebo\Office\Quotation\OfficeIssuedQuotationReader($this->db))->read((int)$row['opportunity_id'],(int)$row['quotation_id'],(int)$row['quotation_version']);
        } elseif ((int)$row['current_version']!==(int)$row['quotation_version']
            || !in_array($row['current_status'],['approved','sent','accepted'],true)
            || (int)$row['approved_by']<1 || empty($row['approved_at'])
            || in_array((int)$row['approved_by'],[(int)$row['quotation_creator'],(int)$row['version_creator']],true)
            || (int)$row['header_calculation']!==(int)$row['office_calculation_id']
            || (int)$row['header_calculation_version']!==(int)$row['calculation_version']) {
            throw new DomainException('Goedkeuring van deze exacte offerteversie is niet aantoonbaar.');
        }
        return [$snapshot,$cost];
    }

    private static function json(string $raw, string $hash): array
    {
        if (strlen($raw)>8000000 || !preg_match('/^[a-f0-9]{64}$/D',$hash) || !hash_equals($hash,hash('sha256',$raw))) {
            throw new DomainException('De vastgelegde referentie kan niet worden gecontroleerd.');
        }
        try { $value=json_decode($raw,true,64,JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new DomainException('De vastgelegde referentie is onleesbaar.'); }
        if (!is_array($value)) throw new DomainException('De referentie bevat geen geldige momentopname.');
        return $value;
    }

    private static function decimal(mixed $value): string
    {
        if ((!is_string($value)&&!is_int($value)) || !preg_match('/^-?[0-9]{1,22}(?:\.[0-9]{1,8})?$/D',(string)$value)) {
            throw new DomainException('De referentie bevat een ongeldige decimale waarde.');
        }
        return bcadd((string)$value,'0',8);
    }

    /** Same exact serialization as OfficeCalculationQuotationDraft::sourceHash; no normalization of raw rows. */
    private function matchingLines(array $state, array $row, string $hash, string $direct): ?array
    {
        if ((string)($state['calculation']['id']??'')!==(string)$row['native_id']
            || (string)($state['version']['id']??'')!==(string)$row['native_version_id']
            || (string)($state['version']['calculation_id']??'')!==(string)$row['native_id']
            || !is_array($state['lines']??null) || !array_is_list($state['lines']) || count($state['lines'])>10000) return null;
        $lines=[];$ids=[];
        foreach ($state['lines'] as $line) {
            if (!is_array($line) || (string)($line['version_id']??'')!==(string)$row['native_version_id']
                || !isset($line['id']) || isset($ids[(string)$line['id']])) return null;
            $ids[(string)$line['id']]=true;
            if (($line['line_type']??null)==='item') $lines[]=$line;
        }
        $actual=hash('sha256',json_encode(['direct_cost'=>self::decimal($state['version']['direct_cost']??null),'lines'=>$lines],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        return $lines!==[] && hash_equals($hash,$actual) && bccomp(self::decimal($state['version']['direct_cost']),$direct,8)===0 ? $lines : null;
    }

    private function sourceLines(array $row, string $hash, string $direct): array
    {
        $q=$this->db->prepare('SELECT * FROM calculation_versions WHERE id=?');$q->execute([$row['native_version_id']]);
        $version=$q->fetch(PDO::FETCH_ASSOC);
        $q=$this->db->prepare('SELECT * FROM calculation_lines WHERE version_id=? ORDER BY sort_order,id');$q->execute([$row['native_version_id']]);
        $state=['calculation'=>['id'=>$row['native_id']],'version'=>$version,'lines'=>$q->fetchAll(PDO::FETCH_ASSOC)];
        if (($lines=$this->matchingLines($state,$row,$hash,$direct))!==null) return [$lines,null];
        // Fetch bounded chunks so a long audit history does not load every JSON snapshot at once.
        $before=null;
        do {
            $q=$this->db->prepare('SELECT id,after_json,content_hash FROM office_calc_crm_draft_changes WHERE draft_id=? AND event_kind IN ('.self::EVENTS.')'.($before===null?'':' AND id<?').' ORDER BY id DESC LIMIT 25');
            $q->execute($before===null?[$row['draft_id']]:[$row['draft_id'],$before]);$events=$q->fetchAll(PDO::FETCH_ASSOC);
            foreach ($events as $event) {
                $before=(int)$event['id'];
                try { $state=self::json((string)$event['after_json'],(string)$event['content_hash']);$lines=$this->matchingLines($state,$row,$hash,$direct); }
                catch (DomainException) { continue; }
                if ($lines!==null) return [$lines,$event];
            }
        } while (count($events)===25);
        throw new DomainException('De bronregels van deze goedgekeurde versie zijn niet meer exact controleerbaar. De actuele calculatie wordt niet als historische referentie gebruikt.');
    }

    private function commercialState(array &$state, mixed $commercial, array $row, mixed $amount, string $direct): void
    {
        if (!is_array($commercial) || !in_array($commercial['method']??null,['recipe_tail_costs','single_margin'],true)
            || (int)($commercial['calculation_version_id']??0)!==(int)$row['native_version_id']
            || (int)($commercial['calculation_version']??0)!==(int)$row['calculation_version']
            || (string)($commercial['amount_ex_vat_cents']??'')!==(string)$amount
            || bccomp(self::decimal($commercial['direct_cost_ex_vat']??null),$direct,8)!==0
            || bccomp(self::decimal($commercial['sales_price_ex_vat']??null),$state['version']['sales_price'],2)!==0
            || !is_array($commercial['recipes']??null)) throw new DomainException('De vastgelegde commerciële referentie klopt niet.');
        if (($commercial['method']??null)==='single_margin') {
            $state['version']['commercial_method']='single_margin';
            $state['version']['single_margin_pct']=self::decimal($commercial['single_margin_pct']??null);
            if (!is_int($commercial['totals']['margin_cents']??null)) {
                throw new DomainException('De vastgelegde marge ontbreekt.');
            }
        } else {
            $state['version']['commercial_method']='tail_costs';
        }
        foreach (['ak'=>'general_cost_pct','risk'=>'risk_pct','profit'=>'profit_pct'] as $key=>$field) {
            $state['version'][$field]=self::decimal($commercial['defaults'][$key]??null);
        }
        $state['version']['commercial_adjustment']=bcdiv(self::decimal($commercial['totals']['commercial_adjustment_cents']??null),'100',8);
        $state['commercial_overrides']=[];
        foreach ($commercial['recipes'] as $id=>$recipe) {
            if (!is_array($recipe) || (string)($recipe['recipe_instance_id']??'')!==(string)$id
                || !is_array($recipe['override_percentages']??null)) throw new DomainException('De vastgelegde receptpercentages ontbreken.');
            $overrides=['version_id'=>(int)$row['native_version_id'],'recipe_instance_id'=>(string)$id];
            foreach (['ak','risk','profit'] as $key) {
                if (!array_key_exists($key,$recipe['override_percentages'])) throw new DomainException('Een vastgelegd receptpercentage ontbreekt.');
                $value=$recipe['override_percentages'][$key];$overrides[$key.'_pct']=$value===null?null:self::decimal($value);
            }
            if (array_key_exists('margin',$recipe['override_percentages'])) {
                $m=$recipe['override_percentages']['margin'];
                $overrides['margin_pct']=$m===null?null:self::decimal($m);
            }
            $state['commercial_overrides'][]=$overrides;
        }
        if (($commercial['method']??null)==='single_margin') {
            if (!is_array($commercial['non_recipe_lines']??null)) {
                throw new DomainException('De vastgelegde losse margeonderdelen ontbreken.');
            }
            $state['commercial_line_overrides']=[];
            foreach ($commercial['non_recipe_lines'] as $id=>$item) {
                if (!is_array($item) || (int)($item['id']??0)!==(int)$id
                    || !is_array($item['override_percentages']??null)) {
                    throw new DomainException('Een vastgelegd los margeonderdeel klopt niet.');
                }
                $lineOverride=['version_id'=>(int)$row['native_version_id'],'calculation_line_id'=>(int)$id];
                foreach (['ak','risk','profit','margin'] as $rate) {
                    if (!array_key_exists($rate,$item['override_percentages'])) {
                        throw new DomainException('Een vastgelegd percentage van een losse regel ontbreekt.');
                    }
                    $value=$item['override_percentages'][$rate];
                    $lineOverride[$rate.'_pct']=$value===null?null:self::decimal($value);
                }
                if (array_filter(array_intersect_key($lineOverride,array_flip(['ak_pct','risk_pct','profit_pct','margin_pct'])),static fn($value):bool=>$value!==null)!==[]) {
                    $state['commercial_line_overrides'][]=$lineOverride;
                }
            }
        }
    }
}
