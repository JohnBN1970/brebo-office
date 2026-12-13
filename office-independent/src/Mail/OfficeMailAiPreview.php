<?php
declare(strict_types=1);

namespace Brebo\Office\Mail;

use Brebo\Office\Documents\OfficeAiProposalClient;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use Brebo\Office\Finance\OfficeInvoiceExtractionProposal;
use Brebo\Office\Finance\OfficeInvoiceSourceFields;
use Brebo\Office\Materials\MaterialManagedExtraction;
use Closure;
use DomainException;
use PDO;
use RuntimeException;

require_once __DIR__.'/OfficeMailCommercialProposal.php';
require_once __DIR__.'/OfficeMailPdfLayout.php';
require_once dirname(__DIR__).'/Documents/OfficeAiProposalClient.php';
require_once dirname(__DIR__).'/Documents/OfficePrivateFileStorage.php';
require_once dirname(__DIR__).'/Finance/OfficeInvoiceExtractionProposal.php';
require_once dirname(__DIR__).'/Finance/OfficeInvoiceSourceFields.php';
require_once dirname(__DIR__).'/Materials/MaterialManagedExtraction.php';

/** Read-only, explicitly selected commercial mail proposal. No automatic mail scan or write. */
final class OfficeMailAiPreview
{
    private const MAX_PDF_BYTES=10485760;
    private const ACCESS="b.active=1 AND b.mailbox_type='functional'
      AND COALESCE(r.module_key,'nieuw')<>'prive'
      AND EXISTS (SELECT 1 FROM office_mail_mailbox_access a
        JOIN office_operator_accounts o ON o.id=a.operator_id AND o.active=1
        WHERE a.mailbox_id=b.id AND a.operator_id=:operator AND a.can_read=1)";

    public function __construct(private readonly PDO $db,private readonly ?Closure $propose=null,private readonly ?Closure $extract=null,private readonly ?Closure $localLayout=null) {}

    public static function available(): bool
    {
        if (getenv('OFFICE_BASE_PATH')!=='/office-test') return false;
        foreach (['OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED','OFFICE_MAIL_BOARD_SCHEMA_VERIFIED',
            'OFFICE_TEST_AI_PROPOSALS_ENABLED','OFFICE_TEST_AI_MAIL_ENABLED','OFFICE_TEST_AI_MAIL_PRIVACY_VERIFIED'] as $flag) {
            if (getenv($flag)!=='enabled') return false;
        }
        return true;
    }

    public static function pdfEnabled(): bool
    {
        return self::available() && getenv('OFFICE_TEST_AI_MAIL_PDF_ENABLED')==='enabled';
    }

    public function preview(string $actor,int $messageId,?int $attachmentId,bool $confirmed): array
    {
        if (!self::available() || !$confirmed || $messageId<1
            || !preg_match('/^[1-9][0-9]{0,18}$/D',$actor)
            || ($attachmentId!==null && ($attachmentId<1 || !self::pdfEnabled()))) {
            throw new DomainException('mail_ai_not_authorized');
        }
        $message=$this->message($actor,$messageId);
        $attachment=null;
        $attachmentHash=null;
        $pdfText='';
        $bytes=null;
        $pdfCut=false;
        if ($attachmentId!==null) {
            $attachment=$this->attachment($actor,$messageId,$attachmentId);
            $attachmentHash=(string)$attachment['sha256'];
            $size=(int)$attachment['byte_size'];
            if ($attachment['content_type']!=='application/pdf' || $size<5 || $size>self::MAX_PDF_BYTES
                || !preg_match('/^[a-f0-9]{64}$/D',$attachmentHash)) {
                throw new DomainException('mail_ai_pdf_not_authorized');
            }
            $root=getenv('OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT');
            if (!is_string($root) || $root==='') throw new RuntimeException('mail_ai_storage_unavailable');
            $path=(new OfficePrivateFileStorage($root))->authorizedPath((string)$attachment['private_storage_key']);
            $bytes=file_get_contents($path,false,null,0,self::MAX_PDF_BYTES+1);
            if (!is_string($bytes) || strlen($bytes)!==$size || !str_starts_with($bytes,'%PDF-')
                || !hash_equals($attachmentHash,hash('sha256',$bytes))) {
                throw new RuntimeException('mail_ai_pdf_integrity_failed');
            }
            $this->assertUnchanged($actor,$messageId,$message,$attachmentId,$attachment);
            // Reuse the existing managed extraction transport, not a second file service.
            $extract=$this->extract ?? MaterialManagedExtraction::fromEnvironment();
            if ($extract===null) throw new RuntimeException('mail_ai_pdf_extractor_unavailable');
            $extracted=$extract($bytes,'application/pdf','mail-document.pdf');
            if (!is_array($extracted) || ($extracted['status']??null)!=='extracted' || !is_string($extracted['text']??null)) {
                throw new RuntimeException('mail_ai_pdf_extraction_failed');
            }
            // The signed provider contract forbids form-feed control bytes. Preserve
            // page breaks as explicit separators BEFORE whitespace normalization,
            // so financial labels never acquire values from the following page.
            if(!preg_match('/\S/u',$extracted['text']))throw new RuntimeException('mail_ai_pdf_text_missing');
            $pdfText=self::bounded(str_replace("\f","\n".OfficeInvoiceSourceFields::PDF_PAGE_BREAK."\n",$extracted['text']),8000,$pdfCut);
            if (trim($pdfText)==='') throw new RuntimeException('mail_ai_pdf_text_missing');
        }
        $mailCut=false;
        $subject=self::bounded((string)$message['subject'],1500,$mailCut);
        $body=self::bounded((string)$message['body_text'],$attachmentId===null?9500:2200,$mailCut);
        if (trim($subject.$body.$pdfText)==='') throw new RuntimeException('mail_ai_source_empty');
        $sourceText="Onderwerp:\n".$subject."\n\nBericht:\n".$body;
        if ($attachmentId!==null) $sourceText.="\n\nGeselecteerde PDF-tekst:\n".$pdfText;
        if (strlen($sourceText)>12000) throw new RuntimeException('mail_ai_source_limit');
        $source=['actorId'=>$actor,'messageId'=>(string)$messageId,'sourceSha256'=>hash('sha256',$sourceText),
            'attachmentSha256'=>$attachmentHash,'sourceTruncated'=>$mailCut||$pdfCut];
        $payload=['kind'=>'mail_read']+$source+['business_review_confirmed'=>true,'sourceText'=>$sourceText];

        $this->assertUnchanged($actor,$messageId,$message,$attachmentId,$attachment);
        $propose=$this->propose ?? static fn(array $p):array=>OfficeAiProposalClient::proposeMailRead($p);
        $response=$propose($payload);
        $this->assertUnchanged($actor,$messageId,$message,$attachmentId,$attachment);
        if (!is_array($response)) throw new RuntimeException('mail_ai_invalid_proposal');
        $observation=$response['mailObservation']??null;
        $bound=$response['source']??null;
        if (!is_array($observation) || count($observation)!==5
            || !is_array($bound) || count($bound)!==count($source)
            || ($response['humanReviewRequired']??null)!==true || ($response['suggestedTools']??null)!==[]
            || ($observation['human_review_required']??null)!==true
            || !is_string($observation['summary']??null) || trim($observation['summary'])==='' || strlen($observation['summary'])>4000
            || !mb_check_encoding($observation['summary'],'UTF-8') || ($response['text']??null)!==$observation['summary']
            || !array_key_exists('evidence',$observation)
            || !is_string($observation['intent']??null)
            || !(is_int($observation['confidence']??null)||is_float($observation['confidence']??null))) {
            throw new RuntimeException('mail_ai_invalid_proposal');
        }
        foreach ($source as $key=>$value) {
            if (!array_key_exists($key,$bound) || $bound[$key]!==$value) throw new RuntimeException('mail_ai_stale_source');
        }
        $evidence=$observation['evidence'];
        if (($observation['intent']!=='other'&&$evidence===null)
            || ($evidence!==null && (!is_string($evidence)||trim($evidence)===''||strlen($evidence)>1600||!str_contains($sourceText,$evidence)))) {
            throw new RuntimeException('mail_ai_evidence_not_in_source');
        }
        $proposal=OfficeMailCommercialProposal::prepare([
            'message_id'=>(string)$messageId,'intent'=>$observation['intent'],'confidence'=>$observation['confidence'],
        ]);
        $invoice=[];$invoiceWarnings=[];$numberSource=null;
        if ($proposal['intent']==='invoice') {
            if ($attachmentId===null?$mailCut:$pdfCut) {
                $invoiceWarnings[]='Factuurbron begrensd; volledige factuurgegevens niet beoordeeld.';
            } else {
                $financialSource=$attachmentId===null?$subject."\n".$body:$pdfText;
                if (array_key_exists('invoiceFields',$response)) {
                    $review=OfficeInvoiceSourceFields::review($response['invoiceFields'],$financialSource);
                    $invoice=$review['fields'];$invoiceWarnings=$review['warnings'];
                    // Only a missing number, never replace an accepted field or resolve a conflict by guessing.
                    $candidates=$response['invoiceFields'];
                    if($attachmentId!==null&&is_string($bytes)&&!isset($invoice['invoice_number'])
                        &&is_array($candidates)&&count($candidates)===7&&array_key_exists('invoice_number',$candidates)
                        &&!in_array('Factuurvoorstel niet volledig volgens het broncontract.',$invoiceWarnings,true)
                        &&!in_array('Tegenstrijdige factuurnummers; controleer het origineel.',$invoiceWarnings,true)){
                        $this->assertUnchanged($actor,$messageId,$message,$attachmentId,$attachment);
                        $layout=$this->localLayout??static fn(string $pdf):?string=>OfficeMailPdfLayout::extract($pdf);
                        $local=$layout($bytes);
                        if(is_string($local)&&strlen($local)<65536&&mb_check_encoding($local,'UTF-8')){
                            $number=OfficeInvoiceSourceFields::labelledInvoiceNumber($local);
                            $candidate=$candidates['invoice_number'];
                            if($number!==null&&($candidate===null||(is_array($candidate)&&($candidate['value']??null)===$number['value']))){
                                $invoice['invoice_number']=$number;
                                $numberSource=['kind'=>'local_pdf_layout','sourceSha256'=>hash('sha256',$local),'attachmentSha256'=>$attachmentHash];
                            }
                        }
                    }
                } else {
                    $invoice=OfficeInvoiceExtractionProposal::fromText($financialSource);
                    $invoiceWarnings[]='Beperkte herkenning via de bestaande tekstparser; totalen en bronvelden handmatig controleren.';
                }
            }
        }
        // The extra layout text stays local. Recheck ACL and original identity after the subprocess.
        $this->assertUnchanged($actor,$messageId,$message,$attachmentId,$attachment);
        unset($bytes);
        $reviewText=$attachmentId!==null&&$proposal['intent']==='invoice'&&!isset($invoice['invoice_number'])?$pdfText:null;
        return ['source'=>$source,'summary'=>$observation['summary'],'evidence'=>$evidence,
            'commercial'=>$proposal,'invoice'=>$invoice,'invoice_warnings'=>$invoiceWarnings,'attachment_id'=>$attachmentId,
            'invoice_number_source'=>$numberSource,'pdf_review_text'=>$reviewText];
    }

    private function message(string $actor,int $id): array
    {
        $q=$this->db->prepare("SELECT m.id,m.mailbox_id,m.subject,SUBSTR(m.body_text,1,12001) AS body_text
          FROM office_mail_messages m JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
          LEFT JOIN office_mail_board_routes r ON r.message_id=m.id
          WHERE m.id=:message AND ".self::ACCESS." LIMIT 1");
        $q->execute([':message'=>$id,':operator'=>$actor]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new DomainException('mail_ai_message_not_authorized');
        return $row;
    }

    private function attachment(string $actor,int $id,int $attachment): array
    {
        $q=$this->db->prepare("SELECT att.id,att.content_type,att.byte_size,att.sha256,att.private_storage_key
          FROM office_mail_attachments att JOIN office_mail_messages m ON m.id=att.message_id
          JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
          LEFT JOIN office_mail_board_routes r ON r.message_id=m.id
          WHERE m.id=:message AND att.id=:attachment AND ".self::ACCESS." LIMIT 1");
        $q->execute([':message'=>$id,':attachment'=>$attachment,':operator'=>$actor]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new DomainException('mail_ai_attachment_not_authorized');
        return $row;
    }

    private function assertUnchanged(string $actor,int $id,array $message,?int $attachmentId,?array $attachment): void
    {
        if (!self::available() || ($attachmentId!==null&&!self::pdfEnabled())
            || $this->message($actor,$id)!==$message
            || ($attachmentId!==null && $this->attachment($actor,$id,$attachmentId)!==$attachment)) {
            throw new DomainException('mail_ai_source_or_access_changed');
        }
    }

    private static function bounded(string $text,int $limit,bool &$cut): string
    {
        if (!mb_check_encoding($text,'UTF-8')) throw new RuntimeException('mail_ai_invalid_utf8');
        $text=str_replace(["\r\n","\r"],"\n",$text);
        $clean=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u',' ',$text);
        if (!is_string($clean)) throw new RuntimeException('mail_ai_text_unavailable');
        $clean=preg_replace('/(?:\n[ \t]*){3,}/u',"\n\n",$clean)??$clean;
        if (strlen($clean)>$limit) { $cut=true; $clean=mb_strcut($clean,0,$limit,'UTF-8'); }
        return $clean;
    }
}
