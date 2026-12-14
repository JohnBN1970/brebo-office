<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

use Closure;
use DomainException;
use PDO;
use RuntimeException;

require_once __DIR__.'/OfficeMarketReview.php';
require_once __DIR__.'/OfficeMarketImpactContext.php';

/** Source- and dossier-bound proposals only. No write operation on domain records. */
final class OfficeMarketImpact
{
    public const MIGRATION='market-impact-proposals-20261214-v1';
    private const TABLE='office_market_impact_proposals';
    private const COLUMNS=['id','publication_id','assessment_id','scope_kind','scope_id','page_offset','source_sha256','context_sha256',
        'payload','content_sha256','author_id','created_at','status','reviewer_id','reviewed_at','review_reason'];
    private readonly OfficeMarketMonitor $monitor;
    private readonly OfficeMarketReview $review;
    private readonly OfficeMarketImpactContext $contexts;
    public function __construct(private readonly PDO $db,private readonly ?Closure $transport=null){
        $this->monitor=new OfficeMarketMonitor($db);$this->review=new OfficeMarketReview($db);$this->contexts=new OfficeMarketImpactContext($db);
    }
    private static function ddl():string{
        return "CREATE TABLE IF NOT EXISTS office_market_impact_proposals (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            publication_id BIGINT UNSIGNED NOT NULL,assessment_id BIGINT UNSIGNED NOT NULL,
            scope_kind VARCHAR(20) NOT NULL,scope_id BIGINT UNSIGNED NOT NULL,page_offset INT UNSIGNED NOT NULL,
            source_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,context_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
            payload MEDIUMTEXT NOT NULL,content_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
            author_id BIGINT UNSIGNED NOT NULL,created_at DATETIME NOT NULL,status VARCHAR(16) NOT NULL,
            reviewer_id BIGINT UNSIGNED NULL,reviewed_at DATETIME NULL,review_reason VARCHAR(1000) NULL,
            UNIQUE KEY market_impact_request (author_id,source_sha256,context_sha256),
            KEY market_impact_scope (scope_kind,scope_id,id),
            CONSTRAINT market_impact_publication FOREIGN KEY(publication_id) REFERENCES office_market_publications(id),
            CONSTRAINT market_impact_assessment FOREIGN KEY(assessment_id) REFERENCES office_market_assessments(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }
    private static function ledger(PDO $db):mixed{
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$q->execute([self::MIGRATION]);return $q->fetchColumn();
    }
    private static function present(PDO $db):bool{
        return $db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_impact_proposals'")->fetchColumn()!==false;
    }
    private static function verified(PDO $db):bool{
        $cols=$db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_impact_proposals' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
        $keys=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_impact_proposals' AND INDEX_NAME='market_impact_request' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
        $fks=$db->query("SELECT CONCAT(COLUMN_NAME,':',REFERENCED_TABLE_NAME) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_impact_proposals' AND REFERENCED_COLUMN_NAME='id' ORDER BY COLUMN_NAME")->fetchAll(PDO::FETCH_COLUMN);
        $engine=$db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_impact_proposals'")->fetchColumn();
        return $cols===self::COLUMNS&&$keys===['author_id','source_sha256','context_sha256']
            &&$fks===['assessment_id:office_market_assessments','publication_id:office_market_publications']&&$engine==='InnoDB';
    }
    public static function registered(PDO $db):bool{return hash_equals(hash('sha256',self::ddl()),(string)self::ledger($db))&&self::verified($db);}
    public static function migrate(PDO $db,bool $apply):string{
        if(PHP_SAPI!=='cli'||$db->inTransaction()||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test'],true))throw new RuntimeException('MARKET_IMPACT_TEST_ONLY');
        if(!OfficeMarketReview::registered($db))throw new RuntimeException('MARKET_REVIEW_SCHEMA_REQUIRED');
        if((int)$db->query("SELECT GET_LOCK('office_market_impact_schema',0)")->fetchColumn()!==1)throw new RuntimeException('MARKET_IMPACT_SCHEMA_BUSY');
        try{
            $prior=self::ledger($db);
            if($prior!==false){if(!self::registered($db))throw new RuntimeException('MARKET_IMPACT_SCHEMA_MISMATCH');return 'VERIFIED';}
            if(self::present($db))throw new RuntimeException('MARKET_IMPACT_UNREGISTERED_SCHEMA');
            if(!$apply)return 'PENDING';
            $db->exec(self::ddl());
            if(!self::verified($db))throw new RuntimeException('MARKET_IMPACT_SCHEMA_UNVERIFIED');
            $db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES (?,?)')->execute([self::MIGRATION,hash('sha256',self::ddl())]);
            return 'VERIFIED';
        }finally{$db->query("SELECT RELEASE_LOCK('office_market_impact_schema')");}
    }
    public function ready():bool{
        try{return $this->review->ready()&&self::registered($this->db);}catch(\Throwable){return false;}
    }
    public function can(string $actor,string $permission):bool{return $this->ready()&&$this->monitor->allows($actor,$permission);}
    public function canRequest(string $actor):bool{
        return $this->can($actor,'impact_create')&&getenv('OFFICE_TEST_AI_PROPOSALS_ENABLED')==='enabled'
            &&getenv('OFFICE_TEST_AI_MARKET_IMPACT_ENABLED')==='enabled'&&getenv('OFFICE_TEST_AI_MARKET_IMPACT_PRIVACY_VERIFIED')==='enabled';
    }
    private function access(string $actor,string $permission):void{
        if(!$this->can($actor,$permission))throw new DomainException('Impactrecht ontbreekt.');
    }
    private static function json(array $data):string{return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
    private static function hash(array $data):string{return hash('sha256',self::json($data));}
    private function source(string $actor,int $id):array{
        $source=$this->monitor->publication($actor,$id);
        $history=$source?$this->review->history($actor,$id):[];$a=$history[0]??null;
        if(!$source||!$a||$a['status']!=='approved'||!hash_equals($source['content_sha256'],$a['source_sha256']))
            throw new DomainException('Actuele bronnotitie niet onafhankelijk beoordeeld.');
        $projection=['title'=>$source['title'],'classification'=>$a['classification'],'summary'=>$a['summary'],'consequence'=>$a['consequence']];
        $local=['publication_id'=>$id,'assessment_id'=>(int)$a['id'],'publication_sha256'=>$source['content_sha256'],
            'assessment_sha256'=>$a['content_sha256'],'url'=>$source['url'],'projection'=>$projection];
        $local['source_sha256']=self::hash($local);return $local;
    }
    private function snapshot(string $actor,int $publication,string $kind,int $scope,int $offset):array{
        return ['source'=>$this->source($actor,$publication),'context'=>$this->contexts->load($actor,$kind,$scope,$offset)];
    }
    private static function signature(array $s,string $actor,string $session,string $secret,int $expires):string{
        if(strlen($secret)<32||$session==='')throw new RuntimeException('MARKET_PREVIEW_SECRET_UNAVAILABLE');
        return hash_hmac('sha256',self::json(['market-impact-preview-v1',$actor,$session,$expires,$s['source']['source_sha256'],
            $s['context']['local']['context_sha256']]),$secret);
    }
    public function preview(string $actor,int $publication,string $kind,int $scope,int $offset,string $session,string $secret):array{
        if(!$this->canRequest($actor))throw new DomainException('AI-impact is nog niet beschikbaar.');
        $s=$this->snapshot($actor,$publication,$kind,$scope,$offset);$expiry=time()+600;
        $s['ticket']=$expiry.'.'.self::signature($s,$actor,$session,$secret,$expiry);return $s;
    }
    private static function checkTicket(array $s,string $actor,string $session,string $secret,string $ticket):void{
        if(!preg_match('/^([0-9]{10})\.([a-f0-9]{64})$/D',$ticket,$m)||(int)$m[1]<time()||(int)$m[1]>time()+600
            ||!hash_equals(self::signature($s,$actor,$session,$secret,(int)$m[1]),$m[2]))
            throw new DomainException('Voorvertoning gewijzigd of verlopen; bekijk opnieuw.');
    }
    private static function shortText(mixed $v,int $max):string{
        if(!is_string($v)||trim($v)===''||strlen($v)>$max||preg_match('//u',$v)!==1||preg_match('/[\x00-\x1f\x7f]/',$v))
            throw new \InvalidArgumentException('Ongeldige impacttekst.');
        return $v;
    }
    public static function result(array $response,array $payload):array{
        if(($response['humanReviewRequired']??null)!==true||($response['suggestedTools']??null)!==[]
            ||($response['source']['source_sha256']??null)!==$payload['source_sha256']
            ||($response['source']['context_sha256']??null)!==$payload['context_sha256'])throw new RuntimeException('MARKET_IMPACT_SOURCE_MISMATCH');
        $result=$response['marketImpact']??null;
        if(!is_array($result)||count($result)!==3||($result['human_review_required']??null)!==true
            ||!is_array($result['findings']??null)||!array_is_list($result['findings'])||count($result['findings'])>5)
            throw new RuntimeException('MARKET_IMPACT_OUTPUT_INVALID');
        $allowed=array_column($payload['candidates'],'ref');$seen=[];$out=[];
        foreach($result['findings'] as $finding){
            $ref=$finding['ref']??null;
            if(!is_array($finding)||count($finding)!==8||!is_string($ref)||!in_array($ref,$allowed,true)||isset($seen[$ref])
                ||!in_array($finding['relevance']??null,['possible','uncertain','no_effect_identified'],true)
                ||!in_array($finding['financial_direction']??null,['increase_possible','decrease_possible','unknown','no_effect_identified'],true))
                throw new RuntimeException('MARKET_IMPACT_OUTPUT_INVALID');
            $seen[$ref]=true;
            $entry=['ref'=>$ref,'relevance'=>$finding['relevance'],'financial_direction'=>$finding['financial_direction']];
            foreach(['quality'=>180,'lifespan'=>180,'execution'=>180,'reason'=>250,'next_check'=>250] as $key=>$limit)$entry[$key]=self::shortText($finding[$key]??null,$limit);
            $out[]=$entry;
        }
        return ['human_review_required'=>true,'limitations'=>self::shortText($result['limitations']??null,350),'findings'=>$out];
    }
    private function lock(string $name,callable $work):mixed{
        $q=$this->db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$name]);
        if((int)$q->fetchColumn()!==1)throw new DomainException('Impactactie wordt al uitgevoerd.');
        try{return $work();}finally{$q=$this->db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$name]);}
    }
    public function request(string $actor,int $publication,string $kind,int $scope,int $offset,string $session,string $secret,string $ticket,bool $consent):int{
        if(!$consent||!$this->canRequest($actor))throw new DomainException('Expliciete toestemming en AI-impactrecht vereist.');
        $s=$this->snapshot($actor,$publication,$kind,$scope,$offset);self::checkTicket($s,$actor,$session,$secret,$ticket);
        $source=$s['source'];$local=$s['context']['local'];
        $key='market_impact_'.substr(self::hash([$actor,$source['source_sha256'],$local['context_sha256']]),0,45);
        return $this->lock($key,function()use($actor,$publication,$kind,$scope,$offset,$source,$local,$s,$session,$secret,$ticket):int{
            if(!$this->canRequest($actor))throw new DomainException('MARKET_IMPACT_DENIED');
            $current=$this->snapshot($actor,$publication,$kind,$scope,$offset);self::checkTicket($current,$actor,$session,$secret,$ticket);
            $q=$this->db->prepare('SELECT id FROM office_market_impact_proposals WHERE author_id=? AND source_sha256=? AND context_sha256=?');
            $q->execute([$actor,$source['source_sha256'],$local['context_sha256']]);$existing=$q->fetchColumn();
            if($existing!==false)return (int)$existing;
            $payload=['kind'=>'market_impact','context_share_confirmed'=>true,'source_sha256'=>$source['source_sha256'],
                'context_sha256'=>$local['context_sha256'],'source'=>$source['projection'],'context_kind'=>$kind,'candidates'=>$s['context']['candidates']];
            if($this->transport!==null)$response=($this->transport)($payload);
            else{require_once __DIR__.'/OfficeAiProposalClient.php';$response=OfficeAiProposalClient::proposeMarketImpact($payload);}
            if(!is_array($response))throw new RuntimeException('MARKET_IMPACT_OUTPUT_INVALID');
            $result=self::result($response,$payload);
            return $this->lock('office_market_monitor_import',function()use($actor,$publication,$kind,$scope,$offset,$source,$local,$result,$payload):int{
                if(!$this->canRequest($actor))throw new DomainException('MARKET_IMPACT_DENIED');
                $again=$this->snapshot($actor,$publication,$kind,$scope,$offset);
                if(!hash_equals($source['source_sha256'],$again['source']['source_sha256'])
                    ||!hash_equals($local['context_sha256'],$again['context']['local']['context_sha256']))
                    throw new DomainException('Bron of dossier gewijzigd; voorstel niet opgeslagen.');
                $data=['source'=>$source,'context'=>$local,'projection'=>$payload['candidates'],'result'=>$result];
                $json=self::json($data);$hash=hash('sha256',$json);
                if(strlen($json)>100000)throw new RuntimeException('MARKET_IMPACT_TOO_LARGE');
                $q=$this->db->prepare('INSERT INTO office_market_impact_proposals(publication_id,assessment_id,scope_kind,scope_id,page_offset,source_sha256,context_sha256,payload,content_sha256,author_id,created_at,status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
                $q->execute([$publication,$source['assessment_id'],$kind,$scope,$offset,$source['source_sha256'],$local['context_sha256'],$json,$hash,$actor,gmdate('Y-m-d H:i:s'),'pending']);
                return (int)$this->db->lastInsertId();
            });
        });
    }
    public function read(string $actor,int $id):array{
        $this->access($actor,'read');
        $q=$this->db->prepare('SELECT * FROM office_market_impact_proposals WHERE id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||!hash_equals($row['content_sha256'],hash('sha256',$row['payload'])))throw new DomainException('Impactvoorstel niet beschikbaar.');
        $context=$this->contexts->load($actor,$row['scope_kind'],(int)$row['scope_id'],(int)$row['page_offset']);
        $data=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        if(!is_array($data)||($data['context']['context_sha256']??null)!==$row['context_sha256']
            ||($data['source']['source_sha256']??null)!==$row['source_sha256'])throw new DomainException('Impactbewijs ongeldig.');
        try{$source=$this->source($actor,(int)$row['publication_id']);$current=hash_equals($row['source_sha256'],$source['source_sha256']);}
        catch(DomainException){$current=false;}
        $row['current']=$current&&hash_equals($row['context_sha256'],$context['local']['context_sha256']);
        $row['data']=$data;unset($row['payload']);return $row;
    }
    public function history(string $actor,int $publication,string $kind,int $scope,int $offset):array{
        $this->access($actor,'read');$this->contexts->load($actor,$kind,$scope,$offset);
        $q=$this->db->prepare('SELECT id,created_at,status,author_id FROM office_market_impact_proposals WHERE publication_id=? AND scope_kind=? AND scope_id=? AND page_offset=? ORDER BY id DESC LIMIT 30');
        $q->execute([$publication,$kind,$scope,$offset]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public function review(string $actor,int $id,string $expected,string $decision,string $reason):void{
        $this->access($actor,'impact_review');
        if($id<1||!preg_match('/^[a-f0-9]{64}$/D',$expected)||!in_array($decision,['approved','rejected'],true))throw new \InvalidArgumentException('Ongeldige impactbeoordeling.');
        $reason=self::shortText($reason,1000);
        $this->lock('office_market_monitor_import',function()use($actor,$id,$expected,$decision,$reason):void{
            $this->access($actor,'impact_review');$row=$this->read($actor,$id);
            if(!$row['current']||$row['status']!=='pending'||(string)$row['author_id']===$actor||!hash_equals($row['content_sha256'],$expected))
                throw new DomainException('Voorstel verouderd, eigen invoer of al beoordeeld.');
            $q=$this->db->prepare('UPDATE office_market_impact_proposals SET status=?,reviewer_id=?,reviewed_at=?,review_reason=? WHERE id=? AND status=? AND content_sha256=?');
            $q->execute([$decision,$actor,gmdate('Y-m-d H:i:s'),$reason,$id,'pending',$expected]);
            if($q->rowCount()!==1)throw new DomainException('Impactbeoordeling gewijzigd.');
        });
    }
}
