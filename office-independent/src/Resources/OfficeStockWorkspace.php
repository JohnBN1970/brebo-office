<?php
declare(strict_types=1);
namespace Brebo\Office\Resources;

use PDO;
use DomainException;
use Throwable;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Materials\OfficeMaterialAccess;
use Brebo\Office\Materials\MaterialCatalogConnection;
use Brebo\Office\WorkingBudget\StockLedgerService;
use Brebo\Office\WorkingBudget\MaterialIdentityReadModel;

require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';
require_once dirname(__DIR__).'/Materials/OfficeMaterialAccess.php';
require_once dirname(__DIR__).'/Materials/MaterialCatalogConnection.php';
require_once dirname(__DIR__).'/WorkingBudget/StockLedgerService.php';

/** Resources operations and site-administration configuration over one ledger.
 * No grants on construction, no HTTP DDL, no alternative article database.
 * This boundary exposes counts and readback, not project/order writes.
 */
final class OfficeStockWorkspace
{
    public function __construct(private readonly PDO $db,private readonly int $actor,private readonly ?PDO $catalogue=null,private readonly string $prefix='')
    {
        if ($actor<1||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$db->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION
            ||!preg_match('/^[A-Za-z0-9_]{0,32}$/D',$prefix)) throw new DomainException('Ongeldige voorraadcontext.');
    }

    public static function enabled(): bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            &&getenv('OFFICE_TEST_STOCK_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_STOCK_SCHEMA_VERIFIED')==='enabled';
    }

    public static function verifySchema(PDO $db): void
    {
        $path=dirname(__DIR__,2).'/schema/office-stock-ledger.sql';
        $expected=is_file($path)?hash_file('sha256',$path):false;
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute(['stock-ledger-20261212-v1']);$actual=$q->fetchColumn();
        if (!is_string($expected)||!is_string($actual)||!hash_equals($expected,$actual)) {
            throw new \RuntimeException('Voorraadschema niet geverifieerd.');
        }
    }

    public static function allows(PDO $db,int $actor,string $permission):bool
    {
        if ($actor<1||!in_array($permission,['read','count'],true)) return false;
        $q=$db->prepare("SELECT 1 FROM office_module_permissions p JOIN office_operator_accounts a ON a.id=p.operator_id
            WHERE a.active=1 AND p.operator_id=? AND p.module='stock' AND p.permission=? LIMIT 1");
        $q->execute([$actor,$permission]);
        return $q->fetchColumn()!==false;
    }

    public function isAdmin():bool
    {
        return (new OfficeTestSiteAdministratorAccess($this->db))->isAuthorized((string)$this->actor,true);
    }

    public function canCount():bool
    {
        return self::allows($this->db,$this->actor,'read')&&self::allows($this->db,$this->actor,'count');
    }

    private function admin():void
    {
        if (!$this->isAdmin()) throw new DomainException('Alleen bevoegd sitebeheer.');
    }

    private function read(bool $settings):void
    {
        if ($settings) $this->admin();
        elseif (!self::allows($this->db,$this->actor,'read')) throw new DomainException('Geen leesrecht voor voorraad.');
    }

    private function query(string $sql,array $args=[]):\PDOStatement
    {
        $q=$this->db->prepare($sql);$q->execute($args);return $q;
    }

    private function transaction(callable $fn):mixed
    {
        if ($this->db->inTransaction()) throw new DomainException('Voorraadbeheer vereist een eigen transactie.');
        $this->db->beginTransaction();
        try {$this->admin();$result=$fn();$this->db->commit();return $result;}
        catch (Throwable $e) {if ($this->db->inTransaction()) $this->db->rollBack();throw $e;}
    }

    public static function integer(mixed $raw,bool $positive=false):int
    {
        if ((!is_int($raw)&&!is_string($raw))||!preg_match('/^(0|[1-9][0-9]*)$/D',(string)$raw)
            ||($n=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>$positive?1:0]]))===false) {
            throw new DomainException('Ongeldig geheel getal.');
        }
        return $n;
    }

    public static function quantity(mixed $raw):int
    {
        if (!is_string($raw)||!preg_match('/^(0|[1-9][0-9]{0,11})(?:[.,][0-9]{1,3})?$/D',trim($raw))) {
            throw new DomainException('Hoeveelheid: maximaal drie decimalen.');
        }
        $q=MaterialIdentityReadModel::exactMilli(str_replace(',','.',trim($raw)));
        if ($q===null) throw new DomainException('Ongeldige hoeveelheid.');
        return $q;
    }

    public static function format(?int $milli):string
    {
        if ($milli===null) return 'Onbekend';
        $fraction=$milli%1000;
        return (string)intdiv($milli,1000).($fraction===0?'':','.rtrim(str_pad((string)$fraction,3,'0',STR_PAD_LEFT),'0'));
    }

    private static function reason(string $value):string
    {
        $value=trim($value);
        if ($value===''||!mb_check_encoding($value,'UTF-8')||mb_strlen($value,'UTF-8')>500||preg_match('/[\x00-\x1f\x7f]/',$value)) {
            throw new DomainException('Geef een geldige reden voor de wijziging.');
        }
        return $value;
    }

    private function ledger():StockLedgerService
    {
        return new StockLedgerService($this->db,
            function(int $actor,?int $location,string $action):bool {
                if ($actor!==$this->actor) return false;
                return match($action){
                    'manage_locations','manage_positions'=>$this->isAdmin(),
                    'read'=>self::allows($this->db,$actor,'read'),
                    'count'=>$this->canCount(),
                    default=>false,
                };
            },
            static fn()=>false, // Project release + procurement adapters remain separate gates.
            function(int $article,int $actor):?array {
                if ($actor!==$this->actor) return null;
                $rows=$this->articles('', $article);
                return count($rows)===1?$rows[0]:null;
            });
    }

    /** Active base articles with reviewed import evidence; no free-text article
     * creation, substitution from a supplier variant or inferred supplier mapping.
     * Exact catalogue code, description and base unit must match project identity.
     */
    public function articles(string $search,?int $id=null):array
    {
        $this->admin();
        if (!(new OfficeMaterialAccess($this->db))->allows((string)$this->actor,'read')) {
            throw new DomainException('Voor artikelkeuze is ook materialen-leesrecht nodig.');
        }
        $db=$this->catalogue??MaterialCatalogConnection::fromEnvironment();
        $t=fn(string $name):string=>chr(96).$this->prefix.$name.chr(96);
        $sql='SELECT a.id AS catalogue_article_id,a.code AS article_code,a.description AS specification,a.base_unit AS unit
            FROM '.$t('brebo_article').' a WHERE a.active=1 AND EXISTS(
              SELECT 1 FROM '.$t('brebo_supplier_article').' sa
              JOIN '.$t('brebo_supplier').' s ON s.id=sa.supplier_id
              JOIN '.$t('brebo_article_price').' p ON p.supplier_article_id=sa.id
              JOIN '.$t('brebo_catalog_import').' ci ON ci.id=p.catalog_import_id
              JOIN '.$t('brebo_material_import_reviews').' r ON r.catalog_import_id=ci.id
              WHERE sa.article_id=a.id AND sa.active=1 AND s.active=1 AND ci.status=\'actief\')';
        $params=[];
        if ($id!==null) {$sql.=' AND a.id=?';$params[]=$id;}
        $search=mb_substr(trim($search),0,120);
        if ($search!=='') {$sql.=' AND (LOCATE(?,a.code)>0 OR LOCATE(?,a.description)>0)';array_push($params,$search,$search);}
        $q=$db->prepare($sql.' ORDER BY a.code,a.id LIMIT 50');
        $q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) $row['catalogue_article_id']=self::integer($row['catalogue_article_id'],true);
        unset($row);
        return $rows;
    }

    public function locations():array
    {
        $this->admin();
        return $this->query('SELECT id,code,name FROM office_stock_locations WHERE active=1 ORDER BY code LIMIT 1000')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function addLocation(string $code,string $name):int
    {
        $this->admin();return $this->ledger()->registerLocation($this->actor,strtoupper(trim($code)),$name);
    }

    public function addPosition(int $location,int $article):int
    {
        $this->admin();return $this->ledger()->registerPosition($this->actor,$location,$article);
    }

    public function countStock(int $position,int $quantity,int $revision,string $key,string $reason):array
    {
        if (!$this->canCount()) throw new DomainException('Geen recht om voorraad te tellen.');
        return $this->ledger()->recordCount($this->actor,$position,$quantity,$revision,$key,$reason);
    }

    /** One row per exact position; do not aggregate incompatible units. */
    public function positions(bool $settings,string $search,int $page=0,?int $position=null):array
    {
        $this->read($settings);
        if ($page<0||$page>10000) throw new DomainException('Ongeldige pagina.');
        $sql='SELECT p.id,p.location_id,p.article_code,p.specification,p.unit,p.physical_milli,p.reserved_milli,p.revision,
            l.code AS location_code,l.name AS location_name,s.mode,s.min_milli,s.max_milli,s.revision AS policy_revision,
            COALESCE((SELECT SUM(r.held_milli) FROM office_stock_reservations r WHERE r.position_id=p.id),0)
            +COALESCE((SELECT SUM(a.held_milli) FROM office_stock_receipt_allocations a WHERE a.position_id=p.id),0) AS actual_reserved
            FROM office_stock_positions p JOIN office_stock_locations l ON l.id=p.location_id
            LEFT JOIN office_stock_policies s ON s.position_id=p.id WHERE l.active=1';
        $params=[];
        if ($position!==null) {$sql.=' AND p.id=?';$params[]=$position;}
        $search=mb_substr(trim($search),0,120);
        if ($search!=='') {$sql.=' AND (LOCATE(?,p.article_code)>0 OR LOCATE(?,p.specification)>0 OR LOCATE(?,l.name)>0 OR LOCATE(?,l.code)>0)';array_push($params,$search,$search,$search,$search);}
        $rows=$this->query($sql.' ORDER BY p.article_code,l.code,p.id LIMIT 51 OFFSET '.($page*50),$params)->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>50;if($more)array_pop($rows);
        foreach($rows as &$r) {
            foreach(['id','location_id','reserved_milli','revision','actual_reserved'] as $field) $r[$field]=self::integer($r[$field]);
            foreach(['physical_milli','min_milli','max_milli','policy_revision'] as $field) $r[$field]=$r[$field]===null?null:self::integer($r[$field]);
            $valid=$r['reserved_milli']===$r['actual_reserved']&&($r['physical_milli']===null?$r['reserved_milli']===0:$r['reserved_milli']<=$r['physical_milli']);
            $r['reconciled']=$valid;
            $r['available_milli']=$valid&&$r['physical_milli']!==null?$r['physical_milli']-$r['reserved_milli']:null;
            // Physical threshold only, not net purchase advice.
            $r['below_minimum']=$r['mode']==='min_max'&&$r['available_milli']!==null&&$r['min_milli']!==null&&$r['available_milli']<$r['min_milli'];
        }
        unset($r);
        return ['rows'=>$rows,'more'=>$more];
    }

    public function history(int $position):array
    {
        $this->read(false);
        $r=$this->positions(false,'',0,$position)['rows'];
        if(count($r)!==1)throw new DomainException('Voorraadpositie niet beschikbaar.');
        $events=$this->query('SELECT id,event_type,result_json,created_at,reason FROM office_stock_events WHERE position_id=? ORDER BY id DESC LIMIT 50',[$position])->fetchAll(PDO::FETCH_ASSOC);
        foreach($events as &$event) {
            $data=json_decode($event['result_json'],true,512,JSON_THROW_ON_ERROR);
            $event['physical_before']=$data['before']['physical_milli']??null;
            $event['physical_after']=$data['after']['physical_milli']??null;
            $event['reserved_after']=$data['after']['reserved_milli']??null;
            if ($event['event_type']!=='count') $event['reason']='';
            unset($event['result_json']);
        }
        unset($event);return $events;
    }

    public function savePolicy(int $position,string $mode,int $min,int $max,int $revision,string $reason):void
    {
        self::integer($position,true);self::integer($min);self::integer($max);self::integer($revision);
        $reason=self::reason($reason);
        if (!in_array($mode,['project','min_max'],true)||$min>$max
            ||($mode==='project'&&($min!==0||$max!==0))||($mode==='min_max'&&$max===0)) {
            throw new DomainException('Ongeldig voorraadbeleid.');
        }
        $this->transaction(function()use($position,$mode,$min,$max,$revision,$reason):void {
            if ($this->query('SELECT p.id FROM office_stock_positions p JOIN office_stock_locations l ON l.id=p.location_id WHERE p.id=? AND l.active=1 FOR UPDATE',[$position])->fetchColumn()===false) throw new DomainException('Voorraadpositie ontbreekt.');
            $row=$this->query('SELECT mode,min_milli,max_milli,revision FROM office_stock_policies WHERE position_id=? FOR UPDATE',[$position])->fetch(PDO::FETCH_ASSOC);
            $before=$row===false?null:['mode'=>$row['mode'],'min_milli'=>self::integer($row['min_milli']),'max_milli'=>self::integer($row['max_milli']),'revision'=>self::integer($row['revision'],true)];
            if (($before['revision']??0)!==$revision||$revision===PHP_INT_MAX) throw new DomainException('Voorraadbeleid is gewijzigd; heropen de pagina.');
            $after=['mode'=>$mode,'min_milli'=>$min,'max_milli'=>$max,'revision'=>$revision+1];
            $this->query('INSERT INTO office_stock_policies(position_id,mode,min_milli,max_milli,revision,updated_by)
                VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE mode=VALUES(mode),min_milli=VALUES(min_milli),max_milli=VALUES(max_milli),
                revision=VALUES(revision),updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP',[$position,$mode,$min,$max,$revision+1,$this->actor]);
            $this->audit('policy',$position,$before,$after,$reason);
        });
    }

    public function operators():array
    {
        $this->admin();
        return $this->query("SELECT a.id,a.username,
            EXISTS(SELECT 1 FROM office_module_permissions p WHERE p.operator_id=a.id AND p.module='stock' AND p.permission='read') AS can_read,
            EXISTS(SELECT 1 FROM office_module_permissions p WHERE p.operator_id=a.id AND p.module='stock' AND p.permission='count') AS can_count
            FROM office_operator_accounts a WHERE a.active=1 ORDER BY a.username,a.id LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function setPermissions(int $target,bool $read,bool $count,bool $expectedRead,bool $expectedCount,string $reason):void
    {
        self::integer($target,true);$reason=self::reason($reason);
        if($count&&!$read)throw new DomainException('Telrecht vereist leesrecht.');
        $this->transaction(function()use($target,$read,$count,$expectedRead,$expectedCount,$reason):void{
            if($this->query('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 FOR UPDATE',[$target])->fetchColumn()===false)throw new DomainException('Actief account ontbreekt.');
            $rows=$this->query("SELECT permission FROM office_module_permissions WHERE operator_id=? AND module='stock' AND permission IN ('read','count') FOR UPDATE",[$target])->fetchAll(PDO::FETCH_COLUMN);
            $before=['read'=>in_array('read',$rows,true),'count'=>in_array('count',$rows,true)];
            if($before!==['read'=>$expectedRead,'count'=>$expectedCount])throw new DomainException('Rechten zijn gewijzigd; heropen de pagina.');
            $after=['read'=>$read,'count'=>$count];if($before===$after)return;
            foreach($after as $permission=>$allow) {
                if($allow&&!$before[$permission])$this->query("INSERT INTO office_module_permissions(operator_id,module,permission) VALUES(?,'stock',?)",[$target,$permission]);
                elseif(!$allow&&$before[$permission])$this->query("DELETE FROM office_module_permissions WHERE operator_id=? AND module='stock' AND permission=?",[$target,$permission]);
            }
            $this->audit('permissions',$target,$before,$after,$reason);
        });
    }

    private function audit(string $kind,int $id,?array $before,array $after,string $reason):void
    {
        $this->query('INSERT INTO office_stock_settings_events(actor_id,subject_type,subject_id,before_json,after_json,reason) VALUES(?,?,?,?,?,?)',
            [$this->actor,$kind,$id,json_encode($before,JSON_THROW_ON_ERROR),json_encode($after,JSON_THROW_ON_ERROR),$reason]);
    }
}
