<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use Brebo\Office\Documents\OfficeDocumentRegistry;
use Brebo\Office\Project\OfficeNativeProjectAccess;

/** One employee-originated project message, not an approved order, defect or completion. */
final class OnSiteProjectReports
{
    private const KINDS=['progress','question','defect','safety','material_request','ready'];
    public const MAX_BODY_BYTES=4300000;
    private const MAX_PHOTO_BYTES=1500000;
    private const MAX_PDF_BYTES=3000000;
    public function __construct(private readonly PDO $db,private readonly OfficePrivateFileStorage $storage) {}

    private static function id(mixed $value): int {
        if((!is_int($value)&&!is_string($value))||!preg_match('/^[1-9][0-9]{0,18}$/D',(string)$value)
            ||(string)(int)$value!==(string)$value)throw new InvalidArgumentException('invalid_id');
        return (int)$value;
    }
    private static function event(mixed $value): string {
        if(!is_string($value)||!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$value))throw new InvalidArgumentException('invalid_event_id');
        return $value;
    }
    private static function text(mixed $value,int $limit,bool $blank=false): string {
        if(!is_string($value)||strlen($value)>$limit||preg_match('//u',$value)!==1
            ||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$value)||(!$blank&&trim($value)===''))
            throw new InvalidArgumentException('invalid_text');
        return $value;
    }
    private static function language(mixed $value): ?string {
        if($value===null)return null;
        // Extensible language-tag syntax; not a claim that a provider supports every language.
        if(!is_string($value)||strlen($value)>64||!preg_match('/^[a-zA-Z]{2,8}(?:-[a-zA-Z0-9]{1,8})*$/D',$value))
            throw new InvalidArgumentException('invalid_language');
        return $value;
    }
    private static function material(mixed $value): array {
        if(!is_array($value)||array_diff(array_keys($value),['material','quantity','unit','needed_on','delivery_location'])!==[]
            ||count($value)!==5)throw new InvalidArgumentException('invalid_material_request');
        $qty=$value['quantity']??null;$date=$value['needed_on']??null;
        if(!is_string($qty)||!preg_match('/^(?:0|[1-9][0-9]{0,6})(?:\.[0-9]{1,3})?$/D',$qty)||(float)$qty<=0
            ||!is_string($date)||!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$date,$m)
            ||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))throw new InvalidArgumentException('invalid_quantity_or_date');
        return ['material'=>self::text($value['material']??null,250),'quantity'=>$qty,
            'unit'=>self::text($value['unit']??null,32),'needed_on'=>$date,
            'delivery_location'=>self::text($value['delivery_location']??null,250)];
    }
    private static function input(array $input): array {
        $keys=['contract','event_id','project_id','wbs_node_id','release_revision','kind','source_language','original_text','material_request','photos'];
        // Optional additive attachment fields; the original v1 payload and hash remain valid.
        if(array_diff($keys,array_keys($input))!==[]||array_diff(array_keys($input),array_merge($keys,['documents','voice']))!==[]
            ||($input['contract']??null)!=='onsite-project-report-v1')
            throw new InvalidArgumentException('invalid_report_contract');
        $kind=$input['kind'];
        if(!is_string($kind)||!in_array($kind,self::KINDS,true))throw new InvalidArgumentException('invalid_kind');
        $node=$input['wbs_node_id']===null?null:self::id($input['wbs_node_id']);
        $rev=$input['release_revision']===null?null:self::id($input['release_revision']);
        if(($node===null)!==($rev===null)||($rev!==null&&$rev>2147483647))throw new InvalidArgumentException('invalid_package');
        $material=$input['material_request'];
        if($kind==='material_request')$material=self::material($material);
        elseif($material!==null)throw new InvalidArgumentException('unexpected_material_request');
        $photos=$input['photos'];
        if(!is_array($photos)||!array_is_list($photos)||count($photos)>2)throw new InvalidArgumentException('invalid_photos');
        $decoded=[];$hashes=[];
        foreach($photos as $photo){
            if(!is_string($photo)||strlen($photo)>2000000)throw new InvalidArgumentException('photo_too_large');
            $bytes=base64_decode($photo,true);
            if(!is_string($bytes)||strlen($bytes)<1||strlen($bytes)>self::MAX_PHOTO_BYTES||base64_encode($bytes)!==$photo)
                throw new InvalidArgumentException('invalid_photo_encoding');
            $decoded[]=$bytes;$hashes[]=hash('sha256',$bytes);
        }
        $documents=array_key_exists('documents',$input)?$input['documents']:[];
        if(!is_array($documents)||!array_is_list($documents)||count($documents)>1||count($documents)+count($decoded)>2)
            throw new InvalidArgumentException('invalid_documents');
        $files=[];$fileHashes=[];
        foreach($documents as $document){
            if(!is_array($document)||count($document)!==2||!isset($document['filename'],$document['base64']))
                throw new InvalidArgumentException('invalid_document');
            $name=self::text($document['filename'],200);
            if(trim($name)!==$name||preg_match('~[\\\\/]~u',$name)||preg_match('/[\\x00-\\x1F\\x7F]/',$name)
                ||!str_ends_with(strtolower($name),'.pdf'))throw new InvalidArgumentException('invalid_filename');
            $encoded=$document['base64'];
            if(!is_string($encoded)||strlen($encoded)>4000000)throw new InvalidArgumentException('document_too_large');
            $bytes=base64_decode($encoded,true);
            if(!is_string($bytes)||strlen($bytes)>self::MAX_PDF_BYTES||base64_encode($bytes)!==$encoded
                ||!str_starts_with($bytes,'%PDF-')||!str_contains(substr($bytes,-1024),'%%EOF')
                ||(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes)!=='application/pdf')
                throw new InvalidArgumentException('invalid_pdf');
            $files[]=['filename'=>$name,'bytes'=>$bytes];
            $fileHashes[]=['filename'=>$name,'sha256'=>hash('sha256',$bytes)];
        }
        // Deliberately attached voice note, not a transcription or an external AI request.
        $voice=null;
        if(array_key_exists('voice',$input)){
            if(!is_string($input['voice'])||count($decoded)+count($files)>=2)
                throw new InvalidArgumentException('invalid_voice_attachment');
            require_once __DIR__.'/OnSiteEmployeeLanguageClient.php';
            $validated=OnSiteEmployeeLanguageClient::wave($input['voice']);
            $voice=base64_decode($validated,true);
            if(!is_string($voice))throw new InvalidArgumentException('invalid_voice_attachment');
        }
        $text=self::text($input['original_text'],8000,true);
        if(trim($text)===''&&$decoded===[]&&$files===[]&&$voice===null&&$material===null)throw new InvalidArgumentException('empty_report');
        $data=['event_id'=>self::event($input['event_id']),'project_id'=>self::id($input['project_id']),
            'wbs_node_id'=>$node,'release_revision'=>$rev,'kind'=>$kind,'source_language'=>self::language($input['source_language']),
            'original_text'=>$text,'material_request'=>$material,'photo_hashes'=>$hashes,'photos'=>$decoded];
        if($files!==[]){$data['document_hashes']=$fileHashes;$data['documents']=$files;}
        if($voice!==null){$data['voice_sha256']=hash('sha256',$voice);$data['voice']=$voice;}
        return $data;
    }
    /** Re-encode validated raster photos. No filenames, EXIF, GPS, or raw upload stored. */
    private function storePhoto(string $bytes): array {
        if(!function_exists('imagecreatefromstring'))throw new RuntimeException('photo_processing_unavailable');
        $info=@getimagesizefromstring($bytes);
        if(!is_array($info)||!in_array($info[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG],true)
            ||min($info[0],$info[1])<1||max($info[0],$info[1])>5000||$info[0]*$info[1]>8000000)
            throw new InvalidArgumentException('invalid_photo_dimensions_or_type');
        $source=@imagecreatefromstring($bytes);
        if($source===false)throw new InvalidArgumentException('invalid_photo');
        $scale=min(1.0,1600/max($info[0],$info[1]));
        $width=max(1,(int)round($info[0]*$scale));$height=max(1,(int)round($info[1]*$scale));
        $target=imagecreatetruecolor($width,$height);
        if($target===false){imagedestroy($source);throw new RuntimeException('photo_allocation_failed');}
        $tmp=null;
        try{
            imagefill($target,0,0,imagecolorallocate($target,255,255,255));
            if(!imagecopyresampled($target,$source,0,0,0,0,$width,$height,$info[0],$info[1]))throw new RuntimeException('photo_resize_failed');
            $tmp=tempnam(sys_get_temp_dir(),'onsite-report-');
            if(!is_string($tmp)||!chmod($tmp,0600)||!imagejpeg($target,$tmp,85)||filesize($tmp)<1)
                throw new RuntimeException('photo_encode_failed');
            return $this->storage->put($tmp);
        }finally{
            imagedestroy($source);imagedestroy($target);
            if(is_string($tmp))@unlink($tmp);
        }
    }

    /** Original validated attachment bytes are private, immutable and never executed. */
    private function storeAttachment(string $bytes): array {
        $tmp=tempnam(sys_get_temp_dir(),'onsite-attachment-');
        if(!is_string($tmp))throw new RuntimeException('document_temp_failed');
        try {
            if(!chmod($tmp,0600)||file_put_contents($tmp,$bytes)!==strlen($bytes))
                throw new RuntimeException('document_write_failed');
            return $this->storage->put($tmp);
        }finally{@unlink($tmp);}
    }

    /** Device token determines the person. A retry of the same accepted event is idempotent. */
    public function submit(string $token,array $input): array {
        $data=self::input($input);$photos=$data['photos'];$documents=$data['documents']??[];$voice=$data['voice']??null;unset($data['photos'],$data['documents'],$data['voice']);
        $hash=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        $project=$data['project_id'];$event=$data['event_id'];$node=$data['wbs_node_id'];$rev=$data['release_revision'];
        $this->db->beginTransaction();
        try{
            // Same initial WBS lock as package release/acknowledgement.
            if($node!==null)$this->one('SELECT id FROM office_project_wbs_nodes WHERE project_id=? AND id=? FOR UPDATE',[$project,$node]);
            $person=(new OnSiteDeviceTokenRepository($this->db))->resolveEmployee($token,true);
            if($person===null)throw new DomainException('device_not_linked');
            if(!$this->one('SELECT person_id FROM office_inzet_project_team WHERE project_id=? AND person_id=? FOR UPDATE',[$project,$person]))
                throw new DomainException('project_not_assigned');
            $existing=$this->one('SELECT person_id,project_id,payload_sha256,received_at FROM office_onsite_project_reports WHERE event_id=? FOR UPDATE',[$event]);
            if($existing){
                if((string)$existing['person_id']!==$person||(int)$existing['project_id']!==$project||!hash_equals($existing['payload_sha256'],$hash))
                    throw new DomainException('event_conflict');
                $this->db->commit();return ['event_id'=>$event,'received_at'=>$existing['received_at'],'duplicate'=>true];
            }
            if($node!==null&&!$this->one('SELECT r.release_revision FROM office_onsite_package_releases r
                JOIN office_onsite_package_recipients a ON a.project_id=r.project_id AND a.wbs_node_id=r.wbs_node_id AND a.release_revision=r.release_revision
                JOIN office_project_wbs_nodes n ON n.project_id=r.project_id AND n.id=r.wbs_node_id AND n.revision=r.wbs_revision
                WHERE r.project_id=? AND r.wbs_node_id=? AND r.release_revision=? AND a.person_id=?
                AND NOT EXISTS(SELECT 1 FROM office_onsite_package_releases newer WHERE newer.project_id=r.project_id
                    AND newer.wbs_node_id=r.wbs_node_id AND newer.release_revision>r.release_revision) FOR UPDATE',[$project,$node,$rev,$person]))
                throw new DomainException('package_not_assigned');
            $recent=$this->execute('SELECT COUNT(*) FROM office_onsite_project_reports WHERE person_id=? AND received_at>=UTC_TIMESTAMP()-INTERVAL 1 HOUR',[$person])->fetchColumn();
            if((int)$recent>=30)throw new DomainException('report_rate_limit');
            $this->execute('INSERT INTO office_onsite_project_reports(event_id,project_id,person_id,wbs_node_id,release_revision,kind,
                source_language,original_text,material_request_json,payload_sha256,received_at) VALUES(?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
                [$event,$project,$person,$node,$rev,$data['kind'],$data['source_language'],$data['original_text'],
                    $data['material_request']===null?null:json_encode($data['material_request'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$hash]);
            $registry=new OfficeDocumentRegistry($this->db);
            foreach($photos as $i=>$bytes){
                $stored=$this->storePhoto($bytes);$position=$i+1;
                $id=$registry->register($stored,'OnSite projectfoto '.$position,'onsite-'.$event.'-'.$position.'.jpg','image/jpeg','onsite_project_report',$event.':'.$position);
                $registry->attachContext($id,'project',(string)$project,'origin');
                $original=$this->one('SELECT original_id FROM office_documents WHERE id=?',[$id]);
                $this->execute('INSERT INTO office_onsite_report_documents(event_id,position,document_id,original_id) VALUES(?,?,?,?)',[$event,$position,$id,$original['original_id']]);
            }
            foreach($documents as $i=>$document){
                $position=count($photos)+$i+1;
                $stored=$this->storeAttachment($document['bytes']);
                $id=$registry->register($stored,$document['filename'],$document['filename'],'application/pdf','onsite_project_report',$event.':'.$position);
                $registry->attachContext($id,'project',(string)$project,'origin');
                $original=$this->one('SELECT original_id FROM office_documents WHERE id=?',[$id]);
                $this->execute('INSERT INTO office_onsite_report_documents(event_id,position,document_id,original_id) VALUES(?,?,?,?)',[$event,$position,$id,$original['original_id']]);
            }
            if($voice!==null){
                $position=count($photos)+count($documents)+1;
                $stored=$this->storeAttachment($voice);
                $id=$registry->register($stored,'OnSite spraakopname','onsite-'.$event.'.wav','audio/wav','onsite_project_report',$event.':'.$position);
                $registry->attachContext($id,'project',(string)$project,'origin');
                $original=$this->one('SELECT original_id FROM office_documents WHERE id=?',[$id]);
                $this->execute('INSERT INTO office_onsite_report_documents(event_id,position,document_id,original_id) VALUES(?,?,?,?)',[$event,$position,$id,$original['original_id']]);
            }
            $receipt=$this->one('SELECT received_at FROM office_onsite_project_reports WHERE event_id=?',[$event]);
            $this->db->commit();
            // The original receipt is final before optional, separately gated language work.
            try{
                require_once __DIR__.'/OnSiteAutomaticLanguage.php';
                (new OnSiteAutomaticLanguage($this->db))->queueReport($event,trim($data['original_text'])!=='',$voice!==null);
            }catch(\Throwable){error_log('OnSite automatic language: report projection unavailable');}
            return ['event_id'=>$event,'received_at'=>$receipt['received_at'],'duplicate'=>false];
        }catch(\Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();
            // The immutable file store can retain an unreferenced blob after DB
            // rollback. Do not delete a hash potentially shared by another document.
            throw $error;
        }
    }

    /** Personal receipts, never other employees' reports, and only current projects. */
    public function forDevice(string $token): array {
        $person=(new OnSiteDeviceTokenRepository($this->db))->resolveEmployee($token);
        if($person===null)throw new DomainException('device_not_linked');
        return $this->execute('SELECT r.event_id,CAST(r.project_id AS CHAR) AS project_id,CAST(r.wbs_node_id AS CHAR) AS wbs_node_id,
            r.release_revision,r.kind,r.received_at,r.reviewed_at
            FROM office_onsite_project_reports r JOIN office_inzet_project_team t ON t.project_id=r.project_id AND t.person_id=r.person_id
            WHERE r.person_id=? ORDER BY r.received_at DESC,r.event_id DESC LIMIT 100',[$person])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Bounded project overview: no attachments, translations or review mutations. */
    public function overviewForManager(int $operator,int $project): array {
        $this->requireManager($operator,$project);
        return $this->execute('SELECT r.event_id,r.kind,r.received_at,p.display_name
            FROM office_onsite_project_reports r JOIN office_inzet_people p ON p.id=r.person_id
            WHERE r.project_id=? AND r.reviewed_at IS NULL
            ORDER BY r.received_at DESC,r.event_id DESC LIMIT 6',[$project])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Categories refer to the same event, including after a voice translation arrives. */
    public static function categories(array $row): array {
        $parts = [$row['original_text']];
        foreach ($row['automatic_language'] ?? [] as $projection) {
            if ($projection['status'] === 'translated') {
                $parts[] = $projection['translated_text'] ?? '';
                $parts[] = $projection['transcript'] ?? '';
            }
        }
        $message = implode("\n", $parts);
        $patterns = [
            'progress' => '/\b(geplaatst|gemonteerd|geschilderd|aangebracht|gestart)\b/iu',
            'question' => '/\?|\b(hoeveel|wanneer|mogen we|kunnen we)\b/iu',
            'defect' => '/\b(gebarsten|gebroken|beschadigd|kapot|lekkage|defect)\b/iu',
            'safety' => '/\b(onveilig|gevaarlijk|valgevaar|steigerleuning|veiligheidsmelding)\b/iu',
            'material_request' => '/\b(nodig|bijbestellen|nabestellen|materiaaltekort)\b/iu',
            'ready' => '/\b(afgerond|opgeleverd|gereed|klaar)\b/iu',
        ];
        $categories = $row['kind'] === 'progress' ? [] : [$row['kind']];
        foreach ($patterns as $category => $pattern) {
            if (preg_match($pattern, $message) && !in_array($category, $categories, true)) {
                $categories[] = $category;
            }
        }
        return $categories ?: ['review'];
    }

    public function forManager(int $operator,int $project): array {
        $this->requireManager($operator,$project);
        $rows=$this->execute('SELECT r.event_id,r.kind,r.original_text,r.source_language,r.material_request_json,r.received_at,
            r.wbs_node_id,r.release_revision,r.reviewed_at,r.review_note,p.display_name,n.code AS package_code
            FROM office_onsite_project_reports r JOIN office_inzet_people p ON p.id=r.person_id
            LEFT JOIN office_project_wbs_nodes n ON n.project_id=r.project_id AND n.id=r.wbs_node_id
            WHERE r.project_id=? ORDER BY (r.reviewed_at IS NOT NULL),r.received_at DESC,r.event_id DESC LIMIT 100',[$project])->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as &$row){
            $row['material_request']=$row['material_request_json']===null?null:json_decode($row['material_request_json'],true,16,JSON_THROW_ON_ERROR);
            unset($row['material_request_json']);
            $attachments=$this->execute('SELECT a.position,a.document_id,d.original_filename,d.mime_type FROM office_onsite_report_documents a
                JOIN office_documents d ON d.id=a.document_id AND d.original_id=a.original_id
                WHERE a.event_id=? ORDER BY a.position',[$row['event_id']])->fetchAll(PDO::FETCH_ASSOC);
            $row['photos']=array_values(array_filter($attachments,static fn($a)=>$a['mime_type']==='image/jpeg'));
            $row['documents']=array_values(array_filter($attachments,static fn($a)=>$a['mime_type']==='application/pdf'));
            $row['voice']=array_values(array_filter($attachments,static fn($a)=>$a['mime_type']==='audio/wav'));
            try{
                require_once __DIR__.'/OnSiteAutomaticLanguage.php';
                $row['automatic_language']=(new OnSiteAutomaticLanguage($this->db))->forReport($row['event_id']);
            }catch(\Throwable){$row['automatic_language']=[];}
            $row['categories']=self::categories($row);
        }
        unset($row);return $rows;
    }
    /** Human acknowledgement is not financial, quality or completion approval. */
    public function review(int $operator,int $project,string $event,string $note): void {
        $this->requireManager($operator,$project);$event=self::event($event);$note=self::text($note,2000);
        $q=$this->execute("UPDATE office_onsite_project_reports r
            JOIN office_project_memberships m ON m.project_id=r.project_id AND m.operator_id=? AND m.permission='manage'
            JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
            SET r.reviewed_by=?,r.reviewed_at=UTC_TIMESTAMP(),r.review_note=?
            WHERE r.project_id=? AND r.event_id=? AND r.reviewed_at IS NULL",[$operator,$operator,$note,$project,$event]);
        if($q->rowCount()!==1)throw new DomainException('report_not_found_or_reviewed');
    }
    public function managerPhoto(int $operator,int $project,string $event,int $document): array {
        $file=$this->managerAttachment($operator,$project,$event,$document);
        if($file['mime_type']!=='image/jpeg')throw new DomainException('report_photo_not_found');
        return $file;
    }
    public function managerAttachment(int $operator,int $project,string $event,int $document): array {
        $this->requireManager($operator,$project);$event=self::event($event);
        if(!$this->one('SELECT d.document_id FROM office_onsite_report_documents d
            JOIN office_onsite_project_reports r ON r.event_id=d.event_id
            JOIN office_documents doc ON doc.id=d.document_id AND doc.original_id=d.original_id
            WHERE r.project_id=? AND r.event_id=? AND d.document_id=?',[$project,$event,$document]))
            throw new DomainException('report_attachment_not_found');
        return (new \Brebo\Office\Documents\OfficeProjectDocumentService($this->db,$this->storage,new OfficeDocumentRegistry($this->db),
            new OfficeNativeProjectAccess($this->db)))->authorizedDownload($operator,$project,$document);
    }
    /** Single bounded HTTP byte range for an already authorized PCM attachment. */
    public static function voiceByteRange(string $header,int $size): ?array {
        if($size<6444||$size>960044||!preg_match('/^bytes=([0-9]{0,18})-([0-9]{0,18})$/D',$header,$m)
            ||($m[1]===''&&$m[2]===''))return null;
        if($m[1]===''){
            $suffix=(int)$m[2];
            return $suffix>0?[max(0,$size-$suffix),$size-1]:null;
        }
        $start=(int)$m[1];$end=$m[2]===''?$size-1:min((int)$m[2],$size-1);
        return $start<$size&&$end>=$start?[$start,$end]:null;
    }
    private function requireManager(int $operator,int $project): void {
        if(!(new OfficeNativeProjectAccess($this->db))->canManage($operator,$project))throw new DomainException('project_manage_denied');
    }
    private function execute(string $sql,array $args): \PDOStatement {$q=$this->db->prepare($sql);$q->execute($args);return $q;}
    private function one(string $sql,array $args): array|false {return $this->execute($sql,$args)->fetch(PDO::FETCH_ASSOC);}
}
