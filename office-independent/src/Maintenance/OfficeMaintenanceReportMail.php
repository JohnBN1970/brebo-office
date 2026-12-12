<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use PDO;
use RuntimeException;
use InvalidArgumentException;
use Brebo\Office\Mail\OfficeMailIssuedBuildingReportSource;
use Brebo\Office\Mail\OfficeMailBuildingReportEvidence;
use Brebo\Office\Mail\OfficeMailOutgoingPolicy;
use Brebo\Office\Mail\OfficeMailOutboundDeliveryRepository;
use Brebo\Office\Mail\OfficeMailOutboundDispatchService;
use Brebo\Office\Mail\OfficeMailPostfixTransportAdapter;

foreach(['OfficeMailIssuedBuildingReportSource','OfficeMailOutgoingPolicy','OfficeMailSendPreflight',
    'OfficeMailOutboundDeliveryRepository','OfficeMailOutboundDispatchService'] as $name)
    require_once dirname(__DIR__).'/Mail/'.$name.'.php';

/** Explicit report send from the issued report workspace. No automatic recipient. */
final class OfficeMaintenanceReportMail
{
    public function __construct(private readonly PDO $db){}

    public function context(string $actor,array $receipt,bool $current):array
    {
        $state=['enabled'=>false,'mailboxes'=>[],'history'=>[]];
        try{
            $source=new OfficeMailIssuedBuildingReportSource($this->db);
            $source->requireAccess($actor,(int)$receipt['building_id']);
            if(!OfficeMailBuildingReportEvidence::ready($this->db))return $state;
            $state['history']=(new OfficeMailBuildingReportEvidence($this->db))->history($actor,$receipt);
            if($current&&$source->available()&&(new OfficeMailOutboundDeliveryRepository($this->db))->schemaReady()){
                $state['mailboxes']=OfficeMailOutgoingPolicy::sendableMailboxes($this->db,$actor);
                $state['enabled']=$state['mailboxes']!==[];
            }
        }catch(\Throwable $error){error_log('report_mail_context_unavailable: '.$error::class);}
        return $state;
    }

    /** Test transports are injected only by server-side callers/fixtures. */
    public function handle(int $actor,int $building,string $report,array $post,string $csrf,?callable $transport=null):array
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$csrf)||!is_string($post['csrf']??null)||!hash_equals($csrf,$post['csrf']))
            return [403,['error'=>'invalid_csrf']];
        if(($post['approval_action']??null)!=='send_report'||($post['confirm_send']??null)!=='1')
            return [400,['error'=>'report_mail_confirmation_required']];
        $revision=filter_var($post['revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $mailbox=filter_var($post['mailbox_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!is_int($revision)||!is_int($mailbox))return [400,['error'=>'invalid_report_mail_identity']];
        foreach(['recipient','confirm_recipient','subject','body_text','snapshot_hash','pdf_hash'] as $field)
            if(!is_string($post[$field]??null))return [400,['error'=>'invalid_report_mail_request']];
        if(!hash_equals(mb_strtolower(trim($post['recipient'])),mb_strtolower(trim($post['confirm_recipient'])))
            ||strlen($post['body_text'])>12000)
            return [400,['error'=>'report_mail_recipient_confirmation_mismatch']];
        try{
            OfficeMailOutgoingPolicy::validateDraft($post['recipient'],$post['subject'],$post['body_text']);
            $source=new OfficeMailIssuedBuildingReportSource($this->db);
            if(!$source->available())return [404,['error'=>'report_mail_disabled']];
            $source->requireAccess((string)$actor,$building);
            if($transport===null)$transport=self::transport();
            $dispatch=new OfficeMailOutboundDispatchService($this->db,new OfficeMailOutboundDeliveryRepository($this->db));
            return [200,$dispatch->dispatchBuildingReport((string)$actor,$mailbox,$post['recipient'],$post['subject'],$post['body_text'],
                $building,$report,$revision,$post['snapshot_hash'],$post['pdf_hash'],$transport)];
        }catch(InvalidArgumentException $error){
            return [400,['error'=>'invalid_report_mail_request']];
        }catch(RuntimeException $error){
            $code=$error->getMessage();
            $status=match($code){
                'report_mail_access_denied','report_mail_sender_denied','approval_access_denied'=>403,
                'report_mail_disabled'=>404,
                'report_revision_changed','report_not_approved','report_not_issued','approved_snapshot_changed',
                'maintenance_pdf_archive_required','report_mail_already_reserved','report_mail_pdf_too_large'=>409,
                default=>503
            };
            return [$status,['error'=>$status===503?'report_mail_blocked_or_unknown':$code]];
        }catch(\Throwable $error){
            error_log('report_mail_failed: '.$error::class);
            return [503,['error'=>'report_mail_blocked_or_unknown']];
        }
    }

    private static function transport():callable
    {
        // Existing Office mail gateway; no new provider, credentials or executable selection.
        $root=dirname(__DIR__,2);
        $gateway=$root.'/packages/brebo-mail-gateway/src/';
        foreach([$root.'/src/Mail/OfficeMailPostfixTransportAdapter.php',
            $gateway.'Contract/SmtpTransportInterface.php',$gateway.'Contract/StdinCommandRunnerInterface.php',
            $gateway.'Infrastructure/NativeStdinCommandRunner.php',$gateway.'Infrastructure/PostfixSendmailTransport.php'] as $dependency){
            if(!is_file($dependency))throw new RuntimeException('report_mail_transport_unavailable');
            require_once $dependency;
        }
        $command='/usr/sbin/sendmail';
        if(!is_executable($command))throw new RuntimeException('report_mail_transport_unavailable');
        $runner=new \Brebo\MailGateway\Infrastructure\NativeStdinCommandRunner([$command]);
        $transport=new \Brebo\MailGateway\Infrastructure\PostfixSendmailTransport($runner,true,$command);
        return [new OfficeMailPostfixTransportAdapter($transport),'send'];
    }

    public static function render(array $data,string $url,string $csrf):string
    {
        if(($data['approval']['status']??'')!=='issued')return '';
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $mail=$data['mail']??[];$number=$data['approval']['report_number']??'';
        $h='<section class="mjop-report-mail"><h2>Verzending via CompanyControl Mail</h2>'
            .'<p class="mjop-note">Uitgifte is geen verzending. Het bestaande PDF-document wordt zonder wijziging als bijlage '.$e($number).'.pdf verzonden. Transportacceptatie bewijst geen aflevering bij de ontvanger.</p>';
        $rows=$mail['history']??[];
        if($rows!==[]){
            $h.='<div class="mjop-table-wrap"><table class="mjop-table"><thead><tr><th>Ontvanger</th><th>Onderwerp</th><th>Datum / tijd (UTC)</th><th>Verzendregistratie</th></tr></thead><tbody>';
            foreach($rows as $r){
                $label=match($r['status']){'accepted'=>'Transport geaccepteerd','reserved'=>'Gereserveerd – controleer status','unknown'=>'Uitkomst onbekend – niet opnieuw versturen',default=>'Geblokkeerd'};
                $h.='<tr><td>'.$e($r['recipient']).'</td><td>'.$e($r['subject']).'</td><td>'.$e($r['updated_at']).'</td><td>'.$e($label)
                    .' · #'.$e($r['id']).(!empty($r['transport_reference'])?' · '.$e($r['transport_reference']):'').'</td></tr>';
            }
            $h.='</tbody></table></div>';
        }else $h.='<p class="mjop-muted">Geen toegankelijke verzendregistratie voor deze rapportversie.</p>';
        if(!$data['current']||!($mail['enabled']??false)||$csrf==='')return $h.'<p class="mjop-note">Nieuwe verzending niet beschikbaar: controleer actuele rapportversie, vrijgave en mailboxrechten.</p></section>';
        $h.='<form class="mjop-form" method="post" action="'.$e($url).'"><input type="hidden" name="approval_action" value="send_report">'
            .'<input type="hidden" name="csrf" value="'.$e($csrf).'"><input type="hidden" name="revision" value="'.$e($data['revision']).'">'
            .'<input type="hidden" name="snapshot_hash" value="'.$e($data['snapshot_hash']).'"><input type="hidden" name="pdf_hash" value="'.$e($data['pdf_hash']).'">'
            .'<div class="mjop-form-grid"><label class="mjop-field"><span>Afzender</span><select name="mailbox_id" required><option value="">Kies mailbox</option>';
        foreach($mail['mailboxes'] as $box)$h.='<option value="'.$e($box['id']).'">'.$e($box['label'].' · '.$box['address']).'</option>';
        $h.='</select></label><label class="mjop-field"><span>Ontvanger (opdrachtgever)</span><input type="email" name="recipient" required maxlength="254" autocomplete="off"></label>'
            .'<label class="mjop-field"><span>Bevestig ontvangstadres</span><input type="email" name="confirm_recipient" required maxlength="254" autocomplete="off"></label>'
            .'<label class="mjop-field"><span>Onderwerp</span><input name="subject" required maxlength="512" value="'.$e('Onderhoudsrapport '.$number).'"></label>'
            .'<label class="mjop-field mjop-field-wide"><span>Begeleidende tekst</span><textarea name="body_text" required maxlength="12000" rows="6">Geachte heer/mevrouw,&#10;&#10;Bijgaand ontvangt u het vastgestelde onderhoudsrapport '.$e($number).'.&#10;&#10;Met vriendelijke groet,&#10;BREBO Bouw en Advies</textarea></label></div>'
            .'<p><strong>Bijlage:</strong> '.$e($number).'.pdf · '.$e($data['report']).' · revisie '.$e($data['revision']).'</p>'
            .'<label class="mjop-check"><input type="checkbox" name="confirm_send" value="1" required><span>De ontvanger is gecontroleerd en bevoegd deze exacte PDF te ontvangen. Ik bevestig de verzending.</span></label>'
            .'<div class="mjop-form-actions"><button type="submit" class="mjop-button">Rapport verzenden</button></div>'
            .'<p class="mjop-muted">Per rapportversie en ontvangstadres één verzendpoging. Controleer bij een onzekere uitkomst eerst de verzendregistratie.</p></form></section>';
        return $h;
    }
}
