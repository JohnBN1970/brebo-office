<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use DateTimeImmutable;
use DomainException;
use PDO;
use RuntimeException;

require_once __DIR__.'/OfficeMarketMonitor.php';

/** Reviewed historical index evidence and deterministic, read-only scenario arithmetic. */
final class OfficeMarketIndex
{
    public const MIGRATION = 'market-index-evidence-20261214-v1';
    public const COMPONENTS = ['labor'=>'Arbeid','material'=>'Materiaal','equipment'=>'Materieel','subcontract'=>'Onderaanneming','other'=>'Overige kosten'];
    public const SCOPES = ['maintenance'=>'Onderhoud','renovation'=>'Renovatie','new_build'=>'Nieuwbouw','general'=>'Algemeen'];
    public const KINDS = ['measurement'=>'Meting','forecast'=>'Prognose'];
    private const HOSTS = ['www.cbs.nl','opendata.cbs.nl','www.rvo.nl','www.eib.nl','www.bouwendnederland.nl','iplo.nl','zoek.officielebekendmakingen.nl','www.officielebekendmakingen.nl'];
    private const COLUMNS = ['id','series_sha256','component','scope_code','publisher','series_code','basis_period','period_code','value_units','kind','source_url','source_date','evidence_note','content_sha256','author_id','created_at','status','reviewer_id','reviewed_at','review_reason'];

    private readonly OfficeMarketMonitor $monitor;
    public function __construct(private readonly PDO $db) { $this->monitor=new OfficeMarketMonitor($db); }

    public static function ddl(): string
    {
        return "CREATE TABLE IF NOT EXISTS office_market_index_revisions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            series_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
            component VARCHAR(20) NOT NULL, scope_code VARCHAR(20) NOT NULL,
            publisher VARCHAR(100) NOT NULL, series_code VARCHAR(160) NOT NULL,
            basis_period VARCHAR(7) NOT NULL, period_code CHAR(7) NOT NULL,
            value_units INT UNSIGNED NOT NULL, kind VARCHAR(16) NOT NULL,
            source_url VARCHAR(2048) NOT NULL, source_date DATE NOT NULL,
            evidence_note VARCHAR(1000) NOT NULL, content_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
            author_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL,
            status VARCHAR(16) NOT NULL, reviewer_id BIGINT UNSIGNED NULL,
            reviewed_at DATETIME NULL, review_reason VARCHAR(1000) NULL,
            UNIQUE KEY market_index_content (content_sha256),
            KEY market_index_history (series_sha256,period_code,id),
            KEY market_index_component (component,scope_code,period_code,id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    private static function ledger(PDO $db): mixed
    {
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute([self::MIGRATION]); return $q->fetchColumn();
    }
    private static function present(PDO $db): bool
    {
        return $db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_index_revisions'")->fetchColumn()!==false;
    }
    private static function verified(PDO $db): bool
    {
        $columns=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_index_revisions' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
        $keys=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_index_revisions' AND INDEX_NAME='market_index_content' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
        $engine=$db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_index_revisions'")->fetchColumn();
        return $columns===self::COLUMNS && $keys===['content_sha256'] && $engine==='InnoDB';
    }
    public static function registered(PDO $db): bool
    {
        return hash_equals(hash('sha256',self::ddl()),(string)self::ledger($db)) && self::verified($db);
    }
    public static function migrate(PDO $db,bool $apply): string
    {
        if (PHP_SAPI!=='cli'||$db->inTransaction()||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test'],true)) throw new RuntimeException('INDEX_MIGRATION_TEST_ONLY');
        require_once __DIR__.'/OfficeMarketMonitorSchema.php';
        if (!OfficeMarketMonitorSchema::registered($db)) throw new RuntimeException('INDEX_SOURCE_SCHEMA_REQUIRED');
        if ((int)$db->query("SELECT GET_LOCK('office_market_index_schema',0)")->fetchColumn()!==1) throw new RuntimeException('INDEX_MIGRATION_BUSY');
        try {
            $prior=self::ledger($db);
            if ($prior!==false) {
                if (!self::registered($db)) throw new RuntimeException('INDEX_SCHEMA_MISMATCH');
                return 'VERIFIED';
            }
            if (self::present($db)) throw new RuntimeException('INDEX_UNREGISTERED_SCHEMA');
            if (!$apply) return 'PENDING';
            $db->exec(self::ddl());
            if (!self::verified($db)) throw new RuntimeException('INDEX_SCHEMA_UNVERIFIED');
            $db->prepare('INSERT INTO office_development_migrations (migration_id,checksum) VALUES (?,?)')->execute([self::MIGRATION,hash('sha256',self::ddl())]);
            return 'VERIFIED';
        } finally { $db->query("SELECT RELEASE_LOCK('office_market_index_schema')"); }
    }

    public function ready(): bool
    {
        try { return $this->monitor->ready() && self::registered($this->db); }
        catch (\Throwable) { return false; }
    }
    private function requireAccess(string $actor,string $permission): void
    {
        if (!$this->ready()||!$this->monitor->allows($actor,$permission)) throw new DomainException('Indexactie niet toegestaan of schema niet beschikbaar.');
    }
    private static function text(array $input,string $key,int $max): string
    {
        $value=$input[$key]??null;
        if (!is_string($value)||trim($value)===''||strlen($value)>$max||preg_match('//u',$value)!==1||preg_match('/[\x00-\x1f\x7f]/',$value)) {
            throw new \InvalidArgumentException('Ongeldig of ontbrekend veld: '.$key);
        }
        return trim($value);
    }
    private static function month(string $value): bool { return preg_match('/^(19[0-9]{2}|20[0-9]{2}|21[0-9]{2})-(0[1-9]|1[0-2])$/D',$value)===1; }
    /** Four decimal places without floating-point parsing; positive index level <= 10000.0000. */
    public static function units(string $value): int
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,4})(?:[.,]([0-9]{1,4}))?$/D',$value,$m)) throw new \InvalidArgumentException('Ongeldige indexwaarde.');
        $units=(int)$m[1]*10000+(int)str_pad($m[2]??'',4,'0');
        if ($units<1||$units>100000000) throw new \InvalidArgumentException('Indexwaarde buiten bereik.');
        return $units;
    }
    public static function level(int $units): string { return intdiv($units,10000).','.str_pad((string)($units%10000),4,'0',STR_PAD_LEFT); }
    private static function json(array $data): string { return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }

    public static function normalize(array $input, DateTimeImmutable $now): array
    {
        $component=self::text($input,'component',20);$scope=self::text($input,'scope',20);$kind=self::text($input,'kind',16);
        if (!isset(self::COMPONENTS[$component],self::SCOPES[$scope],self::KINDS[$kind])) throw new \InvalidArgumentException('Ongeldige indexclassificatie.');
        $publisher=self::text($input,'publisher',100);$series=self::text($input,'series',160);
        $basis=self::text($input,'basis',7);$period=self::text($input,'period',7);
        if ((!self::month($basis)&&!preg_match('/^(19|20|21)[0-9]{2}$/D',$basis))||!self::month($period)) throw new \InvalidArgumentException('Gebruik een basisjaar of basismaand en een meetmaand (JJJJ-MM).');
        $sourceDate=self::text($input,'source_date',10);
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$sourceDate,new \DateTimeZone('Europe/Amsterdam'));
        $today=$now->setTimezone(new \DateTimeZone('Europe/Amsterdam'))->format('Y-m-d');
        if (!$date||$date->format('Y-m-d')!==$sourceDate||$sourceDate>$today
            ||($kind==='measurement'&&$period>substr($today,0,7))) throw new \InvalidArgumentException('Ongeldige bron- of meetdatum.');
        $url=self::text($input,'source_url',2048);$parts=parse_url($url);
        if (!is_array($parts)||($parts['scheme']??'')!=='https'||!in_array($parts['host']??'',self::HOSTS,true)
            ||isset($parts['user'])||isset($parts['pass'])||isset($parts['port'])||empty($parts['path'])||preg_match('/[\x00-\x20\x7f\\\\]/',$url)) throw new \InvalidArgumentException('Kies een toegestane HTTPS-bron.');
        $note=self::text($input,'evidence_note',1000);
        $units=self::units(self::text($input,'value',16));
        $seriesHash=hash('sha256',self::json([$component,$scope,$publisher,$series,$basis]));
        $row=['series_sha256'=>$seriesHash,'component'=>$component,'scope_code'=>$scope,'publisher'=>$publisher,'series_code'=>$series,'basis_period'=>$basis,'period_code'=>$period,'value_units'=>$units,'kind'=>$kind,'source_url'=>$url,'source_date'=>$sourceDate,'evidence_note'=>$note];
        $row['content_sha256']=hash('sha256',self::json($row));
        return $row;
    }

    private function lock(callable $work): mixed
    {
        if ($this->db->inTransaction()) throw new RuntimeException('INDEX_OUTER_TRANSACTION');
        if ((int)$this->db->query("SELECT GET_LOCK('office_market_index_write',0)")->fetchColumn()!==1) throw new DomainException('Indexregister wordt bijgewerkt. Probeer opnieuw.');
        try {
            $this->db->beginTransaction();
            try {$result=$work();$this->db->commit();return $result;}
            catch (\Throwable $e) {if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        } finally {$this->db->query("SELECT RELEASE_LOCK('office_market_index_write')");}
    }

    public function create(string $actor,array $input,DateTimeImmutable $now): int
    {
        $this->requireAccess($actor,'index_create');$row=self::normalize($input,$now);
        return $this->lock(function()use($actor,$row,$now):int{
            $this->requireAccess($actor,'index_create');
            $q=$this->db->prepare('SELECT id FROM office_market_index_revisions WHERE content_sha256=?');$q->execute([$row['content_sha256']]);$existing=$q->fetchColumn();
            if($existing!==false)return (int)$existing;
            $q=$this->db->prepare('INSERT INTO office_market_index_revisions
                (series_sha256,component,scope_code,publisher,series_code,basis_period,period_code,value_units,kind,source_url,source_date,evidence_note,content_sha256,author_id,created_at,status)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([...array_values($row),$actor,$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'pending']);
            return (int)$this->db->lastInsertId();
        });
    }

    public function review(string $actor,int $id,string $hash,string $decision,string $reason): void
    {
        $this->requireAccess($actor,'index_review');
        if ($id<1||!preg_match('/^[a-f0-9]{64}$/D',$hash)||!in_array($decision,['approved','rejected'],true)) throw new \InvalidArgumentException('Ongeldige indexbeoordeling.');
        $reason=self::text(['reason'=>$reason],'reason',1000);
        $this->lock(function()use($actor,$id,$hash,$decision,$reason):void{
            $this->requireAccess($actor,'index_review');
            $q=$this->db->prepare('SELECT r.*, NOT EXISTS (SELECT 1 FROM office_market_index_revisions n WHERE n.series_sha256=r.series_sha256 AND n.period_code=r.period_code AND n.id>r.id) AS current_revision FROM office_market_index_revisions r WHERE r.id=? FOR UPDATE');
            $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if (!$row||$row['status']!=='pending'||(int)$row['current_revision']!==1
                ||(string)$row['author_id']===$actor||!hash_equals($row['content_sha256'],$hash)) throw new DomainException('Indexrevisie is gewijzigd, niet actueel of eigen invoer.');
            $q=$this->db->prepare('UPDATE office_market_index_revisions SET status=?,reviewer_id=?,reviewed_at=?,review_reason=? WHERE id=? AND status=?');
            $q->execute([$decision,$actor,gmdate('Y-m-d H:i:s'),$reason,$id,'pending']);
            if ($q->rowCount()!==1) throw new DomainException('Indexbeoordeling niet opgeslagen.');
        });
    }

    public function history(string $actor,?string $component=null): array
    {
        $this->requireAccess($actor,'read');
        if ($component!==null&&!isset(self::COMPONENTS[$component])) throw new \InvalidArgumentException('Ongeldige kostencomponent.');
        $q=$this->db->prepare('SELECT r.*, NOT EXISTS (SELECT 1 FROM office_market_index_revisions n WHERE n.series_sha256=r.series_sha256 AND n.period_code=r.period_code AND n.id>r.id) AS current_revision FROM office_market_index_revisions r'
            .($component===null?'':' WHERE r.component=?').' ORDER BY r.period_code DESC,r.id DESC LIMIT 200');
        $q->execute($component===null?[]:[$component]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Round each nonnegative cost component once, half up, in integer cents. */
    public static function adjust(int $cents,int $base,int $target): int
    {
        if (PHP_INT_SIZE<8||$cents<0||$cents>10000000000||$base<1||$target<1||$base>100000000||$target>100000000) throw new \InvalidArgumentException('Scenario buiten rekenbereik.');
        return intdiv($cents*$target+intdiv($base,2),$base);
    }
    private function currentIndex(int $id): ?array
    {
        $q=$this->db->prepare("SELECT r.* FROM office_market_index_revisions r WHERE r.id=? AND r.status='approved'
            AND NOT EXISTS (SELECT 1 FROM office_market_index_revisions n WHERE n.series_sha256=r.series_sha256 AND n.period_code=r.period_code AND n.id>r.id)");
        $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);return $row?:null;
    }
    private static function integer(mixed $v): ?int
    {
        if (is_int($v)) return $v>=0?$v:null;
        return is_string($v)&&preg_match('/^(0|[1-9][0-9]{0,15})$/D',$v)?(int)$v:null;
    }

    /** Preview only. Caller chooses explicit source row IDs; never writes any domain record. */
    public function scenario(string $actor,string $scope,string $from,string $to,array $inputs): array
    {
        $this->requireAccess($actor,'read');
        if (!isset(self::SCOPES[$scope])||!self::month($from)||!self::month($to)||$from>$to
            ||count($inputs)!==count(self::COMPONENTS)||array_diff_key(self::COMPONENTS,$inputs)||array_diff_key($inputs,self::COMPONENTS)) throw new \InvalidArgumentException('Vul de vijf kostencomponenten en geldige perioden in.');
        return $this->lock(function()use($actor,$scope,$from,$to,$inputs):array{
            $this->requireAccess($actor,'read');
            $rows=[];$before=0;$after=0;$blocked=false;$forecast=false;
            foreach (self::COMPONENTS as $code=>$label) {
                $entry=$inputs[$code];if(!is_array($entry))throw new \InvalidArgumentException('Ongeldige kostenregel.');
                $cents=self::integer($entry['cents']??null);
                if($cents===null||$cents>10000000000)throw new \InvalidArgumentException('Vul per component hele eurocenten in (ook nul).');
                $before+=$cents;
                $row=['label'=>$label,'base_cents'=>$cents,'adjusted_cents'=>null,'base'=>null,'target'=>null,'reason'=>null];
                if($cents===0){$row['adjusted_cents']=0;$rows[$code]=$row;continue;}
                $a=self::integer($entry['base']??null);$b=self::integer($entry['target']??null);
                $base=$a!==null&&$a>0?$this->currentIndex($a):null;$target=$b!==null&&$b>0?$this->currentIndex($b):null;
                if (!$base||!$target||$base['component']!==$code||$target['component']!==$code
                    ||$base['scope_code']!==$scope||$target['scope_code']!==$scope||$base['period_code']!==$from||$target['period_code']!==$to
                    ||!hash_equals($base['series_sha256'],$target['series_sha256'])||$base['kind']!=='measurement') {
                    $row['reason']='Ontbrekende, verouderde of niet vergelijkbare goedgekeurde index; geen toepassing.';$blocked=true;
                } else {
                    $row['base']=$base;$row['target']=$target;
                    $row['adjusted_cents']=self::adjust($cents,(int)$base['value_units'],(int)$target['value_units']);
                    $after+=$row['adjusted_cents'];
                    if($target['kind']!=='measurement')$forecast=true;
                }
                $rows[$code]=$row;
            }
            return ['scope'=>$scope,'from'=>$from,'to'=>$to,'rows'=>$rows,'before_cents'=>$before,
                'after_cents'=>$blocked?null:$after,'difference_cents'=>$blocked?null:$after-$before,
                'status'=>$blocked?'blocked':($forecast?'forecast_only':'reviewed_measurement_scenario'),
                'application_allowed'=>false];
        });
    }
}
