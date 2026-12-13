<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use PDO;
use DomainException;
require_once __DIR__.'/OfficeDealCustomerIntake.php';
require_once __DIR__.'/OfficeDealCustomerInvitationMessage.php';

/** Internal CRM communication panel; all access goes through existing Deal controller ACL/CSRF. */
final class OfficeDealCustomerIntakePanel
{
    public const ACTIONS=['customer_intake_issue','customer_intake_send','customer_intake_revoke','customer_intake_review'];

    public static function available(): bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            &&getenv('OFFICE_DEAL_CUSTOMER_INTAKE_ENABLED')==='enabled'
            &&getenv('OFFICE_DEAL_CUSTOMER_INTAKE_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_CRM_DEAL_INTAKE_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_CRM_DEAL_CATEGORIES_SCHEMA_VERIFIED')==='enabled';
    }

    private static function origin(): string
    {
        $origin=(string)getenv('OFFICE_DEAL_CUSTOMER_PORTAL_TEST_ORIGIN');
        if (!preg_match('~^https://dev-platform\.[a-z0-9.-]+$~D',$origin)) throw new DomainException('customer_test_origin_required');
        return $origin;
    }
    private static function testRecipient(): string
    {
        $email=(string)getenv('OFFICE_DEAL_CUSTOMER_PORTAL_TEST_RECIPIENT');
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254) throw new DomainException('customer_test_recipient_required');
        return $email;
    }
    private static function sendEnabled(): bool
    {
        return getenv('OFFICE_DEAL_CUSTOMER_INTAKE_MAIL_ENABLED')==='enabled'
            &&getenv('OFFICE_MAIL_OUTBOUND_ENABLED')==='enabled'
            &&getenv('OFFICE_MAIL_TRANSPORT_ENABLED')==='enabled';
    }

    private static function mailboxes(PDO $db,int $actor): array
    {
        if (!self::sendEnabled()) return [];
        require_once dirname(__DIR__).'/Mail/OfficeMailOutgoingPolicy.php';
        return \Brebo\Office\Mail\OfficeMailOutgoingPolicy::sendableMailboxes($db,(string)$actor);
    }
    private static function id(mixed $v): int
    {
        $id=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!is_int($id)) throw new DomainException('invalid_customer_intake_request');
        return $id;
    }
    private static function str(mixed $v): string
    {
        if (!is_string($v)) throw new DomainException('invalid_customer_intake_request');
        return $v;
    }

    /** Dispatch through existing Mail preflight/ledger. Explicit confirm, exact original test recipient. */
    public static function handle(PDO $db,int $dealId,int $actor,array $post,int $now): array
    {
        if (!self::available()) throw new DomainException('customer_intake_disabled');
        $service=new OfficeDealCustomerIntake($db);
        switch ($post['action']??'') {
            case 'customer_intake_issue':
                $origin=self::origin();$allowed=self::testRecipient();
                $contactId=self::id($post['contact_id']??null);
                $q=$db->prepare("SELECT c.email FROM office_crm_opportunities o JOIN office_crm_relation_contacts rc ON rc.relation_id=o.relation_id JOIN office_crm_contact_people c ON c.id=rc.contact_id WHERE o.id=? AND c.id=? AND c.status='active'");
                $q->execute([$dealId,$contactId]);$email=$q->fetchColumn();
                if (!is_string($email)||!hash_equals(strtolower($allowed),strtolower($email))) throw new DomainException('customer_test_recipient_required');
                $issued=$service->issue($dealId,$contactId,$actor,$now);
                if (!hash_equals(strtolower($allowed),strtolower($issued['recipient']))) {
                    $service->revoke($dealId,$issued['invitation_id'],$actor,$now);
                    throw new DomainException('customer_test_recipient_required');
                }
                return ['issued'=>$issued,'draft'=>OfficeDealCustomerInvitationMessage::draft($origin,$issued)];
            case 'customer_intake_send':
                if (!self::sendEnabled()||($post['confirm_send']??'')!=='yes') throw new DomainException('customer_intake_send_not_confirmed');
                $token=self::str($post['invitation_token']??null);
                $issued=$service->invitationForDispatch($dealId,$token,$actor,$now);
                if (!hash_equals(strtolower(self::testRecipient()),strtolower($issued['recipient']))) throw new DomainException('customer_test_recipient_required');
                $draft=OfficeDealCustomerInvitationMessage::draft(self::origin(),$issued);
                $subject=self::str($post['subject']??null);$body=self::str($post['body_text']??null);
                $link=self::origin().OfficeDealCustomerInvitationMessage::LANDING_PATH.'#uitnodiging='.$token;
                if (strlen($body)>16000||substr_count($body,$link)!==1||strlen($subject)>512) throw new DomainException('customer_invitation_link_required');
                $mailboxId=self::id($post['mailbox_id']??null);
                $root=dirname(__DIR__,2);$gateway=$root.'/packages/brebo-mail-gateway/src/';
                foreach ([
                    $root.'/src/Mail/OfficeMailOutgoingPolicy.php',
                    $root.'/src/Mail/OfficeMailSendPreflight.php',
                    $root.'/src/Mail/OfficeMailOutboundDeliveryRepository.php',
                    $root.'/src/Mail/OfficeMailOutboundDispatchService.php',
                    $root.'/src/Mail/OfficeMailPostfixTransportAdapter.php',
                    $gateway.'Contract/SmtpTransportInterface.php',
                    $gateway.'Contract/StdinCommandRunnerInterface.php',
                    $gateway.'Infrastructure/NativeStdinCommandRunner.php',
                    $gateway.'Infrastructure/PostfixSendmailTransport.php',
                ] as $file) {
                    if (!is_file($file)) throw new DomainException('customer_intake_mail_unavailable');
                    require_once $file;
                }
                $command='/usr/sbin/sendmail';
                if (!is_executable($command)) throw new DomainException('customer_intake_mail_unavailable');
                $ledger=new \Brebo\Office\Mail\OfficeMailOutboundDeliveryRepository($db);
                if (!$ledger->schemaReady()) throw new DomainException('customer_intake_mail_unavailable');
                $runner=new \Brebo\MailGateway\Infrastructure\NativeStdinCommandRunner([$command]);
                $transport=new \Brebo\MailGateway\Infrastructure\PostfixSendmailTransport($runner,true,$command);
                $adapter=new \Brebo\Office\Mail\OfficeMailPostfixTransportAdapter($transport);
                $dispatcher=new \Brebo\Office\Mail\OfficeMailOutboundDispatchService($db,$ledger);
                $key=self::deliveryKey($issued['invitation_id']);
                $result=$dispatcher->dispatch((string)$actor,$mailboxId,$draft['recipient'],$subject,$body,$key,
                    static function(array $payload) use ($service,$dealId,$token,$actor,$issued,$adapter):string {
                        $fresh=$service->invitationForDispatch($dealId,$token,$actor,time());
                        if ($fresh!==$issued||!self::sendEnabled()||!hash_equals(strtolower(self::testRecipient()),strtolower($fresh['recipient']))) throw new DomainException('customer_invitation_changed');
                        return $adapter->send($payload);
                    });
                return ['notice'=>'Uitnodiging geaccepteerd door Office-mailtransport. Verzendregistratie #'.$result['delivery_id'].'.'];
            case 'customer_intake_revoke':
                $service->revoke($dealId,self::id($post['invitation_id']??null),$actor,$now);
                return ['notice'=>'Uitnodiging ingetrokken. Eerder ingediende voorstellen blijven bewaard.'];
            case 'customer_intake_review':
                $decision=self::str($post['decision']??null);
                $selected=$decision==='rejected'?[]:($post['selected']??[]);
                if (!is_array($selected)) throw new DomainException('invalid_customer_review');
                $result=$service->review($dealId,self::id($post['proposal_id']??null),$actor,$now,$decision,$selected,self::str($post['review_reason']??null));
                return ['notice'=>$result['decision']==='accepted'?'Geselecteerde antwoorden overgenomen in Deal-revisie '.$result['accepted_intake_revision'].'.':'Klantvoorstel afgewezen en beoordeling vastgelegd.'];
            default:
                throw new DomainException('invalid_customer_intake_request');
        }
    }

    private static function deliveryKey(int $id): string {return hash('sha256','deal-customer-invitation-v1|'.$id);}
    private static function h(mixed $v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function csrf(string $csrf): string {return '<input type="hidden" name="csrf" value="'.self::h($csrf).'">';}

    /** One-time preview in authenticated POST response; never store the raw secret in session, URL or draft table. */
    public static function preview(PDO $db,int $dealId,int $actor,string $csrf,array $issued,array $draft): string
    {
        $url='/office-test/crm/verkoopkansen/fase?id='.$dealId.'&tab=communicatie';
        $html='<h1>Persoonlijke uitnodiging</h1><p>Controleer het concept. De link is persoonlijk en wordt hier slechts eenmaal getoond. Sluit dit scherm pas nadat de verzending is afgerond.</p>';
        $html.='<form class="office-dossier-form" method="post" action="'.self::h($url).'">'.self::csrf($csrf).'<input type="hidden" name="action" value="customer_intake_send"><input type="hidden" name="invitation_token" value="'.self::h($issued['token']).'">';
        $html.='<label>Aan<input readonly value="'.self::h($draft['recipient']).'"></label><label>Onderwerp<input name="subject" maxlength="512" value="'.self::h($draft['subject']).'" required></label><label>Bericht<textarea name="body_text" rows="14" maxlength="16000" required>'.self::h($draft['body_text']).'</textarea></label>';
        $mailboxes=self::mailboxes($db,$actor);
        if ($mailboxes!==[]) {
            $html.='<label>Afzender<select name="mailbox_id" required><option value="">Kies een bevoegde mailbox</option>';
            foreach ($mailboxes as $mailbox) $html.='<option value="'.(int)$mailbox['id'].'">'.self::h($mailbox['label'].' · '.$mailbox['address']).'</option>';
            $html.='</select></label><label><input type="checkbox" name="confirm_send" value="yes" required> Ik heb de geadresseerde en tekst gecontroleerd en wil deze testuitnodiging verzenden.</label><button type="submit">Versturen via Office-mail</button>';
        } else $html.='<p>Office-mailverzending is niet vrijgegeven of er is geen bevoegde afzender. Er is niets verzonden.</p>';
        return $html.'</form><p><a href="'.self::h($url).'">Terug naar Deal</a></p>';
    }

    public static function render(PDO $db,array $deal,int $actor,string $csrf): string
    {
        if (!self::available()) return '<p>Persoonlijke klantintake is nog niet vrijgegeven op Office-test.</p>';
        $id=(int)$deal['id'];$now=time();$service=new OfficeDealCustomerIntake($db);
        $url='/office-test/crm/verkoopkansen/fase?id='.$id.'&tab=communicatie';
        $form='<form class="office-dossier-form" method="post" action="'.self::h($url).'">'.self::csrf($csrf);
        $html='<section class="panel"><h2>Persoonlijke klantomgeving</h2><p>Vraag de ontbrekende gegevens op bij een bestaande contactpersoon. Klantantwoorden worden pas na beoordeling overgenomen.</p>';
        try {
            self::origin();$allowed=self::testRecipient();
            $q=$db->prepare("SELECT c.id,c.given_name,c.family_name,c.email FROM office_crm_relation_contacts rc JOIN office_crm_contact_people c ON c.id=rc.contact_id WHERE rc.relation_id=? AND c.status='active' ORDER BY c.family_name,c.id");
            $q->execute([(int)$deal['relation_id']]);$contacts=[];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $contact) if (is_string($contact['email'])&&hash_equals(strtolower($allowed),strtolower($contact['email']))) $contacts[]=$contact;
            if ($deal['status']==='open'&&!in_array($deal['stage'],['won','lost'],true)&&$contacts!==[]) {
                $html.=$form.'<label>Contactpersoon (vrijgegeven testadres)<select name="contact_id" required><option value="">Kies contactpersoon</option>';
                foreach ($contacts as $contact) $html.='<option value="'.(int)$contact['id'].'">'.self::h($contact['given_name'].' '.$contact['family_name'].' · '.$contact['email']).'</option>';
                $html.='</select></label><button name="action" value="customer_intake_issue">Uitnodiging voorbereiden</button></form>';
            } else $html.='<p>Geen vrijgegeven testcontact voor deze Deal of Deal niet meer open.</p>';
        } catch (DomainException $e) { $html.='<p>Testwebsite en testontvanger moeten eerst worden geconfigureerd.</p>'; }
        $html.='<h3>Uitnodigingen</h3>';
        $invitations=$service->invitations($id,$actor);
        if ($invitations===[]) $html.='<p>Nog geen uitnodigingen.</p>';
        $deliveryLookup=null;
        try {
            require_once dirname(__DIR__).'/Mail/OfficeMailOutboundDeliveryRepository.php';
            if ((new \Brebo\Office\Mail\OfficeMailOutboundDeliveryRepository($db))->schemaReady()) $deliveryLookup=$db->prepare('SELECT status FROM office_mail_outbound_deliveries WHERE idempotency_key=?');
        } catch (\Throwable) { /* Mail status is optional; do not claim delivery without evidence. */ }
        foreach ($invitations as $row) {
            $delivery=false;
            if ($deliveryLookup!==null) {
                try { $deliveryLookup->execute([self::deliveryKey((int)$row['id'])]);$delivery=$deliveryLookup->fetchColumn(); } catch (\Throwable) {}
            }
            $status=$row['revoked_at']!==null?'Ingetrokken':($row['submitted_at']!==null?'Ingediend':((int)$row['expires_at']<=$now?'Verlopen':($row['token_used_at']!==null?'E-mail bevestigd':'Voorbereid')));
            $html.='<div class="contact-row"><strong>Uitnodiging #'.(int)$row['id'].' · '.self::h($status).'</strong><p>Contact #'.(int)$row['contact_id'].' · geldig t/m '.self::h(date('d-m-Y H:i',(int)$row['expires_at'])).'</p>';
            if ($delivery==='accepted') $html.='<p>Office-mailtransport: geaccepteerd.</p>';
            elseif (in_array($delivery,['reserved','unknown'],true)) $html.='<p>Office-mailtransport: in behandeling of uitkomst onzeker. Controleer het verzendregister; niet automatisch opnieuw versturen.</p>';
            else $html.='<p>Geen bevestigde Office-mailverzending.</p>';
            if ($row['revoked_at']===null&&(int)$row['expires_at']>$now) $html.=$form.'<input type="hidden" name="invitation_id" value="'.(int)$row['id'].'"><button name="action" value="customer_intake_revoke">Intrekken</button></form>';
            $html.='</div>';
        }
        $html.='</section><section class="panel"><h2>Ingediende klantantwoorden</h2>';
        require_once __DIR__.'/OfficeCrmDealIntake.php';
        $current=(new OfficeCrmDealIntake($db))->load($id);
        $proposals=$service->proposals($id,$actor);
        if ($proposals===[]) $html.='<p>Nog geen klantantwoorden ingediend.</p>';
        foreach ($proposals as $row) {
            $snapshot=json_decode($row['questions_json'],true,64,JSON_THROW_ON_ERROR);
            $answers=json_decode($row['draft_json'],true,64,JSON_THROW_ON_ERROR);
            $questions=OfficeDealCustomerQuestionPolicy::visible($snapshot,$answers);
            $pending=$row['reviewed_at']===null;
            $fresh=(int)$row['scope_revision']===$current['revision']&&(int)$row['deal_revision']===(int)$deal['revision']&&$deal['status']==='open';
            $html.='<article class="contact-row"><h3>Voorstel #'.(int)$row['id'].' · '.self::h($pending?'Te beoordelen':($row['review_decision']==='accepted'?'Beoordeeld / overgenomen':'Afgewezen')).'</h3><p>Contact #'.(int)$row['contact_id'].' · '.self::h(date('d-m-Y H:i',(int)$row['submitted_at'])).'</p>';
            if ($pending&&!$fresh) $html.='<p>De Deal is inmiddels gewijzigd. Overnemen is geblokkeerd; beoordeel de oude informatie en vraag zo nodig opnieuw uit.</p>';
            if ($pending) $html.=$form.'<input type="hidden" name="action" value="customer_intake_review"><input type="hidden" name="proposal_id" value="'.(int)$row['id'].'">';
            foreach ($answers as $key=>$value) {
                if (!isset($questions[$key])||!is_string($value)) continue;
                $question=$questions[$key];
                $label=$question['options'][$value]??$value;
                $previous=$current['data'][$key]??'';
                $previous=$question['options'][$previous]??$previous;
                $html.='<p><strong>'.self::h($question['label']).'</strong><br>Ontvangen: '.nl2br(self::h($label),false).'<br>Huidig: '.nl2br(self::h($previous!==''?$previous:'Niet ingevuld'),false).'</p>';
                if ($pending&&$fresh&&$value!==''&&$value!=='unknown') $html.='<label><input type="checkbox" name="selected[]" value="'.self::h($key).'"> Overnemen in Deal</label>';
            }
            if ($pending) {
                $html.='<label>Toelichting beoordeling<textarea name="review_reason" maxlength="400" rows="2" required></textarea></label>';
                if ($fresh) $html.='<button name="decision" value="accepted">Geselecteerde antwoorden overnemen</button> ';
                $html.='<button name="decision" value="rejected">Voorstel afwijzen</button></form>';
            } else $html.='<p>Beoordelaar #'.(int)$row['reviewed_by'].' · '.self::h($row['review_reason']).'</p>';
            $html.='</article>';
        }
        return $html.'</section>';
    }
}
