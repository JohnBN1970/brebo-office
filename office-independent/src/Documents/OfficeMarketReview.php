<?php
declare(strict_types=1);
namespace Brebo\Office\Documents;

use DateTimeImmutable;
use DomainException;
use PDO;
use RuntimeException;

require_once __DIR__.'/OfficeMarketMonitor.php';

/** Source-bound human review and immutable weekly evidence snapshots. No business mutations. */
final class OfficeMarketReview
{
    public const MIGRATION='market-review-snapshots-20261214-v1';
    public const CLASSES=[
        'proposal'=>'Voorstel / consultatie','definitive_rule'=>'Definitieve regel (inwerkingtreding apart toetsen)',
        'measurement'=>'Meting / waarneming','forecast'=>'Prognose / verwachting',
        'technical'=>'Technische ontwikkeling','information'=>'Overige informatie','uncertain'=>'Nog onvoldoende onderbouwd',
    ];
    private const TABLES=[
        'office_market_assessments'=>['id','publication_id','source_sha256','classification','official_url','summary','consequence','action_text','content_sha256','author_id','created_at','status','reviewer_id','reviewed_at','review_reason'],
        'office_market_week_snapshots'=>['id','week_end','payload','content_sha256','author_id','created_at'],
    ];
    private readonly OfficeMarketMonitor $monitor;
    public function __construct(private readonly PDO $db){$this->monitor=new OfficeMarketMonitor($db);}
    private static function statements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS office_market_assessments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                publication_id BIGINT UNSIGNED NOT NULL, source_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
                classification VARCHAR(24) NOT NULL, official_url VARCHAR(1000) NULL,
                summary VARCHAR(2000) NOT NULL, consequence VARCHAR(2000) NOT NULL, action_text VARCHAR(1000) NOT NULL,
                content_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
                author_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL, status VARCHAR(16) NOT NULL,
                reviewer_id BIGINT UNSIGNED NULL, reviewed_at DATETIME NULL, review_reason VARCHAR(1000) NULL,
                UNIQUE KEY market_assessment_content (content_sha256), KEY market_assessment_history (publication_id,id),
                CONSTRAINT market_assessment_source FOREIGN KEY (publication_id) REFERENCES office_market_publications(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS office_market_week_snapshots (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                week_end DATE NOT NULL, payload MEDIUMTEXT NOT NULL, content_sha256 CHAR(64) CHARACTER SET ascii NOT NULL,
                author_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL,
                UNIQUE KEY market_week_content (content_sha256), KEY market_week_history (week_end,id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
    }
    private static function checksum():string{return hash('sha256',implode(';',self::statements()));}
    private static function ledger(PDO $db):mixed {
        $q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');$q->execute([self::MIGRATION]);return $q->fetchColumn();
    }
    private static function present(PDO $db):array {
        return $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('office_market_assessments','office_market_week_snapshots') ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    }
    private static function verify(PDO $db):bool {
        if(self::present($db)!==array_keys(self::TABLES))return false;
        $q=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
        $keys=$db->prepare('SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX');
        foreach(self::TABLES as $table=>$columns){
            $q->execute([$table]);if($q->fetchAll(PDO::FETCH_COLUMN)!==$columns)return false;
            $keys->execute([$table,$table==='office_market_assessments'?'market_assessment_content':'market_week_content']);
            if($keys->fetchAll(PDO::FETCH_COLUMN)!==['content_sha256'])return false;
        }
        $fk=$db->query("SELECT REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_market_assessments' AND COLUMN_NAME='publication_id' AND REFERENCED_COLUMN_NAME='id'")->fetchAll(PDO::FETCH_COLUMN);
        $engine=$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('office_market_assessments','office_market_week_snapshots') AND ENGINE='InnoDB'")->fetchColumn();
        return $fk===['office_market_publications']&&(int)$engine===2;
    }
    public static function registered(PDO $db):bool{return hash_equals(self::checksum(),(string)self::ledger($db))&&self::verify($db);}
    public static function migrate(PDO $db,bool $apply):string{
        if(PHP_SAPI!=='cli'||$db->inTransaction()||$db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||!in_array($db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test'],true))throw new RuntimeException('MARKET_REVIEW_TEST_ONLY');
        require_once __DIR__.'/OfficeMarketMonitorSchema.php';
        if(!OfficeMarketMonitorSchema::registered($db))throw new RuntimeException('MARKET_SOURCE_SCHEMA_REQUIRED');
        if((int)$db->query("SELECT GET_LOCK('office_market_review_schema',0)")->fetchColumn()!==1)throw new RuntimeException('MARKET_REVIEW_SCHEMA_BUSY');
        try{
            $prior=self::ledger($db);
            if($prior!==false){if(!self::registered($db))throw new RuntimeException('MARKET_REVIEW_SCHEMA_MISMATCH');return 'VERIFIED';}
            if(self::present($db)!==[])throw new RuntimeException('MARKET_REVIEW_UNREGISTERED_SCHEMA');
            if(!$apply)return 'PENDING';
            foreach(self::statements() as $sql)$db->exec($sql);
            if(!self::verify($db))throw new RuntimeException('MARKET_REVIEW_SCHEMA_UNVERIFIED');
            $db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES (?,?)')->execute([self::MIGRATION,self::checksum()]);
            return 'VERIFIED';
        }finally{$db->query("SELECT RELEASE_LOCK('office_market_review_schema')");}
    }
    public function ready():bool{try{return $this->monitor->ready()&&self::registered($this->db);}catch(\Throwable){return false;}}
    private function access(string $actor,string $permission):void{
        if(!$this->ready()||!$this->monitor->allows($actor,$permission))throw new DomainException('MARKET_REVIEW_DENIED');
    }
    private static function text(array $input,string $name,int $max):string{
        $value=$input[$name]??null;
        if(!is_string($value)||trim($value)===''||strlen($value)>$max||preg_match('//u',$value)!==1||preg_match('/[\x00-\x1f\x7f]/',$value))throw new \InvalidArgumentException('Ongeldig veld '.$name);
        return trim($value);
    }
    private static function json(array $data):string{return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
    private static function legalReference(mixed $value):?string{
        if($value===''||$value===null)return null;
        if(!is_string($value)||strlen($value)>1000||preg_match('/[\x00-\x20\x7f\\\\]/',$value))throw new \InvalidArgumentException('Ongeldige officiële referentie.');
        $parts=parse_url($value);
        if(!is_array($parts)||($parts['scheme']??'')!=='https'||!in_array($parts['host']??'',[
            'wetten.overheid.nl','zoek.officielebekendmakingen.nl','www.officielebekendmakingen.nl','officielebekendmakingen.nl','lokaleregelgeving.overheid.nl',
        ],true)||isset($parts['user'])||isset($parts['pass'])||isset($parts['port'])||empty($parts['path']))throw new \InvalidArgumentException('Kies een officiële HTTPS-referentie.');
        return $value;
    }
    // Shared lock with source import: source revision cannot be replaced during review or capture.
    private function lock(callable $work):mixed{
        if($this->db->inTransaction())throw new RuntimeException('MARKET_REVIEW_OUTER_TRANSACTION');
        if((int)$this->db->query("SELECT GET_LOCK('office_market_monitor_import',0)")->fetchColumn()!==1)throw new DomainException('MARKET_SOURCE_BUSY');
        try{
            $this->db->beginTransaction();
            try{$result=$work();$this->db->commit();return $result;}
            catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        }finally{$this->db->query("SELECT RELEASE_LOCK('office_market_monitor_import')");}
    }
    public function create(string $actor,int $publicationId,string $expectedSource,array $input):int{
        $this->access($actor,'assessment_create');
        $classification=self::text($input,'classification',24);
        if(!isset(self::CLASSES[$classification])||!preg_match('/^[a-f0-9]{64}$/D',$expectedSource))throw new \InvalidArgumentException('Ongeldige bronclassificatie.');
        $official=self::legalReference($input['official_url']??null);
        if($classification==='definitive_rule'&&$official===null)throw new \InvalidArgumentException('Definitieve regelgeving vereist een officiële referentie.');
        $summary=self::text($input,'summary',2000);$consequence=self::text($input,'consequence',2000);$action=self::text($input,'action_text',1000);
        return $this->lock(function()use($actor,$publicationId,$expectedSource,$classification,$official,$summary,$consequence,$action):int{
            $this->access($actor,'assessment_create');$source=$this->monitor->publication($actor,$publicationId);
            if(!$source||!hash_equals($source['content_sha256'],$expectedSource))throw new DomainException('MARKET_SOURCE_CHANGED');
            $payload=[$publicationId,$expectedSource,$classification,$official,$summary,$consequence,$action];$hash=hash('sha256',self::json($payload));
            $q=$this->db->prepare('SELECT id FROM office_market_assessments WHERE content_sha256=?');$q->execute([$hash]);$prior=$q->fetchColumn();
            if($prior!==false)return (int)$prior;
            $q=$this->db->prepare('INSERT INTO office_market_assessments(publication_id,source_sha256,classification,official_url,summary,consequence,action_text,content_sha256,author_id,created_at,status) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            $q->execute([...$payload,$hash,$actor,gmdate('Y-m-d H:i:s'),'pending']);return (int)$this->db->lastInsertId();
        });
    }
    public function history(string $actor,int $publicationId):array{
        $this->access($actor,'read');
        if(!$this->monitor->publication($actor,$publicationId))return [];
        $q=$this->db->prepare('SELECT * FROM office_market_assessments WHERE publication_id=? ORDER BY id DESC LIMIT 30');$q->execute([$publicationId]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public function review(string $actor,int $id,string $expected,string $decision,string $reason):void{
        $this->access($actor,'assessment_review');
        if($id<1||!preg_match('/^[a-f0-9]{64}$/D',$expected)||!in_array($decision,['approved','rejected'],true))throw new \InvalidArgumentException('Ongeldige beoordeling.');
        $reason=self::text(['reason'=>$reason],'reason',1000);
        $this->lock(function()use($actor,$id,$expected,$decision,$reason):void{
            $this->access($actor,'assessment_review');
            $q=$this->db->prepare('SELECT a.*,NOT EXISTS(SELECT 1 FROM office_market_assessments n WHERE n.publication_id=a.publication_id AND n.id>a.id) AS current_revision FROM office_market_assessments a WHERE a.id=? FOR UPDATE');
            $q->execute([$id]);$a=$q->fetch(PDO::FETCH_ASSOC);
            if(!$a||$a['status']!=='pending'||(int)$a['current_revision']!==1||(string)$a['author_id']===$actor||!hash_equals($a['content_sha256'],$expected))throw new DomainException('MARKET_REVIEW_CONFLICT');
            $source=$this->monitor->publication($actor,(int)$a['publication_id']);
            if(!$source||!hash_equals($source['content_sha256'],$a['source_sha256']))throw new DomainException('MARKET_SOURCE_CHANGED');
            if(($source['import_status']??null)==='manual'&&($source['import_actor']??null)===$actor)
                throw new DomainException('MARKET_MANUAL_SOURCE_SELF_REVIEW');
            $q=$this->db->prepare('UPDATE office_market_assessments SET status=?,reviewer_id=?,reviewed_at=?,review_reason=? WHERE id=? AND status=?');
            $q->execute([$decision,$actor,gmdate('Y-m-d H:i:s'),$reason,$id,'pending']);
            if($q->rowCount()!==1)throw new DomainException('MARKET_REVIEW_CONFLICT');
        });
    }
    public function liveWeek(string $actor,DateTimeImmutable $week):array{
        $this->access($actor,'read');$rows=$this->monitor->week($actor,$week);
        foreach($rows as &$row){
            $history=$this->history($actor,(int)$row['id']);$latest=$history[0]??null;
            $row['assessment_status']=$latest['status']??'not_reviewed';
            $row['assessment']=($latest&&$latest['status']==='approved'&&hash_equals($row['content_sha256'],$latest['source_sha256']))?$latest:null;
        }
        unset($row);
        return ['week_end'=>$week->format('Y-m-d'),'sources'=>$this->monitor->sourceStatus($actor,$week),'rows'=>$rows];
    }
    public function capture(string $actor,DateTimeImmutable $week,DateTimeImmutable $now):int{
        $this->access($actor,'report_create');
        $week=OfficeMarketMonitor::selectedWeek($week->format('Y-m-d'),$now);
        return $this->lock(function()use($actor,$week):int{
            $this->access($actor,'report_create');
            $payload=self::json($this->liveWeek($actor,$week));
            if(strlen($payload)>200000)throw new RuntimeException('MARKET_WEEK_TOO_LARGE');
            $hash=hash('sha256',$payload);
            $q=$this->db->prepare('SELECT id FROM office_market_week_snapshots WHERE content_sha256=?');$q->execute([$hash]);$prior=$q->fetchColumn();
            if($prior!==false)return (int)$prior;
            $q=$this->db->prepare('INSERT INTO office_market_week_snapshots(week_end,payload,content_sha256,author_id,created_at) VALUES (?,?,?,?,?)');
            $q->execute([$week->format('Y-m-d'),$payload,$hash,$actor,gmdate('Y-m-d H:i:s')]);return (int)$this->db->lastInsertId();
        });
    }
    /** System-only capture of actual imported evidence; it never creates or approves an assessment.
     * Author 0 is a reserved system marker, not an operator and not usable for interactive ACLs.
     */
    public function captureScheduled(DateTimeImmutable $now,?array $research=null,string $analysisStatus='source_screening_only'):int{
        if(PHP_SAPI!=='cli'||getenv('OFFICE_TEST_MARKET_MONITOR_JOB_ENABLED')!=='enabled'||!$this->ready())
            throw new DomainException('MARKET_SCHEDULED_REPORT_DENIED');
        return $this->lock(function()use($now,$research,$analysisStatus):int{
            $data=$this->monitor->scheduledWeekEvidence($now);
            require_once __DIR__.'/OfficeMarketWeeklyResearch.php';
            if($research!==null){
                $research=OfficeMarketWeeklyResearch::validate($research,OfficeMarketMonitor::weekEnd($now));
                if($analysisStatus!==$research['status'])throw new DomainException('MARKET_RESEARCH_STATUS');
            }elseif(!in_array($analysisStatus,['source_screening_only','not_enabled','research_failed'],true)){
                throw new DomainException('MARKET_RESEARCH_STATUS');
            }
            $latest=$this->db->prepare('SELECT * FROM office_market_assessments WHERE publication_id=? ORDER BY id DESC LIMIT 1');
            foreach($data['rows'] as &$row){
                $latest->execute([(int)$row['id']]);$a=$latest->fetch(PDO::FETCH_ASSOC);
                $row['assessment_status']=$a['status']??'not_reviewed';
                $row['assessment']=$a&&$a['status']==='approved'&&hash_equals($row['content_sha256'],$a['source_sha256'])?$a:null;
            }
            unset($row);
            $data['origin']='scheduled';
            $data['analysis_status']=$analysisStatus;
            if($research!==null)$data['research']=$research;
            // Keep the latest automatic edition authoritative even if a previous state recurs.
            // Repeating the same immediately preceding content remains idempotent.
            $last=$this->db->prepare('SELECT id,payload,content_sha256 FROM office_market_week_snapshots WHERE week_end=? AND author_id=0 ORDER BY id DESC LIMIT 1');
            $last->execute([$data['week_end']]);$previous=$last->fetch(PDO::FETCH_ASSOC);
            if($previous){
                if(!hash_equals($previous['content_sha256'],hash('sha256',$previous['payload'])))throw new DomainException('MARKET_SNAPSHOT_UNAVAILABLE');
                $priorData=json_decode($previous['payload'],true,32,JSON_THROW_ON_ERROR);
                if(!is_array($priorData)||($priorData['week_end']??null)!==$data['week_end'])throw new DomainException('MARKET_SNAPSHOT_UNAVAILABLE');
                unset($priorData['previous_edition']);
                if(self::json($priorData)===self::json($data))return (int)$previous['id'];
                $data['previous_edition']=(int)$previous['id'];
            }
            $payload=self::json($data);
            if(strlen($payload)>200000)throw new RuntimeException('MARKET_WEEK_TOO_LARGE');
            $hash=hash('sha256',$payload);
            $q=$this->db->prepare('SELECT id FROM office_market_week_snapshots WHERE content_sha256=?');$q->execute([$hash]);$prior=$q->fetchColumn();
            if($prior!==false)return (int)$prior;
            $q=$this->db->prepare('INSERT INTO office_market_week_snapshots(week_end,payload,content_sha256,author_id,created_at) VALUES (?,?,?,?,?)');
            $q->execute([$data['week_end'],$payload,$hash,0,gmdate('Y-m-d H:i:s')]);return (int)$this->db->lastInsertId();
        });
    }
    /** Separate lock: network activity never holds the source import transaction.
     * Successful source-bound research is reused on explicit same-week retry; source status can still change.
     */
    public function runScheduledResearch(DateTimeImmutable $now):array{
        require_once __DIR__.'/OfficeAiProposalClient.php';
        return $this->runScheduledResearchWithProvider($now,OfficeAiProposalClient::researchMarketWeek(...));
    }
    private function runScheduledResearchWithProvider(DateTimeImmutable $now,callable $provider):array{
        require_once __DIR__.'/OfficeMarketWeeklyResearch.php';
        $this->monitor->scheduledWeekEvidence($now);
        if(!$this->ready()||$this->db->inTransaction())throw new DomainException('MARKET_RESEARCH_DENIED');
        if((int)$this->db->query("SELECT GET_LOCK('office_market_week_research',0)")->fetchColumn()!==1)
            throw new DomainException('MARKET_RESEARCH_BUSY');
        try{
            $week=OfficeMarketMonitor::weekEnd($now);$research=null;$status='not_enabled';
            if(OfficeMarketWeeklyResearch::enabled()){
                $q=$this->db->prepare('SELECT payload,content_sha256 FROM office_market_week_snapshots WHERE week_end=? AND author_id=0 ORDER BY id DESC LIMIT 50');
                $q->execute([$week->format('Y-m-d')]);
                foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
                    if(!hash_equals($row['content_sha256'],hash('sha256',$row['payload'])))throw new DomainException('MARKET_SNAPSHOT_UNAVAILABLE');
                    $prior=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
                    if(is_array($prior)&&($prior['week_end']??null)===$week->format('Y-m-d')
                        &&in_array($prior['analysis_status']??null,['sources_found','no_sources'],true)&&is_array($prior['research']??null)){
                        // Retry no_sources deliberately; an inconclusive scan is not a completed sector result.
                        if($prior['analysis_status']==='sources_found'){
                            $research=OfficeMarketWeeklyResearch::validate($prior['research'],$week);break;
                        }
                    }
                }
                if($research===null){
                    try{$research=OfficeMarketWeeklyResearch::validate($provider($week->format('Y-m-d')),$week);}
                    catch(\Throwable){$research=null;}
                }
                $status=$research['status']??'research_failed';
            }
            return ['snapshot_id'=>$this->captureScheduled($now,$research,$status),'analysis_status'=>$status];
        }finally{$this->db->query("SELECT RELEASE_LOCK('office_market_week_research')");}
    }
    public function latestScheduled(string $actor,DateTimeImmutable $week):?array{
        $this->access($actor,'read');
        $q=$this->db->prepare('SELECT id FROM office_market_week_snapshots WHERE week_end=? AND author_id=0 ORDER BY id DESC LIMIT 1');
        $q->execute([$week->format('Y-m-d')]);$id=$q->fetchColumn();
        return $id===false?null:$this->snapshot($actor,$week,(int)$id);
    }
    public function snapshots(string $actor,DateTimeImmutable $week):array{
        $this->access($actor,'read');
        $q=$this->db->prepare('SELECT id,content_sha256,author_id,created_at FROM office_market_week_snapshots WHERE week_end=? ORDER BY id DESC LIMIT 30');
        $q->execute([$week->format('Y-m-d')]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public function snapshot(string $actor,DateTimeImmutable $week,int $id):array{
        $this->access($actor,'read');
        $q=$this->db->prepare('SELECT * FROM office_market_week_snapshots WHERE week_end=? AND id=?');$q->execute([$week->format('Y-m-d'),$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||!hash_equals($row['content_sha256'],hash('sha256',$row['payload'])))throw new DomainException('MARKET_SNAPSHOT_UNAVAILABLE');
        $data=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        if(!is_array($data)||($data['week_end']??null)!==$week->format('Y-m-d'))throw new DomainException('MARKET_SNAPSHOT_UNAVAILABLE');
        unset($row['payload']);return ['metadata'=>$row,'data'=>$data];
    }
}
