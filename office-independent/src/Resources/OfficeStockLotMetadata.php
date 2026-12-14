<?php
declare(strict_types=1);
namespace Brebo\Office\Resources;

use PDO;
use DomainException;
use Throwable;
use Brebo\Office\Materials\OfficeMaterialAccess;

require_once __DIR__.'/OfficeStockWorkspace.php';

/** Append-only article policy and label/quality evidence over existing positions
 * and warehouse receipts. This service never writes a stock balance or issues
 * material. One receipt may be marked usable only when the entire receipt
 * represents a single verified physical manufacturer's lot. */
final class OfficeStockLotMetadata
{
    private readonly OfficeStockWorkspace $workspace;
    public function __construct(private readonly PDO $db,private readonly int $actor)
    {
        $this->workspace=new OfficeStockWorkspace($db,$actor);
    }
    public static function ready(PDO $db):bool
    {
        if(!OfficeStockWorkspace::enabled()||getenv('OFFICE_TEST_STOCK_LOT_METADATA_ENABLED')!=='enabled'
            ||getenv('OFFICE_MATERIALS_CANONICAL_SCHEMA_VERIFIED')!=='enabled'
            ||(getenv('OFFICE_MATERIALS_CANONICAL_TABLE_PREFIX')?:'')!==''
            ||!is_string(getenv('OFFICE_INTAKE_PDO_DSN'))||getenv('OFFICE_INTAKE_PDO_DSN')!==getenv('OFFICE_MATERIALS_CANONICAL_PDO_DSN'))return false;
        try{
            $name=$db->query('SELECT DATABASE()')->fetchColumn();
            $fixture=$name==='office_stock_ledger_ci'&&PHP_SAPI==='cli-server'
                &&getenv('OFFICE_STOCK_HTTP_FIXTURE')==='enabled'&&getenv('OFFICE_PUBLIC_HOST')==='stock.test'
                &&in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true);
            if($name!=='brebo_office_test'&&!$fixture)return false;
            OfficeStockWorkspace::verifySchema($db);
            $sql=dirname(__DIR__,2).'/schema/office-stock-lot-metadata.sql';
            $expected=is_file($sql)?hash_file('sha256',$sql):false;
            $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
            $q->execute(['stock-lot-metadata-20261213-v1']);$actual=$q->fetchColumn();
            if(!is_string($expected)||!is_string($actual)||!hash_equals($expected,$actual))return false;
            $db->query('SELECT catalogue_article_id,revision,article_key,position_id,method,actor_id,reason,created_at FROM office_stock_lot_policy_events LIMIT 0');
            $db->query('SELECT receipt_id,revision,position_id,article_key,receipt_quantity_milli,receipt_received_at,single_lot,lot_code,expiry_kind,expires_on,quality_state,evidence_ref,actor_id,reason,created_at FROM office_stock_lot_evidence_events LIMIT 0');
            return true;
        }catch(Throwable $e){return false;}
    }
    public function canManage():bool
    {
        return self::ready($this->db)&&$this->workspace->isAdmin()&&(new OfficeMaterialAccess($this->db))->allows((string)$this->actor,'read');
    }
    private function access(bool $settings):void
    {
        if(!self::ready($this->db)||($settings?!$this->workspace->isAdmin():!OfficeStockWorkspace::allows($this->db,$this->actor,'read')))
            throw new DomainException('Partijregistratie niet beschikbaar of niet toegestaan.');
    }
    private function requireManage():void
    {
        if(!$this->canManage())throw new DomainException('Partijbeheer vereist bevoegd sitebeheer en materialen-leesrecht.');
    }
    private function query(string $sql,array $args=[]):\PDOStatement
    {
        $q=$this->db->prepare($sql);$q->execute($args);return $q;
    }
    private static function clean(string $value,int $max,bool $required=true):string
    {
        $value=trim($value);
        if(($required&&$value==='')||!mb_check_encoding($value,'UTF-8')||mb_strlen($value,'UTF-8')>$max||preg_match('/[\x00-\x1f\x7f]/',$value))
            throw new DomainException('Ongeldige partijinvoer.');
        return $value;
    }
    private static function qty(mixed $n,bool $positive=false):int
    {
        return OfficeStockWorkspace::integer($n,$positive);
    }
    private static function identity(array $row):string
    {
        $identity=[strtoupper(self::clean((string)$row['article_code'],191)),self::clean((string)$row['specification'],500),self::clean((string)$row['unit'],32)];
        return hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }
    private function position(int $position,bool $lock):array
    {
        self::qty($position,true);
        $r=$this->query('SELECT p.* FROM office_stock_positions p JOIN office_stock_locations l ON l.id=p.location_id
            WHERE p.id=? AND l.active=1'.($lock?' FOR UPDATE':''),[$position])->fetch(PDO::FETCH_ASSOC);
        if(!$r||!hash_equals((string)$r['article_key'],self::identity($r)))throw new DomainException('Voorraadidentiteit niet beschikbaar.');
        if($lock){
            // The canonical article is checked again, not resolved from form text.
            $a=$this->workspace->articles('',self::qty($r['catalogue_article_id'],true));
            if(count($a)!==1||!hash_equals((string)$r['article_key'],self::identity($a[0])))
                throw new DomainException('Actuele beoordeelde artikelidentiteit ontbreekt.');
        }
        return $r;
    }
    private function policy(array $p,bool $lock=false):?array
    {
        $r=$this->query('SELECT * FROM office_stock_lot_policy_events WHERE catalogue_article_id=? ORDER BY revision DESC LIMIT 1'.($lock?' FOR UPDATE':''),
            [$p['catalogue_article_id']])->fetch(PDO::FETCH_ASSOC);
        if(!$r)return null;
        if(!hash_equals((string)$p['article_key'],(string)$r['article_key']))throw new DomainException('Partijbeleid hoort bij een andere artikelidentiteit.');
        $r['revision']=self::qty($r['revision'],true);return $r;
    }
    private function tx(callable $fn):mixed
    {
        if($this->db->inTransaction())throw new DomainException('Partijbeheer vereist een eigen transactie.');
        $this->db->beginTransaction();
        try{$this->requireManage();$result=$fn();$this->db->commit();return $result;}
        catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function savePolicy(int $position,string $method,int $revision,string $reason):void
    {
        $this->requireManage();self::qty($revision);$reason=self::clean($reason,500);
        if(!in_array($method,['FIFO','FEFO'],true))throw new DomainException('Kies FIFO of FEFO op basis van gecontroleerde houdbaarheid.');
        $this->tx(function()use($position,$method,$revision,$reason):void{
            $p=$this->position($position,true);$old=$this->policy($p,true);
            if(($old['revision']??0)!==$revision||$revision===PHP_INT_MAX)throw new DomainException('Artikelbeleid gewijzigd; open de positie opnieuw.');
            // Unique article/revision also serializes conflicting first writes across locations.
            $this->query('INSERT INTO office_stock_lot_policy_events(catalogue_article_id,revision,article_key,position_id,method,actor_id,reason)
                VALUES(?,?,?,?,?,?,?)',[$p['catalogue_article_id'],$revision+1,$p['article_key'],$position,$method,$this->actor,$reason]);
        });
    }
    private function receiptQuery():string
    {
        return 'SELECT a.*,r.quantity_milli AS source_quantity,r.received_at,l.baseline_line_id AS source_line,o.project_id AS source_project,o.status
            FROM office_stock_receipt_allocations a JOIN office_work_budget_receipts r ON r.id=a.receipt_id
            JOIN office_work_budget_purchase_order_lines l ON l.id=r.order_line_id
            JOIN office_work_budget_purchase_orders o ON o.id=l.order_id';
    }
    private function verifyReceipt(array $p,array $r):void
    {
        $n=self::qty($r['received_milli'],true);$held=self::qty($r['held_milli']);$issued=self::qty($r['issued_milli']);
        $released=self::qty($r['released_milli']);$returned=self::qty($r['returned_milli']);
        if(self::qty($r['position_id'],true)!==self::qty($p['id'],true)||self::qty($r['source_quantity'],true)!==$n
            ||$held>$n||$issued>$n-$held||$released!==$n-$held-$issued||$returned>$issued
            ||self::qty($r['source_project'],true)!==self::qty($r['project_id'],true)
            ||self::qty($r['source_line'],true)!==self::qty($r['baseline_line_id'],true)||$r['status']!=='issued')
            throw new DomainException('Magazijnontvangst niet gereconcilieerd.');
    }
    private function latestEvidence(array $p,array $receipt,bool $lock=false):?array
    {
        $r=$this->query('SELECT * FROM office_stock_lot_evidence_events WHERE receipt_id=? ORDER BY revision DESC LIMIT 1'.($lock?' FOR UPDATE':''),
            [$receipt['receipt_id']])->fetch(PDO::FETCH_ASSOC);
        if(!$r)return null;
        if(self::qty($r['position_id'],true)!==self::qty($p['id'],true)||!hash_equals((string)$p['article_key'],(string)$r['article_key'])
            ||self::qty($r['receipt_quantity_milli'],true)!==self::qty($receipt['received_milli'],true)
            ||$r['receipt_received_at']!==$receipt['received_at'])throw new DomainException('Ontvangstidentiteit gewijzigd; partijbewijs opnieuw beoordelen.');
        $r['revision']=self::qty($r['revision'],true);return $r;
    }
    private static function today():string
    {
        return (new \DateTimeImmutable('today',new \DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
    }
    private static function validDate(string $date):bool
    {
        return preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$date,$m)===1&&checkdate((int)$m[2],(int)$m[3],(int)$m[1])&&(int)$m[1]>=1000;
    }
    private static function labelState(?array $policy,?array $e):string
    {
        if($e===null)return 'NO_EVIDENCE';
        if($e['quality_state']==='quarantine')return 'QUARANTINE';
        if($e['quality_state']!=='verified_usable'||(int)$e['single_lot']!==1)return 'UNKNOWN';
        if($e['expires_on']!==null&&$e['expires_on']<=self::today())return 'EXPIRED';
        if($policy===null||($policy['method']==='FIFO'&&$e['expiry_kind']!=='not_applicable')
            ||($policy['method']==='FEFO'&&$e['expiry_kind']!=='dated'))return 'POLICY_REVIEW';
        return 'LABEL_VERIFIED';
    }
    public function saveEvidence(int $position,int $receipt,int $revision,bool $single,string $lot,string $kind,string $date,
        string $quality,string $evidence,string $reason):void
    {
        $this->requireManage();self::qty($receipt,true);self::qty($revision);
        $lot=self::clean($lot,120,false);$evidence=self::clean($evidence,500);$reason=self::clean($reason,500);$date=trim($date);
        if(!in_array($kind,['dated','not_applicable','unknown'],true)||!in_array($quality,['verified_usable','quarantine','unknown'],true)
            ||($kind==='dated'?!self::validDate($date):$date!=='')
            ||(!$single&&($lot!==''||$kind!=='unknown'||$quality==='verified_usable'))
            ||($quality==='verified_usable'&&($lot===''||$kind==='unknown')))throw new DomainException('Partijlabel, houdbaarheid en kwaliteitsstatus sluiten niet aan.');
        $expires=$date===''?null:$date;
        $this->tx(function()use($position,$receipt,$revision,$single,$lot,$kind,$expires,$quality,$evidence,$reason):void{
            $p=$this->position($position,true);$policy=$this->policy($p,true);
            $r=$this->query($this->receiptQuery().' WHERE a.receipt_id=? AND a.position_id=? FOR UPDATE',[$receipt,$position])->fetch(PDO::FETCH_ASSOC);
            if(!$r)throw new DomainException('Kies een bestaande magazijnontvangst binnen deze positie.');
            $this->verifyReceipt($p,$r);
            if(self::qty($r['held_milli'])===0)throw new DomainException('Ontvangst heeft geen resterend gereserveerd partijsaldo.');
            $old=$this->latestEvidence($p,$r,true);
            if(($old['revision']??0)!==$revision||$revision===PHP_INT_MAX)throw new DomainException('Partijbewijs gewijzigd; open de positie opnieuw.');
            $entry=['single_lot'=>(int)$single,'expiry_kind'=>$kind,'expires_on'=>$expires,'quality_state'=>$quality];
            if($quality==='verified_usable'&&(self::labelState($policy,$entry)!=='LABEL_VERIFIED'
                ||substr((string)$r['received_at'],0,10)>self::today()))
                throw new DomainException('Bruikbaar vereist een actueel passend artikelbeleid en niet-verlopen partijbewijs.');
            $this->query('INSERT INTO office_stock_lot_evidence_events(receipt_id,revision,position_id,article_key,receipt_quantity_milli,receipt_received_at,
                single_lot,lot_code,expiry_kind,expires_on,quality_state,evidence_ref,actor_id,reason) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$receipt,$revision+1,$position,$p['article_key'],$r['received_milli'],$r['received_at'],(int)$single,$lot,$kind,$expires,$quality,$evidence,$this->actor,$reason]);
        });
    }
    /** Informational only: receipt-held quantities come from the canonical
     * stock receipt allocations. No project names, evidence refs, or admin
     * audit fields are returned to ordinary stock readers. */
    public function forPosition(int $position,bool $settings,int $page=0):array
    {
        $this->access($settings);
        if($page<0||$page>10000)throw new DomainException('Ongeldige partijpagina.');
        $p=$this->position($position,false);$policy=$this->policy($p);
        $rows=$this->query($this->receiptQuery().' WHERE a.position_id=? AND a.held_milli>0 ORDER BY r.received_at,a.receipt_id LIMIT 51 OFFSET '.($page*50),[$position])->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>50;if($more)array_pop($rows);
        $out=[];
        foreach($rows as$r){
            $this->verifyReceipt($p,$r);$e=$this->latestEvidence($p,$r);
            $record=['receipt_id'=>self::qty($r['receipt_id'],true),'received_at'=>$r['received_at'],'received_milli'=>self::qty($r['received_milli'],true),
                'held_milli'=>self::qty($r['held_milli']),'revision'=>$e['revision']??0,'single_lot'=>(int)($e['single_lot']??0),
                'lot_code'=>$e['lot_code']??'','expiry_kind'=>$e['expiry_kind']??'unknown','expires_on'=>$e['expires_on']??null,
                'quality_state'=>$e['quality_state']??'unknown','label_state'=>self::labelState($policy,$e)];
            if($settings)$record+=['evidence_ref'=>$e['evidence_ref']??'','reason'=>$e['reason']??'','actor_id'=>$e['actor_id']??null,'created_at'=>$e['created_at']??null];
            $out[]=$record;
        }
        $summary=$policy===null?null:['method'=>$policy['method'],'revision'=>$policy['revision']];
        if($settings&&$summary!==null)$summary+=['reason'=>$policy['reason'],'actor_id'=>$policy['actor_id'],'created_at'=>$policy['created_at']];
        return ['policy'=>$summary,'receipts'=>$out,'more'=>$more];
    }
}
