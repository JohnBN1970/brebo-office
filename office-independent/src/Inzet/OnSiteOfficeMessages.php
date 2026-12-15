<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use Brebo\Office\Project\OfficeNativeProjectAccess;

/** Outbound messages refer to the canonical project and private Office originals.
 * No internal report-review notes are copied or automatically published. */
final class OnSiteOfficeMessages
{
    public const CONTRACT='onsite-office-messages-v1';
    public const MAX_DOCUMENT_BYTES=26214400;
    public const MAX_BODY_BYTES=4000;
    public function __construct(private readonly PDO $db,private readonly OfficePrivateFileStorage $storage) {}

    public static function enabled(): bool {
        return OnSiteProjectReportRuntime::enabled()
            && getenv('OFFICE_TEST_ONSITE_OFFICE_MESSAGES_SCHEMA_VERIFIED')==='enabled'
            && getenv('OFFICE_TEST_ONSITE_OFFICE_MESSAGES_ENABLED')==='enabled';
    }
    public static function audioEnabled(): bool {
        return getenv('OFFICE_TEST_ONSITE_OFFICE_MESSAGE_AUDIO_ENABLED')==='enabled';
    }
    public static function newId(): string {
        $hex=bin2hex(random_bytes(16));
        return substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-'
            .dechex(8+random_int(0,3)).substr($hex,17,3).'-'.substr($hex,20,12);
    }
    public static function id(mixed $v): int {
        if((!is_string($v)&&!is_int($v))||!preg_match('/^[1-9][0-9]{0,18}$/D',(string)$v)
            ||(string)(int)$v!==(string)$v)throw new InvalidArgumentException('invalid_id');
        return (int)$v;
    }
    private static function uuid(mixed $v): string {
        if(!is_string($v)||!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$v))
            throw new InvalidArgumentException('invalid_message_id');
        return $v;
    }
    private static function ids(array $ids,int $limit): array {
        if(!array_is_list($ids)||count($ids)>$limit)throw new InvalidArgumentException('invalid_selection');
        $ids=array_map([self::class,'id'],$ids);
        if(count(array_unique($ids))!==count($ids))throw new InvalidArgumentException('duplicate_selection');
        sort($ids,SORT_NUMERIC);return $ids;
    }
    private function query(string $sql,array $args): \PDOStatement {
        $q=$this->db->prepare($sql);$q->execute($args);return $q;
    }
    private function one(string $sql,array $args): array|false {return $this->query($sql,$args)->fetch(PDO::FETCH_ASSOC);}
    private function rows(string $sql,array $args): array {return $this->query($sql,$args)->fetchAll(PDO::FETCH_ASSOC);}
    private function manager(int $operator,int $project,bool $lock=false): void {
        if(!$this->one("SELECT m.operator_id FROM office_project_memberships m
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            WHERE m.project_id=? AND m.operator_id=? AND m.permission='manage'".($lock?' FOR UPDATE':''),[$project,$operator]))
            throw new DomainException('message_manage_denied');
    }
    private function person(string $token,bool $lock=false): string {
        $person=(new OnSiteDeviceTokenRepository($this->db))->resolveEmployee($token,$lock);
        if($person===null)throw new DomainException('device_not_linked');
        return $person;
    }
    private static function allowedMime(array $row): bool {
        $size=(int)$row['byte_size'];
        return $size>0&&$size<=self::MAX_DOCUMENT_BYTES
            &&(in_array($row['mime_type'],['application/pdf','image/jpeg','image/png'],true)
                ||(self::audioEnabled()&&$row['mime_type']==='audio/wav'&&$size<=960044));
    }
    private function documentSql(): string {
        return "SELECT d.id,d.original_id,d.title,d.original_filename,d.mime_type,o.storage_key,o.byte_size
            FROM office_documents d JOIN office_document_originals o ON o.id=d.original_id
            WHERE d.lifecycle_status='active' AND o.storage_provider='office_private'
            AND EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id AND c.context_type='project' AND c.context_id=?)
            AND NOT EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id AND NOT(c.context_type='project' AND c.context_id=?))";
    }
    private function document(int $project,int $id,bool $lock=false): array {
        $row=$this->one($this->documentSql().' AND d.id=?'.($lock?' FOR UPDATE':''),[(string)$project,(string)$project,$id]);
        if(!$row||!self::allowedMime($row))throw new DomainException('message_document_not_releasable');
        return $row;
    }

    /** Explicit send. The form-generated UUID prevents duplicate sends on retry. */
    public function send(int $operator,int $project,string $message,string $body,array $recipients,array $documents,?string $reply=null): array {
        $message=self::uuid($message);
        if($reply!==null)$reply=self::uuid($reply);
        if(strlen($body)>self::MAX_BODY_BYTES||preg_match('//u',$body)!==1
            ||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$body))throw new InvalidArgumentException('invalid_message_text');
        $recipients=self::ids($recipients,100);$documents=self::ids($documents,5);
        if($recipients===[]||(trim($body)===''&&$documents===[]))throw new InvalidArgumentException('empty_message');
        $hash=hash('sha256',json_encode([$project,$operator,$reply,$body,$recipients,$documents],JSON_THROW_ON_ERROR));
        $this->db->beginTransaction();
        try {
            // Serialize manager sends on the authoritative project. No writes to the project itself.
            if(!$this->one('SELECT id FROM office_projects WHERE id=? FOR UPDATE',[$project]))throw new DomainException('project_not_found');
            $this->manager($operator,$project,true);
            $previous=$this->one('SELECT project_id,sent_by,payload_sha256,sent_at FROM office_onsite_office_messages WHERE message_id=? FOR UPDATE',[$message]);
            if($previous){
                if((int)$previous['project_id']!==$project||(int)$previous['sent_by']!==$operator
                    ||!hash_equals($previous['payload_sha256'],$hash))throw new DomainException('message_conflict');
                $this->db->commit();
                return ['message_id'=>$message,'sent_at'=>$previous['sent_at'],'duplicate'=>true];
            }
            if($reply!==null){
                $report=$this->one('SELECT person_id FROM office_onsite_project_reports WHERE project_id=? AND event_id=? FOR UPDATE',[$project,$reply]);
                if(!$report||$recipients!==[(int)$report['person_id']])throw new DomainException('reply_recipient_mismatch');
            }
            foreach($recipients as $person)if(!$this->one('SELECT t.person_id FROM office_inzet_project_team t
                JOIN office_inzet_people p ON p.id=t.person_id AND p.active=1
                WHERE t.project_id=? AND t.person_id=? FOR UPDATE',[$project,$person]))throw new DomainException('recipient_not_assigned');
            $files=[];
            foreach($documents as $doc)$files[]=$this->document($project,$doc,true);
            $this->query('INSERT INTO office_onsite_office_messages(message_id,project_id,sent_by,reply_event_id,body,payload_sha256)
                VALUES(?,?,?,?,?,?)',[$message,$project,$operator,$reply,$body,$hash]);
            foreach($recipients as $person)$this->query('INSERT INTO office_onsite_office_message_recipients(message_id,person_id) VALUES(?,?)',[$message,$person]);
            foreach($files as $i=>$doc)$this->query('INSERT INTO office_onsite_office_message_documents(message_id,position,document_id,original_id)
                VALUES(?,?,?,?)',[$message,$i+1,$doc['id'],$doc['original_id']]);
            $sent=$this->one('SELECT sent_at FROM office_onsite_office_messages WHERE message_id=?',[$message]);
            $this->db->commit();
            try{
                require_once __DIR__.'/OnSiteAutomaticLanguage.php';
                (new OnSiteAutomaticLanguage($this->db))->queueMessage($message,$body);
            }catch(\Throwable){error_log('OnSite automatic language: message projection unavailable');}
            return ['message_id'=>$message,'sent_at'=>$sent['sent_at'],'duplicate'=>false];
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    private function visibleSql(): string {
        return 'SELECT m.message_id,CAST(m.project_id AS CHAR) AS project_id,p.title AS project_title,
            m.reply_event_id,m.body,m.sent_at,r.received_at,r.read_at
            FROM office_onsite_office_messages m
            JOIN office_onsite_office_message_recipients r ON r.message_id=m.message_id
            JOIN office_projects p ON p.id=m.project_id
            JOIN office_inzet_project_team t ON t.project_id=m.project_id AND t.person_id=r.person_id
            JOIN office_inzet_people person ON person.id=r.person_id AND person.active=1
            WHERE r.person_id=?';
    }
    private function attachmentRows(int $project,string $message): array {
        $links=$this->rows('SELECT document_id,original_id FROM office_onsite_office_message_documents WHERE message_id=? ORDER BY position',[$message]);
        $result=[];
        foreach($links as $link){
            try{$doc=$this->document($project,(int)$link['document_id']);}
            catch(DomainException $e){continue;} // revoked or no longer safe to share
            if((int)$doc['original_id']!==(int)$link['original_id'])continue;
            $result[]=['id'=>(string)$doc['id'],'title'=>$doc['title'],'mime_type'=>$doc['mime_type'],'byte_size'=>(int)$doc['byte_size']];
        }
        return $result;
    }
    public function forDevice(string $token): array {
        $person=$this->person($token);
        // Keep unread messages first. A read receipt is never inferred from listing.
        $rows=$this->rows($this->visibleSql().' ORDER BY (r.read_at IS NOT NULL),m.sent_at DESC,m.message_id DESC LIMIT 100',[$person]);
        foreach($rows as &$row){
            $row['sender']='CompanyControl / Projectleiding';
            $row['documents']=$this->attachmentRows((int)$row['project_id'],$row['message_id']);
            try{
                require_once __DIR__.'/OnSiteAutomaticLanguage.php';
                $translation=(new OnSiteAutomaticLanguage($this->db))->forMessage($row['message_id'],$person);
                if($translation!==null)$row['automatic_translation']=$translation;
            }catch(\Throwable){/* Original and receipt remain available. */}
        }
        unset($row);return $rows;
    }
    public function acknowledge(string $token,array $messages,string $action): array {
        if(!in_array($action,['received','read'],true)||!array_is_list($messages)||$messages===[]||count($messages)>100)
            throw new InvalidArgumentException('invalid_receipt');
        $messages=array_map([self::class,'uuid'],$messages);
        if(count(array_unique($messages))!==count($messages))throw new InvalidArgumentException('duplicate_receipt');
        sort($messages,SORT_STRING);
        $this->db->beginTransaction();
        try{
            $person=$this->person($token,true);
            foreach($messages as $message){
                if(!$this->one($this->visibleSql().' AND m.message_id=? FOR UPDATE',[$person,$message]))
                    throw new DomainException('message_not_visible');
                $sql='UPDATE office_onsite_office_message_recipients SET received_at=COALESCE(received_at,UTC_TIMESTAMP())';
                if($action==='read')$sql.=', read_at=COALESCE(read_at,UTC_TIMESTAMP())';
                $this->query($sql.' WHERE message_id=? AND person_id=?',[$message,$person]);
            }
            $this->db->commit();return $messages;
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function authorizedAttachment(string $token,string $message,int $document): array {
        $message=self::uuid($message);$person=$this->person($token);
        $row=$this->one($this->visibleSql().' AND m.message_id=?',[$person,$message]);
        if(!$row)throw new DomainException('message_not_visible');
        $link=$this->one('SELECT original_id FROM office_onsite_office_message_documents WHERE message_id=? AND document_id=?',[$message,$document]);
        if(!$link)throw new DomainException('message_document_not_releasable');
        $doc=$this->document((int)$row['project_id'],$document);
        if((int)$doc['original_id']!==(int)$link['original_id'])throw new DomainException('message_document_not_releasable');
        $path=$this->storage->authorizedPath($doc['storage_key']);
        if(filesize($path)!==(int)$doc['byte_size'])throw new RuntimeException('message_file_size_mismatch');
        return ['path'=>$path,'filename'=>$doc['original_filename'],'mime_type'=>$doc['mime_type']];
    }
    public function managementView(int $operator,int $project): array {
        $this->manager($operator,$project);
        $people=$this->rows('SELECT p.id,p.display_name FROM office_inzet_project_team t
            JOIN office_inzet_people p ON p.id=t.person_id AND p.active=1
            WHERE t.project_id=? ORDER BY p.display_name,p.id LIMIT 201',[$project]);
        if(count($people)>200)throw new RuntimeException('recipient_scope_limit');
        $docs=$this->rows($this->documentSql().' ORDER BY d.id DESC LIMIT 200',[(string)$project,(string)$project]);
        $docs=array_values(array_filter($docs,[self::class,'allowedMime']));
        foreach($docs as &$doc){unset($doc['storage_key']);}unset($doc);
        $sent=$this->rows('SELECT message_id,body,reply_event_id,sent_by,sent_at FROM office_onsite_office_messages
            WHERE project_id=? ORDER BY sent_at DESC,message_id DESC LIMIT 100',[$project]);
        foreach($sent as &$row){
            $row['recipients']=$this->rows('SELECT p.display_name,r.received_at,r.read_at FROM office_onsite_office_message_recipients r
                JOIN office_inzet_people p ON p.id=r.person_id WHERE r.message_id=? ORDER BY p.display_name,p.id',[$row['message_id']]);
            $row['documents']=$this->attachmentRows($project,$row['message_id']);
        }unset($row);
        return ['people'=>$people,'documents'=>$docs,'sent'=>$sent];
    }
}
