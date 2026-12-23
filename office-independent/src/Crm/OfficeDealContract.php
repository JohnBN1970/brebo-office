<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
use PDO;
use DomainException;
require_once __DIR__.'/OfficeDealMutationHistory.php';
require_once __DIR__.'/OfficeCrmOpportunityRepository.php';
require_once __DIR__.'/OfficeCrmFunnel.php';
require_once __DIR__.'/OfficeCrmDirectProjectAcceptance.php';

/** Versioned CRM terms. Confirmation is not proof of acceptance of an issued quotation. */
final class OfficeDealContract {
    public const PHASES=['prospect','opportunity','proposal','negotiation','onhold','won','lost'];
    public function __construct(private PDO $db){}
    public static function enabled(): bool {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            && getenv('OFFICE_CRM_DEAL_MUTATION_HISTORY_SCHEMA_VERIFIED')==='enabled'
            && getenv('OFFICE_CRM_DEAL_STAGE_HISTORY_SCHEMA_VERIFIED')==='enabled';
    }
    public function latest(int $id):array {
        $q=$this->db->prepare("SELECT new_value FROM office_crm_deal_mutation_history WHERE opportunity_id=? AND field_code='deal_contract' ORDER BY data_version DESC LIMIT 1");
        $q->execute([$id]);$raw=$q->fetchColumn();
        return $raw===false?[]:json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    }

    /** Verify that a pre-registered central Documents item belongs to both canonical CRM contexts. */
    public function requireRegisteredDocument(int $documentId,int $dealId,int $relationId): void {
        if ($documentId<1 || $dealId<1 || $relationId<1) throw new DomainException('Contractdocument ontbreekt.');
        $proof=$this->db->prepare("SELECT d.id FROM office_documents d
            JOIN office_document_contexts deal_context ON deal_context.document_id=d.id
                AND deal_context.context_type='opportunity' AND deal_context.context_id=?
                AND deal_context.relation_role='contractual'
            JOIN office_document_contexts organization_context ON organization_context.document_id=d.id
                AND organization_context.context_type='organization' AND organization_context.context_id=?
                AND organization_context.relation_role='contractual'
            WHERE d.id=? AND d.lifecycle_status='active' LIMIT 1");
        $proof->execute([(string)$dealId,(string)$relationId,$documentId]);
        if (!$proof->fetchColumn()) throw new DomainException('Contractdocument hoort niet bij deze deal en opdrachtgever.');
    }
    public static function recognize(string $text):array {
        $text=str_replace(["\r\n","\r","\u{00A0}"],["\n","\n"," "],$text);
        $result=[];
        $amountPatterns=[
            '/(?:aanneemsom|opdrachtsom|contractbedrag|opdrachtwaarde|totaal(?:bedrag)?)\s*(?:excl\.?\s*btw)?\s*[:=]?\s*(?:€|EUR)\s*([0-9][0-9.,]*)\s*(?:excl\.?\s*btw)?/iu',
            '/(?:aanneemsom|opdrachtsom|contractbedrag|opdrachtwaarde|totaal(?:bedrag)?)\s*[:=]?\s*([0-9][0-9.,]*)\s*(?:EUR|€)\s*(?:excl\.?\s*btw)?/iu',
        ];
        foreach($amountPatterns as $pattern){
            if(preg_match($pattern,$text,$match)===1){
                $raw=trim($match[1]);
                if(str_contains($raw,',')&&str_contains($raw,'.')){
                    $raw=strrpos($raw,',')>strrpos($raw,'.')?str_replace('.','',$raw):str_replace(',','',$raw);
                }elseif(str_contains($raw,',')){
                    $raw=str_replace(',','.',$raw);
                }
                if(preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$raw)===1)$result['amount']=$raw;
                break;
            }
        }
        $referencePatterns=[
            '/(?:contractnummer|contractnr\.?|opdrachtnummer|opdrachtnr\.?|referentie)\s*[:#=-]\s*([A-Z0-9][A-Z0-9_.\/-]{0,59})/iu',
        ];
        foreach($referencePatterns as $pattern){
            if(preg_match($pattern,$text,$match)===1){$result['reference']=trim($match[1]);break;}
        }
        foreach([
            'date'=>['contractdatum','datum overeenkomst','datum contract'],
            'start'=>['ingangsdatum','startdatum','aanvang werkzaamheden'],
            'end'=>['einddatum','einddatum overeenkomst','einde contract'],
        ] as $field=>$labels){
            foreach($labels as $label){
                $pattern='/(?:'.preg_quote($label,'/').')\s*[:=-]?\s*(\d{1,2}[-\/.]\d{1,2}[-\/.]\d{4}|\d{4}-\d{2}-\d{2})/iu';
                if(preg_match($pattern,$text,$match)===1){
                    $value=$match[1];
                    if(preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/D',$value,$date)===1){
                        $value=sprintf('%04d-%02d-%02d',(int)$date[3],(int)$date[2],(int)$date[1]);
                    }
                    if(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)===1
                        && checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4)))$result[$field]=$value;
                    break;
                }
            }
        }
        return $result;
    }
    public function suggestions(int $id,int $actor):array {
        if(getenv('OFFICE_TEST_MAIL_CONTEXT_LINKS_ENABLED')!=='enabled'||getenv('OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED')!=='enabled')return [];
        require_once __DIR__.'/../Mail/OfficeMailContextAccess.php';
        require_once __DIR__.'/../Mail/OfficeMailContextLinksRepository.php';
        $access=new \Brebo\Office\Mail\OfficeMailContextAccess($this->db);
        $ids=(new \Brebo\Office\Mail\OfficeMailContextLinksRepository($this->db))->forEntity('leads',$id,(string)$actor,[$access,'canAccessEntity'],[$access,'canReadMessage']);
        $q=$this->db->prepare("SELECT m.subject,LEFT(m.body_text,16000) AS body FROM office_mail_messages m JOIN office_mail_mailboxes b ON b.id=m.mailbox_id JOIN office_mail_context_links l ON l.message_id=m.id WHERE m.id=? AND b.mailbox_type='functional' AND b.active=1 AND l.module_key='leads' AND l.entity_id=? AND EXISTS(SELECT 1 FROM office_mail_mailbox_access x WHERE x.mailbox_id=b.id AND x.operator_id=? AND x.can_read=1)");
        $out=[];
        foreach(array_slice($ids,0,10) as $mid){
            $q->execute([$mid,$id,$actor]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if($row && ($proposal=self::recognize($row['subject']."\n".$row['body'])))$out[$mid]=$proposal;
        }
        return $out;
    }
    public function save(array $item,int $actor,array $post,?array $upload,bool $confirm,?int $registeredDocumentId=null):array {
        $id=(int)$item['id'];$rev=(int)$item['revision'];
        if(!self::enabled()||$actor<1||$id<1||$rev<1||($post['revision']??null)!==(string)$rev
            ||($item['currency']??'')!=='EUR'||!in_array($item['stage'],self::PHASES,true))throw new DomainException('Ververs de deal en controleer de valuta.');
        $data=[];
        foreach(['reference'=>100,'amount'=>18,'date'=>10,'start'=>10,'end'=>10,'terms'=>2000] as $key=>$max){
            $value=$post[$key]??'';
            if(!is_string($value)||strlen($value)>$max)throw new DomainException('Controleer de contractvelden.');
            $data[$key]=trim($value);
        }
        foreach(['date','start','end'] as $key){
            $v=$data[$key];
            if($v!==''&&(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v)||!checkdate((int)substr($v,5,2),(int)substr($v,8,2),(int)$v)))throw new DomainException('Ongeldige datum.');
        }
        if($data['start']!==''&&$data['end']!==''&&$data['end']<$data['start'])throw new DomainException('Controleer de looptijd.');
        if($data['amount']!=='' && OfficeCrmDirectProjectAcceptance::priceFromForm($data['amount'])===null)throw new DomainException('Gebruik een bedrag zonder duizendtallen.');
        if($confirm && (($post['confirmed']??null)!=='1'||$data['date']===''||!preg_match('/[1-9]/',$data['amount'])||(int)$item['relation_id']<1))
            throw new DomainException('Bevestig de opdrachtgever, datum en positieve opdrachtsom.');
        $data['confirmed']=$confirm;
        $write=function()use($id,$rev,$actor,$item,$upload,$registeredDocumentId,&$data){
            $old=$this->latest($id);
            if(!empty($old['confirmed']))throw new DomainException('Contract reeds bevestigd.');
            $data['relation_id']=(int)$item['relation_id'];
            if(isset($old['relation_id'])&&$old['relation_id']!==$data['relation_id'])throw new DomainException('Opdrachtgever is gewijzigd.');
            $data['document']=$old['document']??null;
            if ($registeredDocumentId !== null) {
                if ($registeredDocumentId < 1 || ($upload && ($upload['error']??null)!==UPLOAD_ERR_NO_FILE)) {
                    throw new DomainException('Gebruik één centraal geregistreerd contractdocument.');
                }
                $this->requireRegisteredDocument($registeredDocumentId,$id,(int)$item['relation_id']);
                $data['document']=$registeredDocumentId;
            }
            if($upload && ($upload['error']??null)!==UPLOAD_ERR_NO_FILE) throw new DomainException('Contractdocumenten moeten via de centrale Documenten-module worden geregistreerd.');
            (new OfficeDealMutationHistory($this->db))->record($id,$actor,$rev+1,['deal_contract'=>$old],['deal_contract'=>$data],'manual');
        };
        $from=$item['stored_stage']??$item['stage'];
        if($confirm){
            $ok=(new OfficeCrmOpportunityRepository($this->db))->transition($id,$from,'won',$actor,null,$item['stage'],$rev,$write);
            if(!$ok)throw new DomainException('Fase of revisie gewijzigd.');
        }else{
            $ownsTransaction=!$this->db->inTransaction();
            if($ownsTransaction)$this->db->beginTransaction();
            try{
                $q=$this->db->prepare("UPDATE office_crm_opportunities SET revision=revision+1 WHERE id=? AND revision=? AND stage=? AND EXISTS(SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1)");
                $q->execute([$id,$rev,$from,$actor]);
                if($q->rowCount()!==1)throw new DomainException('Controleer rechten en revisie.');
                $write();
                if($ownsTransaction)$this->db->commit();
            }catch(\Throwable $e){if($ownsTransaction&&$this->db->inTransaction())$this->db->rollBack();throw $e;}
        }
        return $data;
    }
}
