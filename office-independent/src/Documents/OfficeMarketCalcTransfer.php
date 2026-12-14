<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

use PDO;
use DomainException;
use Brebo\Office\Calculation\{OfficeCalcCrmDraftLineRepository,OfficeCalcDraftCollaboration,OfficeCalcLineRules};

require_once __DIR__.'/OfficeMarketImpactFinance.php';
require_once dirname(__DIR__).'/Calculation/OfficeCalcCrmDraftLineRepository.php';
require_once dirname(__DIR__).'/Calculation/OfficeCalcDraftCollaboration.php';
require_once dirname(__DIR__).'/Calculation/OfficeCalcLineRules.php';

/** Apply an exact reviewed index result to one ordinary manual concept-Calc line via its native writer. */
final class OfficeMarketCalcTransfer
{
    private readonly OfficeMarketImpactFinance $finance;
    private readonly OfficeMarketImpact $impact;
    private readonly OfficeCalcCrmDraftLineRepository $repo;
    private readonly OfficeCalcDraftCollaboration $collaboration;

    public function __construct(private readonly PDO $db){
        $this->finance=new OfficeMarketImpactFinance($db);
        $this->impact=new OfficeMarketImpact($db);
        $this->repo=new OfficeCalcCrmDraftLineRepository($db);
        $this->collaboration=new OfficeCalcDraftCollaboration($db);
    }
    private function lock(callable $work):mixed{
        if($this->db->inTransaction())throw new DomainException('Een zelfstandige calculatieoverdracht is vereist.');
        if((int)$this->db->query("SELECT GET_LOCK('office_market_monitor_import',0)")->fetchColumn()!==1)
            throw new DomainException('Bronregister wordt bijgewerkt.');
        try{
            if((int)$this->db->query("SELECT GET_LOCK('office_market_index_write',0)")->fetchColumn()!==1)
                throw new DomainException('Indexregister wordt bijgewerkt.');
            try{return $work();}finally{$this->db->query("SELECT RELEASE_LOCK('office_market_index_write')");}
        }finally{$this->db->query("SELECT RELEASE_LOCK('office_market_monitor_import')");}
    }
    private function rights(int $draft):callable{
        // Recheck the open Deal and its revision inside the native draft transaction.
        return function(PDO $connection,int $actor,int $opportunity)use($draft):bool{
            $suffix=$connection->inTransaction()&&$connection->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$connection->prepare('SELECT d.crm_revision,o.revision,o.stage,o.status,d.project_id
                FROM office_calc_crm_drafts d JOIN office_crm_opportunities o ON o.id=d.opportunity_id
                WHERE d.id=? AND d.opportunity_id=?'.$suffix);
            $q->execute([$draft,$opportunity]);$row=$q->fetch(PDO::FETCH_ASSOC);
            return is_array($row)&&$row['project_id']===null&&$row['status']==='open'
                &&in_array($row['stage'],['prospect','opportunity','proposal','negotiation'],true)
                &&(int)$row['crm_revision']===(int)$row['revision']
                &&$this->collaboration->canEdit($actor,$draft);
        };
    }
    private static function plain(array $line,array $raw):void{
        if($line['rule_type']!=='normal'||!$line['included']||str_starts_with($line['line_id'],'rcp-')
            ||$line['price_source_type']!=='manual'||$line['unit']===''||$line['building_element_id']!==null
            ||$line['quantity_source_ref']!==''||$line['material_loss_percent']!==null||$line['extra_labor_hours']!==null
            ||$line['labor_driver']!==null||bccomp($line['quantity_decimal'],$line['net_quantity_decimal'],4)!==0)
            throw new DomainException('Gebruik de eigen Calc-werkbank voor recepten, gekoppelde bronnen, normen, correcties en afwijkende regeltypes.');
        foreach(['calc_labor_driver','calc_labor_norm','calc_labor_hours','calc_labor_hourly_rate','calc_labor_rate_code',
            'office_source_id','source_reference','source_supplier','source_unit_price','source_price_date','source_document_id'] as $key){
            if(isset($raw[$key])&&$raw[$key]!=='')throw new DomainException('Bestaande norm- of brongegevens vereisen een domeinspecifieke bewerking.');
        }
        if(!in_array($raw['calc_quantity_source']??'manual',['manual',''],true))throw new DomainException('Gekoppelde hoeveelheid is beschermd.');
        $detail=$raw['source_details']??null;
        if($detail!==null&&$detail!==''){
            $data=json_decode($detail,true,16,JSON_THROW_ON_ERROR);
            if(!is_array($data)||array_diff(array_keys($data),['_office_rule_v1']))throw new DomainException('Bestaande bronmetadata is beschermd.');
        }
    }
    /** Find a 4-decimal unit price whose rounded record total exactly matches the approved cents. */
    public static function unitPrices(array $line,array $scenario):array{
        $quantity=$line['quantity_decimal'];
        if(!preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,4})?$/D',$quantity)||bccomp($quantity,'0',4)<=0)
            throw new DomainException('Hoeveelheid buiten native rekenbereik.');
        $result=[];$totals=[];
        foreach(OfficeMarketIndex::COMPONENTS as $code=>$name){
            $old=$line['cost_components'][$code];$row=$scenario['rows'][$code]??null;
            if(!is_string($old)||!preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D',$old)
                ||!is_array($row)||!is_int($row['base_cents'])||!is_int($row['adjusted_cents'])||$row['adjusted_cents']<0)
                throw new DomainException('Ongeldige kostengrondslag.');
            // Leave all unaffected unit prices unchanged (including sub-cent evidence).
            if($row['adjusted_cents']===$row['base_cents'])$new=bcadd($old,'0',4);
            else $new=bcadd(bcdiv((string)$row['adjusted_cents'],bcmul($quantity,'100',4),12),'0.00005',4);
            if(!preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D',$new))throw new DomainException('Eenheidsprijs buiten native bereik.');
            $result[$code]=$new;$totals[$code]=bcmul($new,$quantity,8);
        }
        $rounded=OfficeMarketImpactContext::componentCents($totals);
        $expected=[];foreach(OfficeMarketIndex::COMPONENTS as $key=>$name)$expected[$key]=$scenario['rows'][$key]['adjusted_cents'];
        if($rounded!==$expected||array_sum($expected)!==$scenario['after_cents'])
            throw new DomainException('Goedgekeurde bedragen passen niet exact in vier decimalen per eenheid; pas de grondslag handmatig aan.');
        return $result;
    }
    private function prepare(string $actor,int $id,int $proposalId,string $hash):array{
        if(!$this->finance->can($actor,'impact_finance_apply'))throw new DomainException('Financieel toepasrecht ontbreekt.');
        $record=$this->finance->read($actor,$id,$proposalId);
        $data=$record['data'];$scenario=$data['scenario'];$item=$data['item'];
        $proposal=$this->impact->read($actor,$proposalId);
        if(!$record['current']||$record['status']!=='approved'||!hash_equals($record['content_sha256'],$hash)
            ||$proposal['scope_kind']!=='calculation'||$item['kind']!=='line'||$scenario['status']!=='reviewed_measurement_scenario'
            ||$scenario['before_cents']===$scenario['after_cents'])
            throw new DomainException('Actueel goedgekeurd gemeten scenario op een gewone conceptregel vereist.');
        $draft=(int)$proposal['scope_id'];$rights=$this->rights($draft);
        $state=$this->collaboration->read($draft,(int)$actor,$rights,$this->repo);
        if(!hash_equals($proposal['data']['context']['revision'],$state['token']))throw new DomainException('Calculatierevisie is gewijzigd.');
        $rawState=$this->collaboration->state($draft);$this->collaboration->expect($state['token'],$rawState);
        $line=null;$raw=null;
        foreach($state['lines'] as $entry)if($entry['line_id']===$item['record_id']){$line=$entry;break;}
        if(!$line||!hash_equals($item['record_sha256'],OfficeMarketImpactContext::hash($line)))
            throw new DomainException('Regelrevisie is gewijzigd.');
        foreach($rawState['lines'] as $entry)if(substr((string)$entry['code'],2)===$line['line_id']){if($raw!==null)throw new DomainException('Regelidentiteit is niet uniek.');$raw=$entry;}
        if(!$raw)throw new DomainException('Canonieke regel ontbreekt.');
        self::plain($line,$raw);
        $prices=self::unitPrices($line,$scenario);
        $preview=['id'=>$id,'proposal_id'=>$proposalId,'financial_sha256'=>$hash,'draft_id'=>$draft,
            'revision'=>$state['token'],'line_id'=>$line['line_id'],'label'=>$line['description'],'quantity'=>$line['quantity_decimal'],
            'unit'=>$line['unit'],'cost_type'=>$line['cost_type'],'old_unit_costs'=>$line['cost_components'],'new_unit_costs'=>$prices,
            'before_cents'=>$scenario['before_cents'],'after_cents'=>$scenario['after_cents'],'source_sha256'=>$data['source_sha256']];
        return ['preview'=>$preview,'rights'=>$rights,'line'=>$line,'raw_id'=>(int)$raw['id']];
    }
    public function preview(string $actor,int $id,int $proposalId,string $hash):array{
        return $this->lock(fn()=>$this->prepare($actor,$id,$proposalId,$hash)['preview']);
    }
    public function apply(string $actor,int $id,int $proposalId,string $hash,string $previewHash):int{
        return $this->lock(function()use($actor,$id,$proposalId,$hash,$previewHash):int{
            $ready=$this->prepare($actor,$id,$proposalId,$hash);$p=$ready['preview'];$line=$ready['line'];$rights=$ready['rights'];
            if(!hash_equals(OfficeMarketImpactFinance::previewHash($p),$previewHash))throw new DomainException('Voorvertoning is gewijzigd; reken opnieuw.');
            $prices=$p['new_unit_costs'];$primary=$prices[$p['cost_type']];
            $reason='Marktmonitor financieel bewijs #'.$id.' SHA-256 '.$hash.'; bron '.$p['source_sha256'].'; directe regelkosten '.$p['before_cents'].' naar '.$p['after_cents'].' eurocent.';
            // Native writer owns transaction, draft ACL, expected revision, totals, audit and rollback.
            // Verify canonical projection before committing; no direct writes from the monitor.
            $verify=function(PDO $db,int $rowId,int $version)use($p,$ready,$actor,$rights):void{
                if($rowId!==$ready['raw_id'])throw new DomainException('Onverwachte nieuwe calculatieregel.');
                $rows=$this->repo->list($p['draft_id'],(int)$actor,$rights);
                foreach($rows as $row){
                    if($row['line_id']!==$p['line_id'])continue;
                    if($row['quantity_decimal']!==$p['quantity']||$row['description']!==$p['label']||$row['unit']!==$p['unit']
                        ||$row['cost_type']!==$p['cost_type']||$row['rule_type']!=='normal'
                        ||$row['heading_id']!==$ready['line']['heading_id']
                        ||$row['vat_percent']!==$ready['line']['vat_percent'])
                        throw new DomainException('Native regeleigenschappen zouden wijzigen.');
                    foreach($p['new_unit_costs'] as $key=>$value)if(bccomp($value,$row['cost_components'][$key],4)!==0)
                        throw new DomainException('Native prijs wijkt af.');
                    $totals=OfficeMarketImpactContext::componentCents($row['effective_component_totals']);
                    if($totals===null||array_sum($totals)!==$p['after_cents'])throw new DomainException('Native regelbedrag wijkt af.');
                    return;
                }
                throw new DomainException('Native regel ontbreekt na bewerking.');
            };
            $this->repo->save($p['draft_id'],(int)$actor,$p['line_id'],$p['cost_type'],$p['label'],
                max(1,(int)$p['quantity']),(int)bcadd(bcmul($primary,'100',4),'0.5',0),null,
                $rights,$p['revision'],$reason,$p['quantity'],$primary,$p['unit'],null,null,null,$prices,null,null,null,$verify);
            return $p['draft_id'];
        });
    }
}
