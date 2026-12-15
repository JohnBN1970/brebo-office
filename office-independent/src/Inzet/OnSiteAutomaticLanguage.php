<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use RuntimeException;

require_once __DIR__.'/OnSiteEmployeeLanguageClient.php';

/** Derived projections only. No provider request runs on the delivery/receipt path. */
final class OnSiteAutomaticLanguage
{
    public function __construct(private readonly PDO $db) {}

    public static function enabled(): bool {
        return OnSiteProjectReportRuntime::enabled()
            && OnSiteEmployeeLanguageClient::automaticEnabled()
            && getenv('OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_SCHEMA_VERIFIED')==='enabled';
    }
    private static function personnelEnabled(): bool {
        return getenv('OFFICE_TEST_PERSONNEL_DETAILS_SCHEMA_VERIFIED')==='enabled';
    }
    private function query(string $sql,array $args=[]): \PDOStatement {
        $q=$this->db->prepare($sql);$q->execute($args);return $q;
    }
    private function one(string $sql,array $args=[]): array|false {
        return $this->query($sql,$args)->fetch(PDO::FETCH_ASSOC);
    }
    public static function language(mixed $value): string {
        if(!is_string($value)||strlen($value)>8||!preg_match('/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/D',$value))return 'nl';
        $tag=strtolower($value);
        return in_array(explode('-',$tag)[0],['und','mul','zxx'],true)?'nl':$tag;
    }
    /** Scope is built only from canonical positive integer IDs validated by
     * syntheticScope(). Never permit a message with mixed real/test recipients.
     */
    private static function scopeCondition(string $kind,string $alias): string {
        $scope=OnSiteEmployeeLanguageClient::syntheticScope();
        if($scope===null)return '1=1';
        $people=implode(',',$scope['people']);
        $project=$scope['project'];
        if($kind==='report')return "$alias.project_id=$project AND $alias.person_id IN ($people)";
        if($kind!=='message')throw new RuntimeException('invalid_language_scope_kind');
        return "$alias.project_id=$project AND EXISTS (SELECT 1 FROM office_onsite_office_message_recipients sr
            WHERE sr.message_id=$alias.message_id)
            AND NOT EXISTS (SELECT 1 FROM office_onsite_office_message_recipients sr
            WHERE sr.message_id=$alias.message_id AND sr.person_id NOT IN ($people))";
    }
    private function scopeAllows(string $kind,string $id): bool {
        if(OnSiteEmployeeLanguageClient::syntheticScope()===null)return true;
        if($kind==='report')return (bool)$this->one('SELECT r.event_id FROM office_onsite_project_reports r
            WHERE r.event_id=? AND '.self::scopeCondition('report','r'),[$id]);
        if($kind==='message')return (bool)$this->one('SELECT m.message_id FROM office_onsite_office_messages m
            WHERE m.message_id=? AND '.self::scopeCondition('message','m'),[$id]);
        return false;
    }
    private static function jobScope(): string {
        if(OnSiteEmployeeLanguageClient::syntheticScope()===null)return '';
        return ' AND ((kind IN (\'report_text\',\'report_voice\') AND EXISTS(
            SELECT 1 FROM office_onsite_project_reports r WHERE r.event_id=office_onsite_language_jobs.report_event_id
            AND '.self::scopeCondition('report','r').')) OR (kind=\'office_text\' AND EXISTS(
            SELECT 1 FROM office_onsite_office_messages m WHERE m.message_id=office_onsite_language_jobs.office_message_id
            AND '.self::scopeCondition('message','m').')))';
    }
    private function recipientLanguages(string $message): array {
        if(!self::personnelEnabled()||!OnSiteOfficeMessages::enabled()||!$this->scopeAllows('message',$message))return [];
        $q=$this->query("SELECT d.preferred_language
          FROM office_onsite_office_messages m
          JOIN office_onsite_office_message_recipients r ON r.message_id=m.message_id
          JOIN office_inzet_project_team t ON t.project_id=m.project_id AND t.person_id=r.person_id
          JOIN office_inzet_people p ON p.id=r.person_id AND p.active=1
          LEFT JOIN office_inzet_personnel_details d ON d.person_id=p.id
          WHERE m.message_id=? AND EXISTS(SELECT 1 FROM office_project_memberships a
            JOIN office_operator_accounts o ON o.id=a.operator_id AND o.active=1
            WHERE a.project_id=m.project_id AND a.operator_id=m.sent_by AND a.permission='manage')",[$message]);
        return array_values(array_unique(array_map([self::class,'language'],$q->fetchAll(PDO::FETCH_COLUMN))));
    }
    private function enqueue(?string $event,?string $message,string $kind,string $target): void {
        $this->query('INSERT INTO office_onsite_language_jobs(report_event_id,office_message_id,kind,target_language) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE id=id',
            [$event,$message,$kind,$target]);
    }
    /** Best effort after commit: an unavailable projection must never undo a receipt. No historical backfill. */
    public function queueReport(string $event,bool $text,bool $voice): void {
        if(!self::enabled())return;
        try{
            if(!$this->scopeAllows('report',$event))return;
            if($text)$this->enqueue($event,null,'report_text','nl');
            if($voice)$this->enqueue($event,null,'report_voice','nl');
        }catch(\Throwable){error_log('OnSite automatic language: report enqueue unavailable');}
    }
    public function queueMessage(string $message,string $body): void {
        if(!self::enabled()||trim($body)==='')return;
        try{
            foreach($this->recipientLanguages($message) as $language)$this->enqueue(null,$message,'office_text',$language);
        }catch(\Throwable){error_log('OnSite automatic language: message enqueue unavailable');}
    }
    /** Caller already checked the project manager ACL for this exact report. */
    public function forReport(string $event): array {
        if(!self::enabled())return [];
        try{
            if(!$this->scopeAllows('report',$event))return [];
            return $this->query("SELECT kind,target_language,status,detected_languages,transcript,translated_text
            FROM office_onsite_language_jobs WHERE report_event_id=? AND target_language='nl' ORDER BY kind",[$event])->fetchAll(PDO::FETCH_ASSOC);
        }
        catch(\Throwable){return [];}
    }
    /** Called only for an already device-authorized mailbox row. Do not return another recipient's language. */
    public function forMessage(string $message,string $person): ?array {
        if(!self::enabled()||!self::personnelEnabled()||!OnSiteOfficeMessages::enabled())return null;
        try{
            if(!$this->scopeAllows('message',$message))return null;
            $p=$this->one("SELECT d.preferred_language
              FROM office_onsite_office_messages m JOIN office_onsite_office_message_recipients r ON r.message_id=m.message_id
              JOIN office_inzet_project_team t ON t.project_id=m.project_id AND t.person_id=r.person_id
              JOIN office_inzet_people p ON p.id=r.person_id AND p.active=1
              LEFT JOIN office_inzet_personnel_details d ON d.person_id=p.id
              WHERE m.message_id=? AND r.person_id=?",[$message,$person]);
            if(!$p)return null;
            $language=self::language($p['preferred_language']);
            $row=$this->one("SELECT status,translated_text FROM office_onsite_language_jobs
                WHERE office_message_id=? AND kind='office_text' AND target_language=?",[$message,$language]);
            if(!$row)return null;
            $text=$row['status']==='translated'&&is_string($row['translated_text'])&&strlen($row['translated_text'])<=4000?$row['translated_text']:null;
            return ['status'=>$row['status']==='translated'&&$text===null?'uncertain':$row['status'],'language'=>$language,'text'=>$text];
        }catch(\Throwable){return null;}
    }
    /** Resolve immutable originals and live authorization immediately before and after the provider request. */
    private function source(array $job,?OnSiteProjectReports $reports,?callable $voiceReader=null): ?array {
        $target=(string)$job['target_language'];
        if($job['kind']==='office_text'){
            if(!in_array($target,$this->recipientLanguages($job['office_message_id']),true))return null;
            $m=$this->one('SELECT body FROM office_onsite_office_messages WHERE message_id=?',[$job['office_message_id']]);
            if(!$m||trim($m['body'])==='')return null;
            return ['kind'=>'text','value'=>$m['body'],'target'=>$target];
        }
        if($target!=='nl'||!in_array($job['kind'],['report_text','report_voice'],true)
            ||!$this->scopeAllows('report',$job['report_event_id']))return null;
        $r=$this->one("SELECT r.project_id,r.original_text,
          (SELECT MIN(m.operator_id) FROM office_project_memberships m
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE m.project_id=r.project_id AND m.permission='manage') AS manager
          FROM office_onsite_project_reports r
          JOIN office_inzet_project_team t ON t.project_id=r.project_id AND t.person_id=r.person_id
          JOIN office_inzet_people p ON p.id=r.person_id AND p.active=1 WHERE r.event_id=?",[$job['report_event_id']]);
        if(!$r||$r['manager']===null)return null;
        if($job['kind']==='report_text')
            return trim($r['original_text'])===''?null:['kind'=>'text','value'=>$r['original_text'],'target'=>$target];
        $doc=$this->one("SELECT a.document_id FROM office_onsite_report_documents a
            JOIN office_documents d ON d.id=a.document_id AND d.original_id=a.original_id
            WHERE a.event_id=? AND d.mime_type='audio/wav' AND d.lifecycle_status='active'",[$job['report_event_id']]);
        if(!$doc)return null;
        // The separate CLI identity never opens private document files.
        // The loopback reader independently verifies the same job, live ACL,
        // lock owner and immutable attachment under the existing HTTP identity.
        if($voiceReader!==null){
            $encoded=$voiceReader((int)$job['id'],(string)$this->query('SELECT CONNECTION_ID()')->fetchColumn());
            return $encoded===null?null:['kind'=>'speech','value'=>OnSiteEmployeeLanguageClient::wave($encoded),'target'=>$target];
        }
        if($reports===null)throw new RuntimeException('automatic_voice_reader_required');
        $file=$reports->managerAttachment((int)$r['manager'],(int)$r['project_id'],$job['report_event_id'],(int)$doc['document_id']);
        if($file['mime_type']!=='audio/wav')return null;
        $bytes=file_get_contents($file['path'],false,null,0,960045);
        if(!is_string($bytes))throw new RuntimeException('automatic_audio_read_failed');
        return ['kind'=>'speech','value'=>OnSiteEmployeeLanguageClient::wave(base64_encode($bytes)),'target'=>$target];
    }
    /** Read only an actively attempted, pending WAV job under the current worker lock.
     * Caller must authenticate the dedicated local bridge; no arbitrary document ID or path.
     */
    public function voiceForWorker(int $id,string $lockOwner,OnSiteProjectReports $reports): ?string {
        if(!self::enabled()||$id<1||!preg_match('/^[1-9][0-9]{0,18}$/D',$lockOwner))return null;
        $owner=(string)$this->query("SELECT IS_USED_LOCK('brebo_onsite_automatic_language_v1')")->fetchColumn();
        if($owner!==$lockOwner)return null;
        $job=$this->one("SELECT * FROM office_onsite_language_jobs WHERE id=? AND kind='report_voice'
            AND target_language='nl' AND status='pending' AND attempts BETWEEN 1 AND 3
            AND next_attempt_at>UTC_TIMESTAMP()".self::jobScope(),[$id]);
        if(!$job)return null;
        $source=$this->source($job,$reports);
        if($source===null||$source['kind']!=='speech'||!self::enabled())return null;
        // A revoked lock or completed/replaced job must not return bytes.
        if((string)$this->query("SELECT IS_USED_LOCK('brebo_onsite_automatic_language_v1')")->fetchColumn()!==$lockOwner
            ||!$this->one("SELECT id FROM office_onsite_language_jobs WHERE id=? AND kind='report_voice'
                AND status='pending' AND attempts=? AND next_attempt_at>UTC_TIMESTAMP()",[$id,$job['attempts']]))return null;
        // Re-evaluate the exact document and live authorization before release.
        if($this->source($job,$reports)!==$source||!self::enabled()
            ||(string)$this->query("SELECT IS_USED_LOCK('brebo_onsite_automatic_language_v1')")->fetchColumn()!==$lockOwner)return null;
        return $source['value'];
    }
    private function finish(int $id,string $status,?string $languages=null,?string $transcript=null,?string $translation=null): void {
        $this->query('UPDATE office_onsite_language_jobs SET status=?,detected_languages=?,transcript=?,translated_text=? WHERE id=? AND status=\'pending\'',
            [$status,$languages,$transcript,$translation,$id]);
    }
    /**
     * A non-root worker holds one DB advisory lock, not a row transaction during network IO.
     * Each attempt is recorded before calling the provider, so crashes cannot loop without a budget.
     * A production caller must use the real gated language client; tests use synthetic transports.
     */
    public function work(?OnSiteProjectReports $reports,callable $provider,int $limit=3,?callable $voiceReader=null): array {
        $counts=['processed'=>0,'failed'=>0,'denied'=>0,'retry'=>0];
        if(!self::enabled()||$limit<1||$limit>3)throw new RuntimeException('automatic_language_not_enabled');
        if((int)$this->query("SELECT GET_LOCK('brebo_onsite_automatic_language_v1',0)")->fetchColumn()!==1)return $counts;
        try{
            $scope=self::jobScope();
            $this->query("UPDATE office_onsite_language_jobs SET status='failed' WHERE status='pending' AND attempts>=3".$scope);
            $jobs=$this->query("SELECT * FROM office_onsite_language_jobs WHERE status='pending' AND attempts<3
                AND next_attempt_at<=UTC_TIMESTAMP()".$scope." ORDER BY id LIMIT ".(int)$limit)->fetchAll(PDO::FETCH_ASSOC);
            foreach($jobs as $job){
                if(!self::enabled())break;
                $id=(int)$job['id'];$attempt=(int)$job['attempts']+1;
                if($this->query('UPDATE office_onsite_language_jobs SET attempts=?,next_attempt_at=UTC_TIMESTAMP()+INTERVAL 5 MINUTE WHERE id=?'.self::jobScope(),[$attempt,$id])->rowCount()!==1)continue;
                try{
                    $source=$this->source($job,$reports,$voiceReader);
                    if($source===null){$this->finish($id,'denied');$counts['denied']++;continue;}
                    if(!self::enabled())break;
                    $result=$provider($source['kind'],$source['value'],$source['target']);
                    if(!self::enabled())break;
                    // Changed assignment, preferred language or attachment: never publish the stale projection.
                    $current=$this->source($job,$reports,$voiceReader);
                    if($current===null||$current!==$source){$this->finish($id,'denied');$counts['denied']++;continue;}
                    $status=$result['status']??null;$languages=$result['detected_languages']??null;
                    $transcript=$source['kind']==='speech'?($result['source_text']??null):null;
                    $translation=$status==='translated'?($result['translated_text']??null):null;
                    if(!in_array($status,['translated','uncertain','unsupported'],true)
                        ||($result['human_review_required']??null)!==true
                        ||strcasecmp((string)($result['target_language']??''),$source['target'])!==0
                        ||!is_array($languages)||!array_is_list($languages)
                        ||($status==='translated'&&(!is_string($translation)||trim($translation)===''))
                        ||($source['kind']==='text'&&($result['source_text']??null)!==$source['value'])
                        ||($transcript!==null&&(!is_string($transcript)||strlen($transcript)>16000||preg_match('//u',$transcript)!==1))
                        ||($translation!==null&&(!is_string($translation)||strlen($translation)>16000||preg_match('//u',$translation)!==1)))
                        throw new RuntimeException('automatic_language_response_invalid');
                    $tags=json_encode($languages,JSON_THROW_ON_ERROR);
                    $this->finish($id,$status,strlen($tags)<=512?$tags:null,$transcript,$translation);
                    $counts['processed']++;
                }catch(\Throwable){
                    if($attempt>=3){$this->finish($id,'failed');$counts['failed']++;}
                    else $counts['retry']++;
                }
            }
        }finally{$this->query("SELECT RELEASE_LOCK('brebo_onsite_automatic_language_v1')");}
        return $counts;
    }
}
