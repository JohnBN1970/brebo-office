<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

use Brebo\Office\Intake\OfficeMount;
use DateTimeImmutable;
use DomainException;
use PDO;

require_once dirname(__DIR__).'/Intake/OfficeMount.php';
require_once __DIR__.'/OfficeFtdHoursSync.php';

/**
 * Private source evidence, not a second timesheet ledger. Caller owns authorization,
 * verified current identity mappings and scope. No HTTP endpoint or financial writes.
 * A per-source/week locked watermark prevents competing refreshes from overwriting history.
 */
final class OfficeFtdHoursSnapshotStore
{
    private const MAX_BODY=16777216;
    private const MIGRATION='ftd-hours-snapshots-20261212-v1';

    public function __construct(private readonly PDO $db) {}

    private function assertConfigured():void
    {
        if(!OfficeMount::isTest()||getenv('OFFICE_TEST_FTD_SNAPSHOT_SCHEMA_VERIFIED')!=='enabled'
            ||$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||$this->db->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION||$this->db->inTransaction())
            throw new DomainException('Private FTD-testbronopslag niet vrijgegeven.');
        $database=$this->db->query('SELECT DATABASE()')->fetchColumn();
        if(!in_array($database,['brebo_office_test','u213420663_office_test'],true)
            &&!($database==='office_ftd_hours_ci'&&PHP_SAPI==='cli'&&getenv('OFFICE_FTD_SNAPSHOT_CI')==='enabled'))
            throw new DomainException('Onjuiste FTD-testdatabase.');
        $q=$this->db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $q->execute([self::MIGRATION]);$registered=$q->fetchColumn();
        $checksum=hash_file('sha256',dirname(__DIR__,2).'/schema/office-ftd-hours-snapshots.sql');
        if(!is_string($registered)||!is_string($checksum)||!hash_equals($registered,$checksum))
            throw new DomainException('FTD-bronopslagschema niet geverifieerd.');
    }

    private static function timestamp(string $value):string
    {
        return (new DateTimeImmutable($value))->format('Y-m-d\TH:i:s.uP');
    }

    /** Snapshot::inspect has already validated exact scope, positive IDs and one-to-one mappings. */
    private static function mappingDigest(array $scope,array $projects,array $people):string
    {
        $items=[];
        foreach(['works'=>[$projects,'office_project_id'],'people'=>[$people,'office_person_id']] as $type=>[$rows,$field]){
            $lookup=[];
            foreach($rows as $row)$lookup[$row['id'].':'.$row['generation']]=$row[$field];
            $pairs=$scope[$type];usort($pairs,static fn($a,$b)=>$a[0]<=>$b[0]);
            foreach($pairs as [$id,$generation]){
                $key=$id.':'.$generation;
                if(!isset($lookup[$key]))throw new DomainException('FTD-bronidentiteit niet volledig gekoppeld.');
                $items[$type][]=[$id,$generation,$lookup[$key]];
            }
        }
        return OfficeFtdHoursSnapshot::digest($items);
    }

    /** @return array<string,mixed>|null */
    private function lockStream(array $key):?array
    {
        $q=$this->db->prepare('SELECT * FROM office_ftd_hours_streams
            WHERE source_instance=? AND iso_year=? AND iso_week=? FOR UPDATE');
        $q->execute($key);$row=$q->fetch(PDO::FETCH_ASSOC);
        return $row===false?null:$row;
    }

    /** Every stored generation retains the same immutable source tuple for this stream. */
    private static function verifyIdentities(array $rows,array &$identities):void
    {
        foreach($rows as $row){
            $generation=(string)$row['source_generation'];
            $identity=[$row['source_id'],$row['person_id'],$row['person_generation'],
                $row['project_id'],$row['project_generation'],$row['work_date']];
            if(isset($identities[$generation])&&$identities[$generation]!==$identity)
                throw new DomainException('Duurzame FTD-urengeneratie is tegenstrijdig met de bronhistorie.');
            $identities[$generation]=$identity;
        }
    }

    /** Verify every contiguous revision while the stream is locked. Read one envelope
     * per query to avoid buffering the entire history in memory. Never skip old evidence. */
    private function latest(array $key,array $stream,array $scope,int $year,int $week,array $projects,array $people,
        int $now,int $maxAgeSeconds,array &$identities):?array
    {
        $rev=(int)$stream['latest_revision'];
        $count=$this->db->prepare('SELECT COUNT(*) FROM office_ftd_hours_snapshots
            WHERE source_instance=? AND iso_year=? AND iso_week=?');
        $count->execute($key);
        if((int)$count->fetchColumn()!==$rev)
            throw new DomainException('Onvolledige FTD-bronhistorie.');
        if($rev===0){
            if($stream['source_watermark']!==null||(int)$stream['last_received_at']!==0||(int)$stream['review_required']!==0)
                throw new DomainException('Onvolledige FTD-bronhistorie.');
            return null;
        }
        $q=$this->db->prepare('SELECT content_sha256,raw_sha256,source_at,received_at,review_required,raw_envelope
            FROM office_ftd_hours_snapshots WHERE source_instance=? AND iso_year=? AND iso_week=? AND revision_no=?');
        $previousStamp=null;$previousReceived=0;$previousSha=null;$previousRaw=null;$previousReview=false;$checked=null;$saved=null;
        for($n=1;$n<=$rev;$n++){
            $q->execute([...$key,$n]);$saved=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if($saved===false||!is_string($saved['raw_envelope'])||strlen($saved['raw_envelope'])>self::MAX_BODY
                ||!hash_equals((string)$saved['raw_sha256'],hash('sha256',$saved['raw_envelope'])))
                throw new DomainException('FTD-bronhistorie niet verifieerbaar.');
            $checked=OfficeFtdHoursSnapshot::inspect($saved['raw_envelope'],$scope,$year,$week,$projects,$people,$now,$maxAgeSeconds);
            $stamp=self::timestamp($checked['snapshot_started_at']);$received=(int)$saved['received_at'];
            if(!$checked['mapping_complete']||$checked['scope_sha256']!==$stream['scope_sha256']
                ||!hash_equals($saved['content_sha256'],$checked['snapshot_sha256'])||$stamp!==$saved['source_at']
                ||($previousStamp!==null&&($stamp<=$previousStamp||$checked['snapshot_sha256']===$previousSha))
                ||$received<=0||$received<$previousReceived||$received>$now
                ||(new DateTimeImmutable($stamp))->getTimestamp()>$received)
                throw new DomainException('FTD-bronrevisie niet verifieerbaar.');
            self::verifyIdentities($checked['rows'],$identities);
            // Historical records may be stale; inspect already verified them.
            // Recompute the review signal directly using their original evidence,
            // not the freshness limit of a later request.
            $changes=OfficeFtdHoursSync::reconcile($saved['raw_envelope'],$previousRaw,$scope,$year,$week,
                $projects,$people,$received,max($maxAgeSeconds,$received-(new DateTimeImmutable($stamp))->getTimestamp()));
            $review=$changes['changed']!==[]||$changes['withdrawal_candidates']!==[]||$changes['replacement_candidates']!==[];
            if((int)$saved['review_required']!==(int)$review)
                throw new DomainException('FTD-bronbeoordeling niet verifieerbaar.');
            $previousReview=$previousReview||$review;
            $previousStamp=$stamp;$previousReceived=$received;$previousSha=$checked['snapshot_sha256'];$previousRaw=$saved['raw_envelope'];
        }
        $watermark=$stream['source_watermark'];
        if(!is_string($watermark)||self::timestamp($watermark)!==$watermark
            ||$watermark<$previousStamp||(new DateTimeImmutable($watermark))->getTimestamp()>$now
            ||(int)$stream['last_received_at']<$previousReceived||(int)$stream['last_received_at']>$now
            ||(new DateTimeImmutable($watermark))->getTimestamp()>(int)$stream['last_received_at']
            ||(int)$stream['review_required']!==(int)$previousReview)
            throw new DomainException('FTD-bronwatermerk niet verifieerbaar.');
        return ['raw'=>$previousRaw,'checked'=>$checked];
    }

    public function refresh(array $scope,int $year,int $week,array $projects,array $people,int $maxAgeSeconds):array
    {
        $this->assertConfigured();
        return $this->receive(OfficeFtdHoursHttpClient::fetch($year,$week),$scope,$year,$week,
            $projects,$people,time(),$maxAgeSeconds);
    }

    /** Atomically save a verified raw source envelope or advance an identical content watermark. */
    public function receive(string $raw,array $scope,int $year,int $week,array $projects,array $people,
        int $now,int $maxAgeSeconds):array
    {
        $this->assertConfigured();
        if(strlen($raw)>self::MAX_BODY)throw new DomainException('FTD-bronrespons te groot.');
        $checked=OfficeFtdHoursSnapshot::inspect($raw,$scope,$year,$week,$projects,$people,$now,$maxAgeSeconds);
        if(!$checked['fresh']||!$checked['mapping_complete'])
            throw new DomainException('FTD-bron niet actueel of niet volledig gekoppeld.');
        $key=[$checked['source_instance'],$year,$week];$scopeSha=$checked['scope_sha256'];
        $mapSha=self::mappingDigest($scope,$projects,$people);$stamp=self::timestamp($checked['snapshot_started_at']);
        $this->db->beginTransaction();
        try{
            $create=$this->db->prepare('INSERT INTO office_ftd_hours_streams
                (source_instance,iso_year,iso_week,scope_sha256,mapping_sha256) VALUES(?,?,?,?,?)
                ON DUPLICATE KEY UPDATE latest_revision=latest_revision');
            $create->execute([...$key,$scopeSha,$mapSha]);
            $stream=$this->lockStream($key);
            if($stream===null||!hash_equals($stream['scope_sha256'],$scopeSha)||!hash_equals($stream['mapping_sha256'],$mapSha))
                throw new DomainException('FTD-bronscope of identiteitskoppeling gewijzigd; afzonderlijke beoordeling vereist.');
            $identities=[];
            $prior=$this->latest($key,$stream,$scope,$year,$week,$projects,$people,$now,$maxAgeSeconds,$identities);
            self::verifyIdentities($checked['rows'],$identities);
            if($now<(int)$stream['last_received_at'])throw new DomainException('FTD-ontvangsttijd is teruggelopen.');
            if($stream['source_watermark']!==null&&($stamp<$stream['source_watermark']
                ||($stamp===$stream['source_watermark']&&!hash_equals($prior['checked']['snapshot_sha256'],$checked['snapshot_sha256']))))
                throw new DomainException('Verouderde of tegenstrijdige FTD-momentopname.');
            $changes=OfficeFtdHoursSync::reconcile($raw,$prior['raw']??null,$scope,$year,$week,$projects,$people,$now,$maxAgeSeconds);
            $rev=(int)$stream['latest_revision'];
            $review=$changes['changed']!==[]||$changes['withdrawal_candidates']!==[]||$changes['replacement_candidates']!==[];
            $pending=(int)$stream['review_required']===1||$review;
            if(!$changes['replay']){
                if($rev>=4294967294)throw new DomainException('FTD-revisiegrens bereikt.');
                $rev++;
                $write=$this->db->prepare('INSERT INTO office_ftd_hours_snapshots
                    (source_instance,iso_year,iso_week,revision_no,content_sha256,raw_sha256,source_at,received_at,review_required,raw_envelope)
                    VALUES(?,?,?,?,?,?,?,?,?,?)');
                $write->execute([...$key,$rev,$checked['snapshot_sha256'],hash('sha256',$raw),$stamp,$now,(int)$review,$raw]);
            }
            $update=$this->db->prepare('UPDATE office_ftd_hours_streams
                SET latest_revision=?,source_watermark=?,last_received_at=?,review_required=?
                WHERE source_instance=? AND iso_year=? AND iso_week=?');
            $update->execute([$rev,$stamp,$now,(int)$pending,...$key]);
            $this->db->commit();
            return ['revision'=>$rev,'replay'=>$changes['replay'],'snapshot_sha256'=>$checked['snapshot_sha256'],
                'source_watermark'=>$stamp,'review_required'=>$pending,'row_count'=>count($checked['rows']),
                'added'=>count($changes['added']),'changed'=>count($changes['changed']),
                'withdrawal_candidates'=>count($changes['withdrawal_candidates']),
                'replacement_candidates'=>count($changes['replacement_candidates']),
                'financial_write_allowed'=>false,'withdrawal_write_allowed'=>false];
        }catch(\Throwable $e){
            if($this->db->inTransaction())$this->db->rollBack();throw $e;
        }
    }

    /** Internal read model for a future authorized week view. No raw envelope returned. */
    public function current(array $scope,int $year,int $week,array $projects,array $people,int $now,int $maxAgeSeconds):?array
    {
        $this->assertConfigured();
        if(!is_string($scope['source_instance']??null)||$year<2020||$year>2100||$week<1||$week>53
            ||$now<=0||$maxAgeSeconds<=0)throw new DomainException('Ongeldige FTD-raadpleging.');
        $key=[$scope['source_instance'],$year,$week];
        $this->db->beginTransaction();
        try{
            $stream=$this->lockStream($key);
            if($stream===null){$this->db->commit();return null;}
            $identities=[];
            $latest=$this->latest($key,$stream,$scope,$year,$week,$projects,$people,$now,$maxAgeSeconds,$identities);
            if($latest===null||!hash_equals($stream['mapping_sha256'],self::mappingDigest($scope,$projects,$people)))
                throw new DomainException('FTD-bronscope of identiteitskoppeling gewijzigd; afzonderlijke beoordeling vereist.');
            $result=$latest['checked'];
            $result['fresh']=$now-(new DateTimeImmutable($stream['source_watermark']))->getTimestamp()<=$maxAgeSeconds;
            $result['source_watermark']=$stream['source_watermark'];$result['revision']=(int)$stream['latest_revision'];
            $result['last_received_at']=(int)$stream['last_received_at'];$result['source_review_required']=(int)$stream['review_required']===1;
            $result['financial_write_allowed']=false;
            $this->db->commit();return $result;
        }catch(\Throwable $e){
            if($this->db->inTransaction())$this->db->rollBack();throw $e;
        }
    }
}
