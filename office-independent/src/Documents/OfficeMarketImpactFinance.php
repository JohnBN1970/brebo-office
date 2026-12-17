<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

use PDO;
use DomainException;
use RuntimeException;

require_once __DIR__.'/OfficeMarketImpact.php';
require_once __DIR__.'/OfficeMarketIndex.php';

/** One finding/record per scenario: recipe costs and their lines are never summed twice. */
final class OfficeMarketImpactFinance
{
    public const MIGRATION='market-impact-finance-20261214-v1';
    private const TABLE='office_market_impact_finance';
    private const COLUMNS=['id','proposal_id','candidate_ref','proposal_sha256','payload','content_sha256','author_id','created_at','status','reviewer_id','reviewed_at','review_reason'];
    private readonly OfficeMarketImpact $impact;
    private readonly OfficeMarketIndex $index;
    public function __construct(private readonly PDO $db){$this->impact=new OfficeMarketImpact($db);$this->index=new OfficeMarketIndex($db);}
    private static function ddl():string{
        return "CREATE TABLE IF NOT EXISTS office_market_impact_finance (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            proposal_id BIGINT UNSIGNED NOT NULL,candidate_ref VARCHAR(8) NOT NULL,
            proposal_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,payload MEDIUMTEXT NOT NULL,
            content_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,author_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL,status VARCHAR(16) NOT NULL,reviewer_id BIGINT UNSIGNED NULL,
            reviewed_at DATETIME NULL,review_reason VARCHAR(1000) NULL,
            UNIQUE KEY market_finance_content (content_sha256),KEY market_finance_history(proposal_id,id),
            CONSTRAINT market_finance_proposal FOREIGN KEY(proposal_id) REFERENCES office_market_impact_proposals(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }
    private static function ledger(PDO $db):mixed{
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$q->execute([self::MIGRATION]);return $q->fetchColumn();
    }
    private static function present(PDO $db):bool{
        return $db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_impact_finance'")->fetchColumn()!==false;
    }
    private static function verified(PDO $db):bool{
        $cols=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_impact_finance' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
        $keys=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_impact_finance' AND INDEX_NAME='market_finance_content' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
        $fks=$db->query("SELECT CONCAT(COLUMN_NAME,':',REFERENCED_TABLE_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_impact_finance' AND REFERENCED_COLUMN_NAME='id' ORDER BY COLUMN_NAME")->fetchAll(PDO::FETCH_COLUMN);
        $engine=$db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_impact_finance'")->fetchColumn();
        return $cols===self::COLUMNS&&$keys===['content_sha256']&&$fks===['proposal_id:office_market_impact_proposals']&&$engine==='InnoDB';
    }
    public static function registered(PDO $db):bool{return hash_equals(hash('sha256',self::ddl()),(string)self::ledger($db))&&self::verified($db);}
    public static function migrate(PDO $db,bool $apply):string{
        if(PHP_SAPI!=='cli'||$db->inTransaction()||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test'],true))throw new RuntimeException('MARKET_FINANCE_TEST_ONLY');
        if(!OfficeMarketImpact::registered($db)||!OfficeMarketIndex::registered($db))throw new RuntimeException('MARKET_FINANCE_DEPENDENCIES');
        if((int)$db->query("SELECT GET_LOCK('office_market_finance_schema',0)")->fetchColumn()!==1)throw new RuntimeException('MARKET_FINANCE_SCHEMA_BUSY');
        try{
            $prior=self::ledger($db);
            if($prior!==false){if(!self::registered($db))throw new RuntimeException('MARKET_FINANCE_SCHEMA_MISMATCH');return 'VERIFIED';}
            if(self::present($db))throw new RuntimeException('MARKET_FINANCE_UNREGISTERED_SCHEMA');
            if(!$apply)return 'PENDING';
            $db->exec(self::ddl());
            if(!self::verified($db))throw new RuntimeException('MARKET_FINANCE_SCHEMA_UNVERIFIED');
            $db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES (?,?)')->execute([self::MIGRATION,hash('sha256',self::ddl())]);
            return 'VERIFIED';
        }finally{$db->query("SELECT RELEASE_LOCK('office_market_finance_schema')");}
    }
    public function ready():bool{try{return $this->impact->ready()&&$this->index->ready()&&self::registered($this->db);}catch(\Throwable){return false;}}
    public function can(string $actor,string $permission):bool{return $this->ready()&&$this->impact->can($actor,$permission);}
    private function access(string $actor,string $permission):void{if(!$this->can($actor,$permission))throw new DomainException('Financieel impactrecht ontbreekt.');}
    private static function json(array $data):string{return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
    private static function integer(mixed $v):?int{
        if(is_int($v))return $v>=0?$v:null;
        return is_string($v)&&preg_match('/^(0|[1-9][0-9]{0,15})$/D',$v)?(int)$v:null;
    }
    private static function note(mixed $v):string{
        if(!is_string($v)||trim($v)===''||strlen($v)>1000||preg_match('//u',$v)!==1||preg_match('/[\x00-\x1f\x7f]/',$v))throw new \InvalidArgumentException('Geef de grondslag en toepasselijkheid aan.');
        return trim($v);
    }
    public static function amounts(array $item,array $raw):array{
        $baseline=$item['baseline_cents']??null;
        if(!is_int($baseline)||$baseline<=0)throw new DomainException('Geen positieve gecontroleerde financiële grondslag; geen berekening.');
        if(count($raw)!==5||array_diff_key(OfficeMarketIndex::COMPONENTS,$raw)||array_diff_key($raw,OfficeMarketIndex::COMPONENTS))throw new \InvalidArgumentException('Vul de vijf componenten in.');
        $canonical=$item['component_cents']??null;$calc=in_array($item['kind'],['line','recipe'],true);
        if($calc&&!is_array($canonical))throw new DomainException('Canonieke kostensplitsing ontbreekt.');
        $result=[];
        foreach(OfficeMarketIndex::COMPONENTS as $code=>$label){
            $value=$raw[$code];if(!is_array($value))throw new \InvalidArgumentException('Ongeldige component.');
            $cents=$calc?($canonical[$code]??null):self::integer($value['cents']??null);
            if(!is_int($cents)||$cents<0||$cents>10000000000)throw new \InvalidArgumentException('Bedrag ontbreekt of buiten rekenbereik.');
            $base=self::integer($value['base']??null);$target=self::integer($value['target']??null);
            $result[$code]=['cents'=>$cents,'base'=>$cents>0?$base:null,'target'=>$cents>0?$target:null];
        }
        if(array_sum(array_column($result,'cents'))!==$baseline)throw new DomainException('De vijf kostencomponenten sluiten niet aan op het geregistreerde bedrag.');
        return $result;
    }
    private static function finding(array $proposal,string $ref):array{
        if(!preg_match('/^r(?:[1-9]|[12][0-9]|30)$/D',$ref))throw new \InvalidArgumentException('Ongeldige referentie.');
        foreach($proposal['data']['result']['findings'] as $finding){
            if($finding['ref']===$ref)return $proposal['data']['context']['mapping'][$ref];
        }
        throw new DomainException('Geen bevinding voor dit record.');
    }
    private function lock(callable $work):mixed{
        if((int)$this->db->query("SELECT GET_LOCK('office_market_monitor_import',0)")->fetchColumn()!==1)throw new DomainException('Bron of impactregister wordt bijgewerkt.');
        try{
            // The index service acquires this same session lock recursively. Keep it
            // until the capture/review finishes so a competing index revision cannot
            // slip between its calculation and the evidence write.
            if((int)$this->db->query("SELECT GET_LOCK('office_market_index_write',0)")->fetchColumn()!==1)
                throw new DomainException('Indexregister wordt bijgewerkt.');
            try{return $work();}finally{$this->db->query("SELECT RELEASE_LOCK('office_market_index_write')");}
        }finally{$this->db->query("SELECT RELEASE_LOCK('office_market_monitor_import')");}
    }
    public function prepare(string $actor,int $proposalId,string $expected,string $ref,string $scope,string $from,string $to,array $raw,string $basis):array{
        $this->access($actor,'impact_finance_create');
        $proposal=$this->impact->read($actor,$proposalId);
        if(!$proposal['current']||$proposal['status']!=='approved'||!hash_equals($proposal['content_sha256'],$expected))throw new DomainException('Actueel onafhankelijk beoordeeld impactvoorstel vereist.');
        if($proposal['scope_kind']==='maintenance'&&!in_array($scope,['maintenance','renovation'],true))throw new DomainException('Onderhoud of renovatie vereist; geen nieuwbouwindex.');
        $item=self::finding($proposal,$ref);$inputs=self::amounts($item,$raw);
        $basis=self::note($basis);
        $scenario=$this->index->scenario($actor,$scope,$from,$to,$inputs);
        return ['proposal_id'=>$proposalId,'proposal_sha256'=>$proposal['content_sha256'],'source_sha256'=>$proposal['source_sha256'],
            'context_sha256'=>$proposal['context_sha256'],'candidate_ref'=>$ref,'item'=>$item,'basis_note'=>$basis,'inputs'=>$inputs,'scenario'=>$scenario];
    }
    public function preview(string $actor,int $proposalId,string $expected,string $ref,string $scope,string $from,string $to,array $raw,string $basis):array{
        return $this->lock(fn()=>$this->prepare($actor,$proposalId,$expected,$ref,$scope,$from,$to,$raw,$basis));
    }
    public function capture(string $actor,int $proposalId,string $expected,string $ref,string $scope,string $from,string $to,array $raw,string $basis,string $previewHash):int{
        return $this->lock(function()use($actor,$proposalId,$expected,$ref,$scope,$from,$to,$raw,$basis,$previewHash):int{
            $data=$this->prepare($actor,$proposalId,$expected,$ref,$scope,$from,$to,$raw,$basis);
            if($data['scenario']['status']==='blocked')throw new DomainException('Ontbrekend indexbewijs blokkeert vastlegging.');
            $json=self::json($data);$hash=hash('sha256',$json);
            if(!hash_equals($hash,$previewHash)||strlen($json)>150000)throw new DomainException('Grondslag of indexbewijs is gewijzigd; reken opnieuw.');
            $q=$this->db->prepare('SELECT id FROM office_market_impact_finance WHERE content_sha256=?');$q->execute([$hash]);$id=$q->fetchColumn();
            if($id!==false)return (int)$id;
            $q=$this->db->prepare('INSERT INTO office_market_impact_finance(proposal_id,candidate_ref,proposal_sha256,payload,content_sha256,author_id,created_at,status) VALUES (?,?,?,?,?,?,?,?)');
            $q->execute([$proposalId,$ref,$expected,$json,$hash,$actor,gmdate('Y-m-d H:i:s'),'pending']);return (int)$this->db->lastInsertId();
        });
    }
    public static function previewHash(array $data):string{return hash('sha256',self::json($data));}
    public function history(string $actor,int $proposal):array{
        $this->access($actor,'read');$this->impact->read($actor,$proposal);
        $q=$this->db->prepare('SELECT id,candidate_ref,status,created_at,author_id FROM office_market_impact_finance WHERE proposal_id=? ORDER BY id DESC LIMIT 50');
        $q->execute([$proposal]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public function read(string $actor,int $id,int $proposalId):array{
        $this->access($actor,'read');
        $proposal=$this->impact->read($actor,$proposalId);
        $q=$this->db->prepare('SELECT * FROM office_market_impact_finance WHERE id=? AND proposal_id=?');$q->execute([$id,$proposalId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||!hash_equals($row['content_sha256'],hash('sha256',$row['payload'])))throw new DomainException('Financieel voorstel ontbreekt.');
        $data=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        if(!is_array($data)||($data['proposal_id']??null)!==$proposalId||($data['proposal_sha256']??null)!==$row['proposal_sha256'])throw new DomainException('Ongeldig financieel bewijs.');
        $current=$proposal['current']&&$proposal['status']==='approved'&&hash_equals($proposal['content_sha256'],$row['proposal_sha256']);
        if($current){
            $s=$data['scenario'];$new=$this->index->scenario($actor,$s['scope'],$s['from'],$s['to'],$data['inputs']);
            $current=hash_equals(hash('sha256',self::json($s)),hash('sha256',self::json($new)));
        }
        $row['current']=$current;$row['data']=$data;unset($row['payload']);return $row;
    }
    /** Controlled processing only into a NEW native maintenance alternative. The base plan and issued snapshots are not edited. */
    private function maintenanceAlternative(string $actor,int $id,int $proposalId,string $expected):array{
        $this->access($actor,'impact_finance_apply');$row=$this->read($actor,$id,$proposalId);
        if(!$row['current']||$row['status']!=='approved'||!hash_equals($row['content_sha256'],$expected))
            throw new DomainException('Actueel financieel akkoord vereist.');
        $data=$row['data'];$s=$data['scenario'];$item=$data['item'];
        $proposal=$this->impact->read($actor,$proposalId);
        if($proposal['scope_kind']!=='maintenance'||$item['kind']!=='measure'||$s['status']!=='reviewed_measurement_scenario')
            throw new DomainException('Alleen een gemeten, goedgekeurd maatregelscenario kan naar een nieuw MJOP-alternatief.');
        require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceRepository.php';
        $building=(int)$proposal['scope_id'];$repo=new \Brebo\Office\Maintenance\OfficeMaintenanceRepository($this->db);
        $state=$repo->load((int)$actor,$building);$d=$state['dossier'];
        if(!hash_equals($proposal['data']['context']['revision'],OfficeMarketImpactContext::hash(['revision'=>$state['revision'],'dossier'=>$d])))
            throw new DomainException('Onderhoudsdossier is gewijzigd.');
        $year=(string)$d['settings']['price_year'];
        if(substr($s['from'],0,4)!==$year||substr($s['to'],0,4)!==$year)
            throw new DomainException('Beide perioden moeten binnen het prijspeiljaar van het MJOP liggen; anders kan indexering dubbelen.');
        $measures=array_column($d['measures'],null,'id');$measure=$measures[$item['record_id']]??null;
        $before=$s['before_cents'];$after=$s['after_cents'];
        if(!$measure||$measure['unit_cost_cents']!==$before||!is_int($after)||$after<=0||$before===$after)
            throw new DomainException('Maatregelgrondslag ontbreekt of er is geen prijsverschil.');
        $factor=intdiv($after*10000+intdiv($before,2),$before);
        // Existing planner stores basis points, not arbitrary money overrides.
        // Block if the reviewed unit cost cannot be represented to the cent.
        if($factor<1||$factor>100000||intdiv($before*$factor+5000,10000)!==$after)
            throw new DomainException('Indexscenario past niet exact in de native kostenfactor; gebruik de onderhoudswerkbank voor een nieuwe prijsgrondslag.');
        foreach($d['cost_factors']??[] as $f){
            if($f['enabled']&&($f['scope']==='plan'||($f['scope']==='measure'&&$f['target_id']===$measure['id'])||($f['scope']==='scenario'&&$f['target_id']==='basis')))
                throw new DomainException('Bestaande kostenfactoren vereisen eerst inhoudelijke beoordeling om dubbeltelling te vermijden.');
        }
        $scenarios=array_column($d['scenarios'],null,'id');$alternative=$scenarios['basis']??null;
        if(!$alternative)throw new DomainException('Basisscenario ontbreekt.');
        $altId='market-'.$id.'-'.substr($expected,0,12);
        if(isset($scenarios[$altId]))throw new DomainException('Dit scenario is al overgedragen.');
        $found=false;
        foreach($alternative['measure_overrides'] as &$override){
            if($override['measure_id']!==$measure['id'])continue;
            if(!$override['enabled']||$override['cost_factor_bps']!==10000)
                throw new DomainException('De basismaatregel heeft al een afwijkende kostenfactor of is uitgesloten.');
            $override['cost_factor_bps']=$factor;$found=true;
        }
        unset($override);
        if(!$found)$alternative['measure_overrides'][]=['measure_id'=>$measure['id'],'year'=>null,'enabled'=>true,'cost_factor_bps'=>$factor];
        $alternative['id']=$altId;$alternative['name']='Marktscenario #'.$id;
        $alternative['description']='Beoordeeld marktvoorstel '.$proposalId.'; financieel bewijs '.$id.' SHA-256 '.$expected
            .'; bron '.$data['source_sha256'].'; '. $s['from'].' tot '.$s['to'].'; prijspeil '.$year
            .'; maatregel '.$measure['id'].'; goedgekeurde eenheidsprijs '.$before.' → '.$after.' eurocent. '.$data['basis_note'];
        $candidate=$d;$candidate['scenarios'][]=$alternative;
        $candidate=\Brebo\Office\Maintenance\OfficeMaintenanceInput::validate($candidate);
        $old=\Brebo\Office\Maintenance\OfficeMaintenancePlan::build($d,'basis');
        $new=\Brebo\Office\Maintenance\OfficeMaintenancePlan::build($candidate,$altId);
        if(count($old['occurrences'])!==count($new['occurrences']))throw new DomainException('Uitvoeringsplanning zou wijzigen.');
        $matched=0;
        foreach($old['occurrences'] as $i=>$o){
            $n=$new['occurrences'][$i];
            if($o['measure_id']!==$n['measure_id']||$o['year']!==$n['year'])throw new DomainException('Uitvoeringsplanning zou wijzigen.');
            if($o['measure_id']!==$measure['id']){
                if($o['total_cents']!==$n['total_cents']||$o['base_ex_vat_cents']!==$n['base_ex_vat_cents'])
                    throw new DomainException('Een andere maatregel zou financieel wijzigen.');
            }else{
                ++$matched;
                if((int)round($measure['quantity']*$after,0,PHP_ROUND_HALF_UP)!==$n['base_ex_vat_cents'])
                    throw new DomainException('Native kostenfactor rondt de geraamde hoeveelheid anders af; geen automatische verwerking.');
            }
        }
        if($matched===0)throw new DomainException('De maatregel valt buiten de planperiode; geen effect in het huidige MJOP.');
        $preview=['id'=>$id,'proposal_id'=>$proposalId,'financial_sha256'=>$expected,'building_id'=>$building,'revision'=>$state['revision'],
            'scenario_id'=>$altId,'measure_id'=>$measure['id'],'factor_bps'=>$factor,'unit_before_cents'=>$before,'unit_after_cents'=>$after,
            'old_summary'=>$old['summary'],'new_summary'=>$new['summary'],'dossier_sha256'=>OfficeMarketImpactContext::hash($candidate)];
        return ['preview'=>$preview,'dossier'=>$candidate,'repository'=>$repo];
    }
    public function previewMaintenance(string $actor,int $id,int $proposalId,string $expected):array{
        return $this->lock(fn()=>$this->maintenanceAlternative($actor,$id,$proposalId,$expected)['preview']);
    }
    public function applyMaintenance(string $actor,int $id,int $proposalId,string $expected,string $previewHash):array{
        return $this->lock(function()use($actor,$id,$proposalId,$expected,$previewHash):array{
            $result=$this->maintenanceAlternative($actor,$id,$proposalId,$expected);$preview=$result['preview'];
            if(!hash_equals(self::previewHash($preview),$previewHash))throw new DomainException('Native scenario is gewijzigd; bekijk de voorvertoning opnieuw.');
            // The domain service independently rechecks building manage ACL and expected revision under row lock,
            // validates all plans and references, saves one revision and writes the native history.
            $revision=$result['repository']->save((int)$actor,$preview['building_id'],$result['dossier'],$preview['revision'],'save_scenario');
            return ['building_id'=>$preview['building_id'],'scenario_id'=>$preview['scenario_id'],'revision'=>$revision];
        });
    }
    public function review(string $actor,int $id,int $proposalId,string $expected,string $decision,string $reason):void{
        $this->access($actor,'impact_finance_review');
        if(!in_array($decision,['approved','rejected'],true)||!preg_match('/^[a-f0-9]{64}$/D',$expected))throw new \InvalidArgumentException('Ongeldige financiële beoordeling.');
        $reason=self::note($reason);
        $this->lock(function()use($actor,$id,$proposalId,$expected,$decision,$reason):void{
            $this->access($actor,'impact_finance_review');$row=$this->read($actor,$id,$proposalId);
            if(!$row['current']||$row['status']!=='pending'||(string)$row['author_id']===$actor||!hash_equals($row['content_sha256'],$expected))
                throw new DomainException('Financieel voorstel verouderd, eigen invoer of al beoordeeld.');
            $q=$this->db->prepare('UPDATE office_market_impact_finance SET status=?,reviewer_id=?,reviewed_at=?,review_reason=? WHERE id=? AND status=? AND content_sha256=?');
            $q->execute([$decision,$actor,gmdate('Y-m-d H:i:s'),$reason,$id,'pending',$expected]);
            if($q->rowCount()!==1)throw new DomainException('Beoordeling is gewijzigd.');
        });
    }
}
