<?php
declare(strict_types=1);

namespace Brebo\Office\Crm;

use InvalidArgumentException;
use PDO;

/**
 * Read-only CRM relation candidates for a mail sender.
 * The caller must supply the existing CRM relation authorization policy.
 * An email match is a proposal, never permission to link or create records.
 */
final class OfficeCrmMailRelationCandidates
{
    public function __construct(private readonly PDO $db) {}

    /**
     * @param callable(string):bool $canViewRelation
     * @return list<array{id:string,display_name:string,email:string,reason:string}>
     */
    public function forSender(string $sender, callable $canViewRelation, int $limit = 10): array
    {
        if ($limit < 1 || $limit > 25 || strlen($sender) > 1000) {
            throw new InvalidArgumentException('invalid_crm_mail_candidate_query');
        }
        // Accept a plain address or a conventional display-name <address> header.
        $address = trim($sender);
        if (preg_match('/<([^<>]+)>/', $address, $matches) === 1) {
            $address = trim($matches[1]);
        }
        if (!filter_var($address, FILTER_VALIDATE_EMAIL) || strlen($address) > 254) {
            return [];
        }
        $address = strtolower($address);
        $stmt = $this->db->prepare("SELECT id,display_name,email
            FROM office_crm_relations
            WHERE status='active' AND LOWER(TRIM(email))=:email
            ORDER BY id DESC LIMIT 250");
        $stmt->execute([':email'=>$address]);
        $result=[];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id=(string)$row['id'];
            if (!$canViewRelation($id)) continue;
            $result[]=[
                'id'=>$id,
                'display_name'=>(string)$row['display_name'],
                'email'=>(string)$row['email'],
                'reason'=>'E-mailadres afzender komt overeen met CRM-relatie'
            ];
            if (count($result)>=$limit) break;
        }
        return $result;
    }

    /** One read-only recognition path for all visible functional mail, with or without attachments. */
    public static function enabled():bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            &&getenv('OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_TEST_CRM_ENABLED')==='enabled'
            &&getenv('OFFICE_CRM_AUTH_MODE')==='session_only'
            &&getenv('OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED')==='enabled';
    }

    /** Receipt processing is opt-in and shares the existing native CRM gates. */
    public static function receiptEnabled():bool
    {
        return self::enabled()&&getenv('OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED')==='enabled';
    }

    private static function mailbox(string $header):?array
    {
        $header=trim($header);
        if(strlen($header)>1000||preg_match('/[\x00-\x1f\x7f]/',$header))return null;
        $name='';$address=$header;
        if(preg_match('/^([^<>]*)<([^<>]+)>$/u',$header,$m)){
            $name=trim($m[1]," \t\"");$address=trim($m[2]);
        }
        // Some forwarded Outlook headers render Name [mailto:address].
        elseif(preg_match('/^(.{1,255})\s+\[mailto:([^\]\s]+)\]$/iu',$header,$m)){
            $name=trim($m[1]);$address=$m[2];
        }
        if(!filter_var($address,FILTER_VALIDATE_EMAIL)||strlen($address)>254)return null;
        if(!mb_check_encoding($name,'UTF-8')||mb_strlen($name)>255)$name='';
        return ['address'=>strtolower($address),'name'=>$name];
    }

    private static function envelope(string $sender,string $subject,string $body):array
    {
        $direct=self::mailbox($sender);
        $forwarded=preg_match('/^\s*(?:fw|fwd|wg|doorsturen|doorgestuurd)\s*:/iu',$subject)===1;
        $lines=preg_split('/\r\n|\n|\r/',substr($body,0,8192))?:[];
        $origins=[];$headerStart=null;
        foreach($lines as$i=>$line){
            if($i>160)break;
            if(preg_match('/^\s*[-_]{2,}\s*(?:forwarded message|original message|doorgestuurd bericht|oorspronkelijk bericht)\s*[-_]*\s*$/iu',$line)){
                $forwarded=true;$headerStart=$i+1;break;
            }
        }
        // A forwarded subject alone is not evidence of the original sender.
        // Look only at the first header block, not email addresses in signatures or quoted replies.
        if($forwarded){
            $start=$headerStart??0;$end=min(count($lines),$start+35);
            for($i=$start;$i<$end;$i++){
                if(!preg_match('/^\s*(?:from|van):\s*(.+)$/iu',$lines[$i],$m))continue;
                $candidate=self::mailbox($m[1]);
                if($candidate===null)continue;
                $near=implode("\n",array_slice($lines,$i+1,7));
                if($headerStart===null&&(!preg_match('/^\s*(?:sent|verzonden|date|datum):/imu',$near)
                    ||!preg_match('/^\s*(?:subject|onderwerp):/imu',$near)))continue;
                $origins[$candidate['address']]=$candidate;
            }
            return ['direct'=>$direct,'selected'=>count($origins)===1?array_values($origins)[0]:null,'forwarded'=>true];
        }
        return ['direct'=>$direct,'selected'=>$direct,'forwarded'=>false];
    }

    private static function domain(string $address):string
    {
        return substr(strrchr($address,'@')?:'',1);
    }

    private static function businessDomain(string $domain):bool
    {
        return $domain!==''&&!in_array($domain,[
            'gmail.com','googlemail.com','hotmail.com','hotmail.nl','outlook.com','outlook.nl',
            'live.com','live.nl','msn.com','yahoo.com','yahoo.nl','icloud.com','me.com',
            'proton.me','protonmail.com','gmx.com','gmx.de','aol.com','ziggo.nl','kpnmail.nl',
            'telenet.be','skynet.be','proximus.be','orange.fr','xs4all.nl','planet.nl'
        ],true);
    }

    /** @return array<int,array> Each result is bound to an authorized original mail ID.
     * Exact email/contact hits, name/domain hints and forwarded origins are kept distinct.
     * No mail, CRM or material records are written here.
     */
    public function forMessages(array $messageIds,string $actor,callable $canViewRelation):array
    {
        if(!self::enabled()||$actor===''||strlen($actor)>128)return [];
        $ids=array_values(array_unique(array_filter(array_map('intval',$messageIds),static fn(int $id):bool=>$id>0)));
        if($ids===[])return [];
        if(count($ids)>200)throw new InvalidArgumentException('mail_recognition_page_limit');
        $q=$this->db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1');
        $q->execute([$actor]);if(!$q->fetchColumn())return [];
        $in=implode(',',array_fill(0,count($ids),'?'));
        $q=$this->db->prepare("SELECT m.id,m.sender,m.subject,LEFT(COALESCE(m.body_text,''),8192) AS body_text,m.source_hash
            FROM office_mail_messages m JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
            WHERE m.id IN ($in) AND b.active=1 AND b.mailbox_type='functional'
            AND EXISTS(SELECT 1 FROM office_mail_mailbox_access x WHERE x.mailbox_id=b.id AND x.operator_id=? AND x.can_read=1)");
        $q->execute(array_merge($ids,[$actor]));
        $messages=$q->fetchAll(PDO::FETCH_ASSOC);
        $result=$this->recognize($messages,$canViewRelation);
        // Receipt evidence is historical. Never use its stored candidates to
        // authorize a relation action or replace the live CRM/ACL check.
        if(self::receiptEnabled()&&$result!==[]){
            try{
                $q=$this->db->prepare("SELECT m.id,m.crm_receipt_checked_at FROM office_mail_messages m
                    JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
                    WHERE m.id IN ($in) AND b.active=1 AND b.mailbox_type='functional'
                    AND EXISTS(SELECT 1 FROM office_mail_mailbox_access x WHERE x.mailbox_id=b.id AND x.operator_id=? AND x.can_read=1)
                    AND EXISTS(SELECT 1 FROM office_operator_accounts a WHERE a.id=? AND a.active=1)");
                $q->execute(array_merge($ids,[$actor,$actor]));
                foreach($q->fetchAll(PDO::FETCH_ASSOC)as$row){
                    $id=(int)$row['id'];if(isset($result[$id])&&is_string($row['crm_receipt_checked_at']))
                        $result[$id]['receipt_checked_at']=$row['crm_receipt_checked_at'];
                }
            }catch(\Throwable $error){error_log('office_mail_crm_receipt_evidence_unavailable: '.$error::class);}
        }
        return $result;
    }

    /**
     * Trusted CLI import only, scoped to one explicitly selected active
     * functional mailbox and its already persisted original. No impersonated
     * operator, no private mail, no action authorization, no writes here.
     */
    public function forIngestedMessage(int $mailbox,int $message):?array
    {
        if(PHP_SAPI!=='cli'||!self::receiptEnabled()||$mailbox<1||$message<1
            ||!in_array($this->db->query('SELECT DATABASE()')->fetchColumn(),['brebo_office_test','u213420663_office_test','office_material_import_test'],true))return null;
        $q=$this->db->prepare("SELECT m.id,m.sender,m.subject,LEFT(COALESCE(m.body_text,''),8192) AS body_text,m.source_hash
            FROM office_mail_messages m JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
            WHERE m.id=? AND m.mailbox_id=? AND b.active=1 AND b.mailbox_type='functional'");
        $q->execute([$message,$mailbox]);
        return $this->recognize($q->fetchAll(PDO::FETCH_ASSOC),static fn(string $id):bool=>true)[$message]??null;
    }

    /** The matching implementation is shared by the read-only UI and CLI intake. */
    private function recognize(array $messages,callable $canViewRelation):array
    {
        if($messages===[])return [];
        $internal=[];
        foreach($this->db->query("SELECT address FROM office_mail_mailboxes WHERE active=1 AND mailbox_type='functional'")->fetchAll(PDO::FETCH_COLUMN)as$a){
            $parsed=self::mailbox((string)$a);if($parsed!==null)$internal[self::domain($parsed['address'])]=true;
        }
        $envelopes=[];$addresses=[];$domains=[];$names=[];$tokens=[];
        foreach($messages as$m){
            $e=self::envelope((string)$m['sender'],(string)$m['subject'],(string)$m['body_text']);
            $e['source_hash']=(string)$m['source_hash'];$e['internal']=false;
            if($e['selected']!==null){
                $a=$e['selected']['address'];$d=self::domain($a);$n=mb_strtolower(trim($e['selected']['name']));
                $e['internal']=isset($internal[$d])&&self::businessDomain($d);
                $addresses[$a]=true;
                if(!$e['internal']){
                    if(self::businessDomain($d)){$domains[$d]=true;$token=explode('.',$d)[0];if(preg_match('/^[a-z0-9-]{4,63}$/D',$token))$tokens[$token]=true;}
                    if(mb_strlen($n)>=3)$names[$n]=true;
                }
            }
            $envelopes[(int)$m['id']]=$e;
        }
        $ph=static fn(array $a):string=>implode(',',array_fill(0,count($a),'?'));
        $conditions=[];$args=[];
        $add=static function(string $expression,array $values)use(&$conditions,&$args,$ph):void{
            if($values===[])return;
            $conditions[]=$expression.' IN ('.$ph($values).')';array_push($args,...$values);
        };
        $add('LOWER(TRIM(e.address))',array_keys($addresses));
        $add("SUBSTRING_INDEX(LOWER(TRIM(e.address)),'@',-1)",array_keys($domains));
        $add('LOWER(TRIM(r.display_name))',array_keys($names));
        $add("LOWER(TRIM(COALESCE(r.legal_name,'')))",array_keys($names));
        $add("SUBSTRING_INDEX(LOWER(TRIM(r.display_name)),' ',1)",array_keys($tokens));
        $rows=[];
        if($conditions!==[]){
            // Do not cap candidates per relation and accidentally hide ambiguity.
            // A global bound fails closed rather than pretending there was no match.
            $sql="SELECT DISTINCT r.id,r.display_name,r.legal_name,r.relation_kind,r.status,e.address,
                EXISTS(SELECT 1 FROM office_crm_relation_roles rr WHERE rr.relation_id=r.id AND rr.role_code='supplier') AS supplier
                FROM office_crm_relations r LEFT JOIN (
                    SELECT id AS relation_id,email AS address FROM office_crm_relations WHERE email IS NOT NULL AND email<>''
                    UNION ALL SELECT id,invoice_email FROM office_crm_relations WHERE invoice_email IS NOT NULL AND invoice_email<>''
                    UNION ALL SELECT id,offer_email FROM office_crm_relations WHERE offer_email IS NOT NULL AND offer_email<>''
                    UNION ALL SELECT l.relation_id,p.email FROM office_crm_relation_contacts l JOIN office_crm_contact_people p ON p.id=l.contact_id
                        WHERE p.status='active' AND p.email IS NOT NULL AND p.email<>''
                ) e ON e.relation_id=r.id WHERE ".implode(' OR ',$conditions)." LIMIT 10001";
            $q=$this->db->prepare($sql);$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($rows)>10000)throw new InvalidArgumentException('mail_recognition_candidate_limit');
        }
        $result=[];
        foreach($envelopes as$id=>$e){
            $candidates=[];$hiddenMatch=false;$selected=$e['selected'];$a=$selected['address']??'';$n=mb_strtolower(trim($selected['name']??''));
            $d=self::domain($a);$brand=explode('.',$d)[0];
            if($selected!==null&&!$e['internal'])foreach($rows as$r){
                $email=strtolower(trim((string)$r['address']));
                $exact=$email!==''&&$email===$a;
                $domain=$email!==''&&self::businessDomain($d)&&self::domain($email)===$d;
                $label=mb_strtolower(trim((string)$r['display_name']));
                $name=($n!==''&&($n===$label||$n===mb_strtolower(trim((string)$r['legal_name']))))
                    ||(self::businessDomain($d)&&strlen($brand)>=4&&explode(' ',$label)[0]===$brand);
                if(!$exact&&!$domain&&!$name)continue;
                $rid=(string)$r['id'];if(!$canViewRelation($rid)){$hiddenMatch=true;continue;}
                $score=$exact?3:($domain?2:1);
                if(isset($candidates[$rid])&&$candidates[$rid]['score']>=$score)continue;
                $candidates[$rid]=['id'=>$rid,'display_name'=>$r['display_name'],'email'=>$email,'status'=>$r['status'],
                    'supplier'=>(bool)$r['supplier'],'relation_kind'=>$r['relation_kind'],'score'=>$score,
                    'reason'=>$exact?'E-mailadres relatie of contactpersoon komt overeen':($domain?'Zakelijk e-maildomein komt overeen':'Naam of bedrijfsdomein geeft een mogelijke relatie')];
            }
            usort($candidates,static fn(array $a,array $b):int=>($b['score']<=>$a['score'])?:strcmp($a['display_name'],$b['display_name']));
            $exact=array_values(array_filter($candidates,static fn(array $c):bool=>$c['score']===3));
            $status='unknown';
            if($e['internal'])$status='internal';
            elseif($selected===null)$status='unverified';
            elseif(count($exact)===1&&!$hiddenMatch&&$exact[0]['status']==='active'&&!$e['forwarded'])$status=$exact[0]['supplier']?'known_supplier':'known_relation';
            elseif($candidates!==[]||$hiddenMatch)$status='review';
            elseif($e['forwarded'])$status='forwarded_unknown';
            $result[$id]=['status'=>$status,'sender'=>$e['direct']['address']??'','address'=>$a,'name'=>$selected['name']??'',
                'forwarded'=>$e['forwarded'],'source_hash'=>$e['source_hash'],'candidates'=>array_slice($candidates,0,25),
                'may_create'=>$selected!==null&&!$e['internal']&&!$hiddenMatch&&$candidates===[]];
        }
        return $result;
    }

    public static function label(array $recognition):string
    {
        return match($recognition['status']??''){
            'known_supplier'=>'Bekende leverancier',
            'known_relation'=>'Bekende CRM-relatie',
            'review'=>'Mogelijke CRM-relatie – controleren',
            'internal'=>'Interne afzender',
            'forwarded_unknown'=>'Doorgestuurde afzender – niet gevonden',
            'unknown'=>'Afzender niet gevonden in CRM',
            default=>'Afzender niet eenduidig',
        };
    }
}
