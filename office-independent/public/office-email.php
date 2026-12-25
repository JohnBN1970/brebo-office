<?php
declare(strict_types=1);

// Native Office mail landing page. No Drupal bootstrap, tables or APIs.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
if (!in_array(($_SERVER['REQUEST_METHOD'] ?? ''), ['GET','POST'], true)) {
  header('Allow: GET, POST');
  http_response_code(405);
  exit;
}
if (getenv('OFFICE_BASE_PATH') !== '/office-test') {
  http_response_code(404);
  exit;
}
$host = (string) ($_SERVER['HTTP_HOST'] ?? '');
$allowedHost = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowedHost) || $allowedHost === '' || !hash_equals($allowedHost, $host)
  || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
  http_response_code(403);
  exit;
}
try {
  foreach ([
    'WebsiteCrmOperatorContext.php',
    'WebsiteCrmOperatorSessionProviderInterface.php',
    'WebsiteOfficeCrmSessionRepository.php',
    'WebsiteOfficeCrmCookieSessionProvider.php',
  ] as $file) require_once dirname(__DIR__) . '/src/Intake/' . $file;
  $db = new PDO(
    getenv('OFFICE_INTAKE_PDO_DSN') ?: '',
    getenv('OFFICE_INTAKE_DB_USER') ?: '',
    getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
  );
  $operator = (new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
    new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time()
  ))->currentOperator();
  if ($operator === null) {
    header('Location: /office-test/inloggen', true, 302);
    exit;
  }
  // Authenticated, read-only diagnostic using the existing Office PDO connection.
  // No credentials, mailbox contents or user data are returned.
  if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['mail_schema_check'] ?? '') === '1') {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Robots-Tag: noindex, nofollow');
    if (getenv('OFFICE_MAIL_SCHEMA_DIAGNOSTIC_ENABLED') !== 'enabled') {
      http_response_code(404);
      exit('MAIL_SCHEMA_DIAGNOSTIC=DISABLED');
    }
    require_once dirname(__DIR__) . '/src/Mail/OfficeMailOutgoingPolicy.php';
    try {
      $result=\Brebo\Office\Mail\OfficeMailOutgoingPolicy::schemaStatus($db);
      echo 'OFFICE_DATABASE=EXISTING'.PHP_EOL;
      echo 'MAIL_OUTBOUND_SCHEMA='.($result['ready'] ? 'READY' : 'INCOMPLETE').PHP_EOL;
      foreach ($result['missing'] as $column) echo 'MISSING='. $column .PHP_EOL;
      echo 'MAIL_SENDING=DISABLED'.PHP_EOL;
    } catch (Throwable $diagnosticError) {
      error_log('office_mail_schema_diagnostic_failed: '.$diagnosticError::class);
      http_response_code(503);
      echo 'MAIL_OUTBOUND_SCHEMA=CHECK_FAILED'.PHP_EOL;
    }
    exit;
  }
  $mailboxes = [];
  $messages = [];
  $proposals = [];
  $boardEnabled = false;
  $boardCards = [];
  $csrfToken = '';
  $duplicateCandidates = [];
  $crmRelationCandidates = [];
  $crmMailRecognition = [];
  $openedCrmRecognition = null;
  $buildingProjectCandidates = ['buildings'=>[], 'projects'=>[]];
  $buildingRecognitionStatus = 'not_checked';
  $crmRecognitionStatus = 'not_checked';
  $selectedMailId = null;
  $openedMessage = null;
  $openedAttachments = [];
  $mailAiAvailable = false;
  $mailAiRequested = false;
  $mailAiMessageId = null;
  $mailAiResult = null;
  $mailAiError = false;
  $attachmentStatus = 'not_checked';
  $attachmentDuplicateCounts = [];
  $savedDrafts = [];
  $mailStatesEnabled = getenv('OFFICE_MAIL_STATES_SCHEMA_VERIFIED') === 'enabled';
  $requestedFolder = $_GET['folder'] ?? 'inbox';
  $mailFolder = is_string($requestedFolder) && in_array($requestedFolder, ['inbox','unread','archive','trash','spam','drafts','sent'], true) ? $requestedFolder : 'inbox';
  $mailStates = [];
  $folderDrafts = [];
  $mailView = (($_GET['view'] ?? '') === 'board') ? 'board' : 'inbox';
  $selectedMailbox = filter_var($_GET['mailbox'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $selectedMailbox = is_int($selectedMailbox) ? $selectedMailbox : null;
  $draftsEnabled = getenv('OFFICE_MAIL_DRAFTS_SCHEMA_VERIFIED') === 'enabled';
  $mailSchemaReady = getenv('OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED') === 'enabled';
  if ($mailSchemaReady) {
    require_once dirname(__DIR__) . '/src/Mail/OfficeNativeMailboxRepository.php';
    $operatorId = (string) $operator->operatorId;
    if ($operatorId === '' || strlen($operatorId) > 128) throw new RuntimeException('Ongeldige Office-gebruiker.');
    $mailRepo = new \Brebo\Office\Mail\OfficeNativeMailboxRepository($db);
    $mailboxes = $mailRepo->visibleMailboxes($operatorId);
    $boardEnabled = getenv('OFFICE_MAIL_BOARD_SCHEMA_VERIFIED') === 'enabled';
    $boardCards = [];
    if ($boardEnabled) {
      require_once dirname(__DIR__) . '/src/Mail/OfficeMailBoardRepository.php';
      $board = new \Brebo\Office\Mail\OfficeMailBoardRepository($db);
      $csrfSecret = getenv('OFFICE_MAIL_BOARD_CSRF_SECRET');
      if (!is_string($csrfSecret) || strlen($csrfSecret) < 32) {
        throw new RuntimeException('Mailbord CSRF configuratie ontbreekt.');
      }
      $csrfToken = hash_hmac('sha256', $operatorId . '|' . hash('sha256', json_encode($_COOKIE, JSON_THROW_ON_ERROR)), $csrfSecret);
      require_once dirname(__DIR__).'/src/Mail/OfficeMailAiPreview.php';
      $mailAiAvailable=\Brebo\Office\Mail\OfficeMailAiPreview::available();
      if (($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_POST['action']??'')==='mail_ai_preview') {
        if (!$mailAiAvailable) { http_response_code(503); exit('AI-lezen nog niet vrijgegeven.'); }
        $origin=(string)($_SERVER['HTTP_ORIGIN']??'');
        $referer=(string)($_SERVER['HTTP_REFERER']??'');
        if (($origin!==''&&!hash_equals('https://'.$allowedHost,$origin))
            || ($origin===''&&!str_starts_with($referer,'https://'.$allowedHost.'/'))
            || !is_string($_POST['csrf']??null)||!hash_equals($csrfToken,$_POST['csrf'])) {
          http_response_code(403); exit('Ongeldige aanvraag.');
        }
        $mailAiMessageId=filter_var($_POST['message_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $attachmentInput=$_POST['attachment_id']??'';
        $attachmentId=$attachmentInput===''?null:filter_var($attachmentInput,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!is_int($mailAiMessageId)||($attachmentId!==null&&!is_int($attachmentId))
            || ($_POST['business_confirmation']??null)!=='1') {
          http_response_code(422); exit('Selecteer de zakelijke bron en bevestig verwerking.');
        }
        $mailAiRequested=true;
        try {
          $mailAiResult=(new \Brebo\Office\Mail\OfficeMailAiPreview($db))->preview($operatorId,$mailAiMessageId,$attachmentId,true);
        } catch (DomainException $denied) {
          http_response_code(403); exit('Bericht of bijlage niet beschikbaar voor AI-lezen.');
        } catch (Throwable $unavailable) {
          // No source text, identifiers, provider messages or secrets in logs.
          error_log('office_mail_ai_preview_unavailable: '.$unavailable::class);
          $mailAiError=true;
        }
      }
      // Attachment download: session-authenticated, access-controlled and never a public file URL.
      $downloadId = filter_var($_GET['download_attachment'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
      if (is_int($downloadId) && !$mailAiRequested) {
        $downloadStmt = $db->prepare("SELECT att.filename,att.content_type,att.byte_size,att.sha256,att.private_storage_key
          FROM office_mail_attachments att
          JOIN office_mail_messages m ON m.id=att.message_id
          JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
          WHERE att.id=:attachment AND b.active=1 AND
          ((b.mailbox_type='functional' AND EXISTS
            (SELECT 1 FROM office_mail_mailbox_access a WHERE a.mailbox_id=b.id
             AND a.operator_id=:operator AND a.can_read=1))
           OR (b.mailbox_type='personal' AND b.owner_operator_id=:owner))
          LIMIT 1");
        $downloadStmt->execute([':attachment'=>$downloadId,':operator'=>$operatorId,':owner'=>$operatorId]);
        $downloadRow = $downloadStmt->fetch(PDO::FETCH_ASSOC);
        if (!$downloadRow) { http_response_code(404); exit('Bijlage niet gevonden.'); }
        $storageRoot = getenv('OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT');
        if (!is_string($storageRoot) || $storageRoot === '') {
          http_response_code(503); exit('Private bijlagenopslag nog niet geconfigureerd.');
        }
        try {
          require_once dirname(__DIR__) . '/src/Documents/OfficePrivateFileStorage.php';
          $storage = new \Brebo\Office\Documents\OfficePrivateFileStorage($storageRoot);
          $filePath = $storage->authorizedPath((string)$downloadRow['private_storage_key']);
          if (!hash_equals((string)$downloadRow['sha256'], (string)hash_file('sha256',$filePath))
            || filesize($filePath) !== (int)$downloadRow['byte_size']) {
            throw new RuntimeException('attachment_integrity_mismatch');
          }
          $handle = fopen($filePath,'rb');
          if ($handle === false) throw new RuntimeException('attachment_open_failed');
        } catch (Throwable $downloadError) {
          error_log('office_mail_attachment_download_unavailable: '.$downloadError::class);
          http_response_code(503); exit('Bijlage niet beschikbaar.');
        }
        $safeName = trim(preg_replace('/[\\x00-\\x1F\\x7F"\\\\\\/]+/u','_', (string)$downloadRow['filename']) ?? 'bijlage');
        if ($safeName === '') $safeName='bijlage';
        $asciiName = preg_replace('/[^A-Za-z0-9._-]/','_', $safeName) ?: 'bijlage';
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="'.$asciiName.'"; filename*=UTF-8\'\''.rawurlencode($safeName));
        header('Content-Length: '.(string)filesize($filePath));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        fpassthru($handle);
        fclose($handle);
        exit;
      }
      if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array(($_POST['action'] ?? ''), ['context_link','context_unlink'], true)) {
        if (getenv('OFFICE_TEST_MAIL_CONTEXT_LINKS_ENABLED') !== 'enabled') { http_response_code(404); exit; }
        $origin=(string)($_SERVER['HTTP_ORIGIN']??'');
        $referer=(string)($_SERVER['HTTP_REFERER']??'');
        if (($origin!=='' && !hash_equals('https://'.$allowedHost,$origin))
          || ($origin==='' && !str_starts_with($referer,'https://'.$allowedHost.'/'))
          || !is_string($_POST['csrf']??null) || !hash_equals($csrfToken,$_POST['csrf'])) {
          http_response_code(403); exit('Ongeldige aanvraag.');
        }
        $messageId=filter_var($_POST['message_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $entityId=filter_var($_POST['entity_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $module=$_POST['module']??null;
        if (!is_int($messageId) || !is_int($entityId) || !is_string($module)
          || !in_array($module,['leads','crm','projects'],true)) { http_response_code(400); exit('Ongeldige koppeling.'); }
        require_once dirname(__DIR__).'/src/Mail/OfficeMailContextAccess.php';
        require_once dirname(__DIR__).'/src/Mail/OfficeMailContextLinksRepository.php';
        $access=new \Brebo\Office\Mail\OfficeMailContextAccess($db);
        $links=new \Brebo\Office\Mail\OfficeMailContextLinksRepository($db);
        try {
          if ($_POST['action']==='context_link') $links->link($messageId,$module,$entityId,$operatorId,[$access,'canReadMessage'],[$access,'canAccessEntity']);
          else $links->unlink($messageId,$module,$entityId,$operatorId,[$access,'canReadMessage'],[$access,'canAccessEntity']);
        } catch (RuntimeException $e) { http_response_code(403); exit('Geen toegang tot bericht of dossier.'); }
        header('Location: /office-test/email?inspect_mail='.$messageId.'&context_saved=1#mailbord',true,303);
        exit;
      }
      if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'mail_state') {
        if (!$mailStatesEnabled) { http_response_code(503); exit('Mailmappen nog niet geactiveerd.'); }
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
        if (($origin !== '' && !hash_equals('https://' . $allowedHost,$origin))
          || ($origin === '' && !str_starts_with($referer,'https://' . $allowedHost . '/'))
          || !is_string($_POST['csrf'] ?? null) || !hash_equals($csrfToken,$_POST['csrf'])) {
          http_response_code(403); exit('Ongeldige aanvraag.');
        }
        $stateMessage = filter_var($_POST['message_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $stateAction = $_POST['state_action'] ?? '';
        if (!is_int($stateMessage) || !in_array($stateAction,['read','unread','archive','trash','spam','restore'],true)) {
          http_response_code(422); exit('Ongeldige mapactie.');
        }
        $check = $db->prepare("SELECT 1 FROM office_mail_messages m JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
          WHERE m.id=:message AND b.active=1 AND
          ((b.mailbox_type='functional' AND EXISTS
            (SELECT 1 FROM office_mail_mailbox_access a WHERE a.mailbox_id=b.id AND a.operator_id=:operator AND a.can_read=1))
           OR (b.mailbox_type='personal' AND b.owner_operator_id=:owner)) LIMIT 1");
        $check->execute([':message'=>$stateMessage,':operator'=>$operatorId,':owner'=>$operatorId]);
        if (!$check->fetchColumn()) { http_response_code(404); exit('Bericht niet toegankelijk.'); }
        $newFolder = ['archive'=>'archive','trash'=>'trash','spam'=>'spam','restore'=>'inbox'][$stateAction] ?? null;
        if ($newFolder !== null) {
          $stmt = $db->prepare("INSERT INTO office_mail_message_states(operator_id,message_id,folder,is_read)
            VALUES (:operator,:message,:folder,0) ON DUPLICATE KEY UPDATE folder=VALUES(folder)");
          $stmt->execute([':operator'=>$operatorId,':message'=>$stateMessage,':folder'=>$newFolder]);
        } else {
          $stmt = $db->prepare("INSERT INTO office_mail_message_states(operator_id,message_id,folder,is_read)
            VALUES (:operator,:message,'inbox',:read) ON DUPLICATE KEY UPDATE is_read=VALUES(is_read)");
          $stmt->execute([':operator'=>$operatorId,':message'=>$stateMessage,':read'=>$stateAction==='read'?1:0]);
        }
        $returnFolder = in_array(($_POST['return_folder'] ?? ''),['inbox','unread','archive','trash','spam'],true) ? $_POST['return_folder'] : 'inbox';
        header('Location: /office-test/email?folder='.$returnFolder.'#mailbord',true,303);
        exit;
      }
      // Outbound action: explicit server flags, authenticated sender, persistent idempotency.
      if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'send_mail') {
        header('Content-Type: text/plain; charset=UTF-8');
        header('X-Robots-Tag: noindex, nofollow');
        if (getenv('OFFICE_MAIL_OUTBOUND_ENABLED') !== 'enabled'
          || getenv('OFFICE_MAIL_TRANSPORT_ENABLED') !== 'enabled') {
          http_response_code(503); exit("MAIL_SEND=DISABLED\n");
        }
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
        $fetchSite = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
        if (($origin !== '' && !hash_equals('https://' . $allowedHost, $origin))
          || ($referer !== '' && (parse_url($referer, PHP_URL_HOST) !== $allowedHost || parse_url($referer, PHP_URL_SCHEME) !== 'https'))
          || ($fetchSite !== '' && !in_array($fetchSite, ['same-origin','none'], true))
          || !is_string($_POST['csrf'] ?? null)
          || !hash_equals($csrfToken, $_POST['csrf'])) {
          http_response_code(403); exit("MAIL_SEND=FORBIDDEN\n");
        }
        $mailboxId = filter_var($_POST['mailbox_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $recipient = $_POST['recipient'] ?? null;
        $subject = $_POST['subject'] ?? null;
        $bodyText = $_POST['body_text'] ?? null;
        $nonce = $_POST['send_nonce'] ?? null;
        if (!is_int($mailboxId) || !is_string($recipient) || !is_string($subject)
          || !is_string($bodyText) || !is_string($nonce) || !preg_match('/^[a-f0-9]{32}$/D', $nonce)) {
          http_response_code(422); exit("MAIL_SEND=INVALID_REQUEST\n");
        }
        $root = dirname(__DIR__);
        $gateway = $root . '/packages/brebo-mail-gateway/src/';
        foreach ([
          $root . '/src/Mail/OfficeMailOutgoingPolicy.php',
          $root . '/src/Mail/OfficeMailSendPreflight.php',
          $root . '/src/Mail/OfficeMailOutboundDeliveryRepository.php',
          $root . '/src/Mail/OfficeMailOutboundDispatchService.php',
          $root . '/src/Mail/OfficeMailPostfixTransportAdapter.php',
          $gateway . 'Contract/SmtpTransportInterface.php',
          $gateway . 'Contract/StdinCommandRunnerInterface.php',
          $gateway . 'Infrastructure/NativeStdinCommandRunner.php',
          $gateway . 'Infrastructure/PostfixSendmailTransport.php',
        ] as $dependency) {
          if (!is_file($dependency)) { http_response_code(503); exit("MAIL_SEND=TRANSPORT_NOT_INSTALLED\n"); }
          require_once $dependency;
        }
        try {
          $ledger = new \Brebo\Office\Mail\OfficeMailOutboundDeliveryRepository($db);
          if (!$ledger->schemaReady()) throw new RuntimeException('Outbound ledger unavailable');
          $command = '/usr/sbin/sendmail';
          if (!is_executable($command)) throw new RuntimeException('Mail transport unavailable');
          $runner = new \Brebo\MailGateway\Infrastructure\NativeStdinCommandRunner([$command]);
          $transport = new \Brebo\MailGateway\Infrastructure\PostfixSendmailTransport($runner, true, $command);
          $adapter = new \Brebo\Office\Mail\OfficeMailPostfixTransportAdapter($transport);
          $dispatcher = new \Brebo\Office\Mail\OfficeMailOutboundDispatchService($db, $ledger);
          $key = hash_hmac('sha256', $operatorId . '|' . $nonce, $csrfSecret);
          $pdf=null;
          $number=$_POST['quotation_number']??'';
          if ($number!=='') {
            if (getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')!=='enabled' || !is_string($number) || !preg_match('/^O-([0-9]{6,18})-([0-9]{2,9})$/D',$number,$parts)) {
              throw new RuntimeException('Ongeldig offertenummer.');
            }
            $db->beginTransaction();
            try {
              $q=$db->prepare("SELECT n.quotation_id,n.quotation_version,q.opportunity_id
                FROM office_order_quotation_numbers n JOIN office_quotations q ON q.id=n.quotation_id
                JOIN office_quotation_budget_bindings b ON b.quotation_id=n.quotation_id AND b.quotation_version=n.quotation_version
                JOIN office_calc_crm_drafts d ON d.id=b.draft_id AND d.opportunity_id=q.opportunity_id
                JOIN office_operator_accounts a ON a.id=? AND a.active=1 AND a.can_edit_crm=1
                WHERE n.series_id=? AND n.offer_revision=? AND b.opportunity_id=q.opportunity_id
                  AND (d.created_by=a.id OR EXISTS (SELECT 1 FROM office_calc_crm_draft_collaborators c WHERE c.draft_id=d.id AND c.operator_id=a.id)) FOR UPDATE");
              $q->execute([$operatorId,(int)$parts[1],(int)$parts[2]]);
              $offers=$q->fetchAll(PDO::FETCH_ASSOC);
              if (count($offers)!==1) throw new RuntimeException('Offerte niet beschikbaar.');
              $offer=$offers[0];
              require_once $root.'/src/Quotation/OfficeIssuedQuotationPdf.php';
              $storage=new \Brebo\Office\Documents\OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT'));
              $pdf=(new \Brebo\Office\Quotation\OfficeIssuedQuotationPdf($db,$storage))->issue(
                (int)$offer['opportunity_id'],(int)$offer['quotation_id'],(int)$offer['quotation_version']);
              if ($pdf['filename']!==$number.'.pdf') throw new RuntimeException('Offertenummer komt niet overeen.');
              $db->commit();
            } catch (Throwable $e) {
              if ($db->inTransaction()) $db->rollBack();
              throw $e;
            }
            $key=hash('sha256','issued-quotation:'.$pdf['quotation_id'].':'.$pdf['quotation_version']);
          }
          $send = [$adapter, 'send'];
          if (($_POST['draft_type'] ?? '') === 'forward' && isset($_POST['forward_pdf_id'])) {
            if ($pdf !== null) throw new RuntimeException('Kies één PDF voor verzending.');
            $stmt = $db->prepare("SELECT att.filename,att.content_type,att.byte_size,att.sha256,att.private_storage_key
          FROM office_mail_attachments att
          JOIN office_mail_messages m ON m.id=att.message_id
          JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
          WHERE att.id=:attachment AND m.id=:message AND b.active=1 AND
          ((b.mailbox_type='functional' AND EXISTS
            (SELECT 1 FROM office_mail_mailbox_access a WHERE a.mailbox_id=b.id
             AND a.operator_id=:operator AND a.can_read=1))
           OR (b.mailbox_type='personal' AND b.owner_operator_id=:owner))
          ");
            $stmt->execute([':attachment'=>(int)$_POST['forward_pdf_id'], ':message'=>(int)($_POST['message_id'] ?? 0), ':operator'=>$operatorId, ':owner'=>$operatorId]);
            $source = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$source || strtolower($source['content_type']) !== 'application/pdf' || (int)$source['byte_size'] > 10000000) {
              throw new RuntimeException('Factuurbijlage niet beschikbaar.');
            }
            require_once dirname(__DIR__).'/src/Documents/OfficePrivateFileStorage.php';
            $root = getenv('OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT');
            if (!$root) throw new RuntimeException('Private bijlagenopslag ontbreekt.');
            $storage = new \Brebo\Office\Documents\OfficePrivateFileStorage($root);
            $path = $storage->authorizedPath($source['private_storage_key']);
            $bytes = file_get_contents($path, false, null, 0, 10000001);
            if (!is_string($bytes) || strlen($bytes) !== (int)$source['byte_size'] || !str_starts_with($bytes,'%PDF-') || !hash_equals($source['sha256'], hash('sha256',$bytes))) {
              throw new RuntimeException('Factuurbijlage gewijzigd.');
            }
            // The gateway requires an ASCII MIME filename. Preserve the verified source bytes.
            $stem = pathinfo((string)$source['filename'], PATHINFO_FILENAME);
            $stem = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', $stem), '._-');
            $filename = substr($stem !== '' ? $stem : 'factuur', 0, 100).'.pdf';
            $attachment = ['bytes'=>$bytes,'filename'=>$filename,'sha256'=>$source['sha256']];
            $send = static fn(array $message): string => $adapter->send($message + ['forward_pdf'=>$attachment]);
          }
          $result = $dispatcher->dispatch($operatorId, $mailboxId, $recipient, $subject, $bodyText, $key, $send, $pdf);
          header('Location: /office-test/email?folder=sent#delivery-'.(int)$result['delivery_id'],true,303);
        } catch (Throwable $sendError) {
          error_log('office_mail_send_failed: ' . $sendError::class);
          header('Location: /office-test/email?folder=sent&send_outcome=check#mailbord',true,303);
        }
        exit;
      }
      // Authenticated send preflight only. Never invokes a transport or changes delivery state.
      if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'check_send') {
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
        // Browsers and privacy extensions may omit Referer. The session-bound
        // CSRF token remains mandatory; reject any explicit cross-site signal.
        $fetchSite = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
        $refererHost = $referer !== '' ? parse_url($referer, PHP_URL_HOST) : null;
        $refererScheme = $referer !== '' ? parse_url($referer, PHP_URL_SCHEME) : null;
        if (($origin !== '' && !hash_equals('https://' . $allowedHost, $origin))
          || ($referer !== '' && ($refererScheme !== 'https' || $refererHost !== $allowedHost))
          || ($fetchSite !== '' && !in_array($fetchSite, ['same-origin','none'], true))
          || !is_string($_POST['csrf'] ?? null)
          || !hash_equals($csrfToken, $_POST['csrf'])) {
          http_response_code(403); exit('Ongeldige aanvraag.');
        }
        $mailboxId = filter_var($_POST['mailbox_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $recipient = $_POST['recipient'] ?? null;
        $subject = $_POST['subject'] ?? null;
        $bodyText = $_POST['body_text'] ?? null;
        if (!is_int($mailboxId) || !is_string($recipient) || !is_string($subject) || !is_string($bodyText)) {
          http_response_code(422); exit('Ongeldige verzendcontrole.');
        }
        require_once dirname(__DIR__) . '/src/Mail/OfficeMailOutgoingPolicy.php';
        require_once dirname(__DIR__) . '/src/Mail/OfficeMailSendPreflight.php';
        header('Content-Type: text/plain; charset=UTF-8');
        header('X-Robots-Tag: noindex, nofollow');
        try {
          \Brebo\Office\Mail\OfficeMailSendPreflight::check($db, $operatorId, $mailboxId, $recipient, $subject, $bodyText);
          echo "SEND_PREFLIGHT=READY\nMAIL_SENDING=NOT_ATTEMPTED\n";
        } catch (Throwable $sendCheckError) {
          http_response_code(422);
          // Stable, non-sensitive failure codes; never expose SQL, session or transport details.
          $failureCode = 'VALIDATION_OR_PERMISSION';
          if (!\Brebo\Office\Mail\OfficeMailOutgoingPolicy::enabled()) {
            $failureCode = 'OUTBOUND_DISABLED';
          } elseif ($sendCheckError instanceof \InvalidArgumentException) {
            $failureCode = 'INVALID_MESSAGE_OR_SENDER';
          } elseif (str_contains($sendCheckError->getMessage(), 'Geen verzendrechten')) {
            $failureCode = 'SENDER_NOT_AUTHORIZED';
          } elseif (str_contains($sendCheckError->getMessage(), 'schema')) {
            $failureCode = 'SENDER_SCHEMA_NOT_READY';
          }
          echo "SEND_PREFLIGHT=BLOCKED\nREASON=".$failureCode."\nMAIL_SENDING=NOT_ATTEMPTED\n";
        }
        exit;
      }
      if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'save_draft') {
        if (!$draftsEnabled) { http_response_code(503); exit('Conceptopslag niet geactiveerd.'); }
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
        if (($origin !== '' && !hash_equals('https://' . $allowedHost,$origin))
          || ($origin === '' && !str_starts_with($referer,'https://' . $allowedHost . '/'))
          || !is_string($_POST['csrf'] ?? null)
          || !hash_equals($csrfToken,$_POST['csrf'])) {
          http_response_code(403); exit('Ongeldige aanvraag.');
        }
        $draftMessage = filter_var($_POST['message_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $draftType = $_POST['draft_type'] ?? '';
        $draftTo = $_POST['recipient'] ?? null;
        $draftSubject = $_POST['subject'] ?? null;
        $draftBody = $_POST['body_text'] ?? null;
        if (!is_int($draftMessage) || !in_array($draftType,['reply','forward'],true)
          || !is_string($draftTo) || strlen($draftTo)>1000 || preg_match('/[\\r\\n\\x00-\\x1F\\x7F]/', $draftTo)
          || ($draftTo !== '' && !filter_var(trim($draftTo), FILTER_VALIDATE_EMAIL))
          || !is_string($draftSubject) || strlen($draftSubject)>512 || preg_match('/[\\r\\n\\x00-\\x1F\\x7F]/', $draftSubject)
          || !is_string($draftBody) || strlen($draftBody)>2097152) {
          http_response_code(422); exit('Ongeldig concept.');
        }
        $allowedDraft = $db->prepare("SELECT 1 FROM office_mail_messages m
          JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
          WHERE m.id=:message AND b.active=1 AND
          ((b.mailbox_type='functional' AND EXISTS
            (SELECT 1 FROM office_mail_mailbox_access a WHERE a.mailbox_id=b.id
             AND a.operator_id=:operator AND a.can_read=1))
           OR (b.mailbox_type='personal' AND b.owner_operator_id=:owner))
          LIMIT 1");
        $allowedDraft->execute([':message'=>$draftMessage,':operator'=>$operatorId,':owner'=>$operatorId]);
        if (!$allowedDraft->fetchColumn()) { http_response_code(404); exit('Bericht niet toegankelijk.'); }
        $saveDraft = $db->prepare("INSERT INTO office_mail_drafts
          (operator_id,source_message_id,draft_type,recipient,subject,body_text)
          VALUES (:operator,:message,:type,:recipient,:subject,:body)
          ON DUPLICATE KEY UPDATE recipient=VALUES(recipient),subject=VALUES(subject),
            body_text=VALUES(body_text),updated_at=CURRENT_TIMESTAMP");
        $saveDraft->execute([':operator'=>$operatorId,':message'=>$draftMessage,
          ':type'=>$draftType,':recipient'=>$draftTo,':subject'=>$draftSubject,':body'=>$draftBody]);
        header('Location: /office-test/email?inspect_mail='.$draftMessage.'&draft=saved&draft_type='.$draftType.'#mail-compose',true,303);
        exit;
      }
      if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$mailAiRequested) {
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        if (($origin !== '' && !hash_equals('https://' . $allowedHost, $origin))
          || ($origin === '' && !str_starts_with($referer, 'https://' . $allowedHost . '/'))
          || !is_string($_POST['csrf'] ?? null)
          || !hash_equals($csrfToken, $_POST['csrf'])) {
          http_response_code(403); exit('Ongeldige aanvraag.');
        }
        $messageId = filter_var($_POST['message_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $module = $_POST['module'] ?? null;
        if (!is_int($messageId) || !is_string($module)) { http_response_code(422); exit('Ongeldige verplaatsing.'); }
        $moved = $board->move($messageId, $operatorId, $module);
        header('Location: /office-test/email?move=' . ($moved ? 'saved' : 'denied') . '#mailbord', true, 303);
        exit;
      }
      $mailPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>100000]]);
      $mailPage = is_int($mailPage) ? $mailPage : 1;
      $mailQuery = trim((string)($_GET['q'] ?? ''));
      $mailQuery = substr($mailQuery, 0, 120);
      $boardCards = $mailView === 'inbox' && $mailFolder !== 'drafts'
        ? $board->inboxCards($operatorId, $mailPage, $mailQuery, $mailFolder, $selectedMailbox, $mailStatesEnabled)
        : $board->cards($operatorId, 1);
      $allFolderCounts = $mailView === 'inbox'
        ? $board->folderCounts($operatorId, $selectedMailbox, $mailStatesEnabled) : [];
      require_once dirname(__DIR__).'/src/Crm/OfficeCrmMailRelationCandidates.php';
      $crmRecognizer=new \Brebo\Office\Crm\OfficeCrmMailRelationCandidates($db);
      // One bounded, ACL-scoped batch for this page, independent of subject, route or attachments.
      try {
        $crmMailRecognition=$crmRecognizer->forMessages(array_column($boardCards,'id'),$operatorId,static fn(string $id):bool=>true);
      } catch (Throwable $crmRecognitionError) {
        error_log('office_mail_crm_page_recognition_unavailable: '.$crmRecognitionError::class);
      }
      if ($mailStatesEnabled) {
        $stateStmt = $db->prepare("SELECT s.message_id,s.folder,s.is_read FROM office_mail_message_states s
          JOIN office_mail_messages m ON m.id=s.message_id JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
          WHERE s.operator_id=:operator AND b.active=1 AND
          ((b.mailbox_type='functional' AND EXISTS
            (SELECT 1 FROM office_mail_mailbox_access a WHERE a.mailbox_id=b.id AND a.operator_id=:access_operator AND a.can_read=1))
           OR (b.mailbox_type='personal' AND b.owner_operator_id=:owner))");
        $stateStmt->execute([':operator'=>$operatorId,':access_operator'=>$operatorId,':owner'=>$operatorId]);
        foreach ($stateStmt->fetchAll(PDO::FETCH_ASSOC) as $state) $mailStates[(int)$state['message_id']]=$state;
      }
      if ($draftsEnabled && $mailFolder === 'drafts') {
        $draftList = $db->prepare("SELECT d.source_message_id,d.draft_type,d.subject,d.updated_at
          FROM office_mail_drafts d JOIN office_mail_messages m ON m.id=d.source_message_id
          JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
          WHERE d.operator_id=:operator AND b.active=1 AND
          ((b.mailbox_type='functional' AND EXISTS
            (SELECT 1 FROM office_mail_mailbox_access a WHERE a.mailbox_id=b.id AND a.operator_id=:access_operator AND a.can_read=1))
           OR (b.mailbox_type='personal' AND b.owner_operator_id=:owner))
          ORDER BY d.updated_at DESC LIMIT 200");
        $draftList->execute([':operator'=>$operatorId,':access_operator'=>$operatorId,':owner'=>$operatorId]);
        $folderDrafts=$draftList->fetchAll(PDO::FETCH_ASSOC);
      }
      $selectedMailId = $mailAiMessageId ?? filter_var($_GET['inspect_mail'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
      // Keep the category board visible until a message is explicitly opened.
      if (is_int($selectedMailId)) {
        require_once dirname(__DIR__) . '/src/Mail/OfficeMailDuplicateCandidates.php';
        $duplicateCandidates = (new \Brebo\Office\Mail\OfficeMailDuplicateCandidates($db))->forMessage($selectedMailId, $operatorId);
        // CRM recognition is read-only and never runs for personal mail.
        // Project links can refer to older messages outside the first inbox page.
        // Direct selection rechecks the original mailbox ACL before opening.
        $selectedCard = $board->cardById($selectedMailId,$operatorId);
        if ($selectedCard !== null) {
          // Load the message only after the selected card was verified as visible.
          $openStmt = $db->prepare("SELECT m.sender,m.recipient,m.subject,m.received_at,m.body_text
              FROM office_mail_messages m JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
              WHERE m.id=:id AND b.active=1 AND
              ((b.mailbox_type='functional' AND EXISTS
                (SELECT 1 FROM office_mail_mailbox_access a WHERE a.mailbox_id=b.id
                 AND a.operator_id=:operator AND a.can_read=1))
               OR (b.mailbox_type='personal' AND b.owner_operator_id=:owner))
              LIMIT 1");
          $openStmt->execute([':id'=>$selectedMailId,':operator'=>$operatorId,':owner'=>$operatorId]);
          $openedMessage = $openStmt->fetch(PDO::FETCH_ASSOC) ?: null;
          if ($openedMessage !== null && $draftsEnabled) {
            $draftStmt = $db->prepare("SELECT draft_type,recipient,subject,body_text,updated_at
              FROM office_mail_drafts WHERE operator_id=:operator AND source_message_id=:message");
            $draftStmt->execute([':operator'=>$operatorId,':message'=>$selectedMailId]);
            foreach ($draftStmt->fetchAll(PDO::FETCH_ASSOC) as $draftRow) {
              $savedDrafts[(string)$draftRow['draft_type']] = $draftRow;
            }
          }
          if ($openedMessage !== null) {
            try {
              $attachmentStmt = $db->prepare("SELECT att.id,att.filename,att.content_type,att.byte_size,att.sha256
                FROM office_mail_attachments att
                INNER JOIN office_mail_messages m ON m.id=att.message_id
                INNER JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
                WHERE m.id=:message AND b.active=1 AND
                  ((b.mailbox_type='functional' AND EXISTS
                    (SELECT 1 FROM office_mail_mailbox_access a WHERE a.mailbox_id=b.id
                     AND a.operator_id=:operator AND a.can_read=1))
                   OR (b.mailbox_type='personal' AND b.owner_operator_id=:owner))
                ORDER BY att.id LIMIT 100");
              $attachmentStmt->execute([':message'=>$selectedMailId,':operator'=>$operatorId,':owner'=>$operatorId]);
              $openedAttachments = $attachmentStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
              $attachmentStatus = 'checked';
              // Compare only attachment hashes of messages visible to this operator.
              // No storage keys or binary content are returned.
              if ($openedAttachments !== []) {
                $hashes = array_values(array_unique(array_filter(
                  array_column($openedAttachments, 'sha256'),
                  static fn($hash):bool => is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash) === 1
                )));
                if ($hashes !== []) {
                  $hashPlaceholders = implode(',', array_fill(0, count($hashes), '?'));
                  $duplicateSql = "SELECT att.sha256,COUNT(DISTINCT att.message_id) AS message_count
                    FROM office_mail_attachments att
                    JOIN office_mail_messages m ON m.id=att.message_id
                    JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
                    WHERE att.sha256 IN ($hashPlaceholders) AND b.active=1 AND
                    ((b.mailbox_type='functional' AND EXISTS
                      (SELECT 1 FROM office_mail_mailbox_access a
                       WHERE a.mailbox_id=b.id AND a.operator_id=? AND a.can_read=1))
                     OR (b.mailbox_type='personal' AND b.owner_operator_id=?))
                    GROUP BY att.sha256";
                  $duplicateStmt = $db->prepare($duplicateSql);
                  $duplicateStmt->execute(array_merge($hashes, [$operatorId,$operatorId]));
                  foreach ($duplicateStmt->fetchAll(PDO::FETCH_ASSOC) as $hashRow) {
                    $attachmentDuplicateCounts[(string)$hashRow['sha256']] = (int)$hashRow['message_count'];
                  }
                }
              }
            } catch (Throwable $attachmentError) {
              error_log('office_mail_attachment_metadata_unavailable: ' . $attachmentError::class);
              $attachmentStatus = 'unavailable';
            }
          }
        }
        if ($selectedCard !== null && (string)$selectedCard['module_key'] !== 'prive'
            && getenv('OFFICE_NATIVE_PROJECTS_ENABLED') === 'enabled'
            && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') === 'enabled') {
          try {
            require_once dirname(__DIR__) . '/src/Mail/OfficeMailBuildingProjectRecognition.php';
            // Read the stored body only after mailbox-level authorization.
            // No body is rendered or logged; limit extraction to 16 KB.
            $mailText = (string)$selectedCard['subject'];
            $bodyStmt = $db->prepare("SELECT m.body_text FROM office_mail_messages m
                INNER JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
                WHERE m.id=:message AND b.active=1 AND b.mailbox_type='functional'
                AND EXISTS (SELECT 1 FROM office_mail_mailbox_access a
                  WHERE a.mailbox_id=b.id AND a.operator_id=:operator AND a.can_read=1)
                LIMIT 1");
            $bodyStmt->execute([':message'=>$selectedMailId,':operator'=>$operatorId]);
            $storedBody = $bodyStmt->fetchColumn();
            if (is_string($storedBody) && $storedBody !== '') {
              $mailText .= " " . substr($storedBody, 0, 16384);
            }
            $buildingProjectCandidates = (new \Brebo\Office\Mail\OfficeMailBuildingProjectRecognition($db))
              ->forSubject($mailText, $operatorId);
            $buildingRecognitionStatus = 'checked';
          } catch (Throwable $buildingRecognitionError) {
            error_log('office_mail_building_recognition_unavailable: ' . $buildingRecognitionError::class);
            $buildingRecognitionStatus = 'unavailable';
          }
        }
        if ($selectedCard !== null && (string)$selectedCard['module_key'] !== 'prive'
            && getenv('OFFICE_TEST_CRM_ENABLED') === 'enabled'
            && getenv('OFFICE_CRM_AUTH_MODE') === 'session_only'
            && getenv('OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED') === 'enabled') {
          $activeOperator = $db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 LIMIT 1');
          $activeOperator->execute([$operatorId]);
          if ($activeOperator->fetchColumn() !== false) {
            require_once dirname(__DIR__) . '/src/Crm/OfficeCrmMailRelationCandidates.php';
            try {
              // CRM currently grants active Office operators access to the relation list.
              $openedCrmRecognition=$crmMailRecognition[$selectedMailId]??($crmRecognizer->forMessages([$selectedMailId],$operatorId,static fn(string $id):bool=>true)[$selectedMailId]??null);
              if($openedCrmRecognition!==null){
                $crmRelationCandidates=$openedCrmRecognition['candidates'];
                $crmRecognitionStatus='checked';
              }
            } catch (Throwable $crmRecognitionError) {
              error_log('office_mail_crm_recognition_unavailable: ' . $crmRecognitionError::class);
              $crmRecognitionStatus = 'unavailable';
            }
          }
        }

      }
    } elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
      http_response_code(503); exit('Mailbord niet actief.');
    }
    $requested = filter_var($_GET['mailbox'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (is_int($requested)) $messages = $mailRepo->inbox($requested, $operatorId);
  }
} catch (Throwable $e) {
  error_log('office_mail_home_unavailable: ' . $e::class);
  http_response_code(503);
  exit('E-mail tijdelijk niet beschikbaar.');
}
$reviewEnabled = getenv('OFFICE_PERSONAL_MAIL_REVIEW_IDENTITY_VERIFIED') === 'enabled';
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>E-mail - BREBO Office</title>
</head><body class="office-mail-page"><main>
<h1>E-mail</h1>

<div class="mail-toolbar" role="search">
<label for="mail-search"><strong>Zoeken in e-mailbord</strong></label>
<form method="get" action="/office-test/email" class="mail-search-form"><input type="hidden" name="folder" value="<?= htmlspecialchars($mailFolder,ENT_QUOTES,'UTF-8') ?>"><?php if ($selectedMailbox !== null): ?><input type="hidden" name="mailbox" value="<?= (int)$selectedMailbox ?>"><?php endif; ?><input id="mail-search" name="q" type="search" maxlength="120" value="<?= htmlspecialchars((string)($mailQuery ?? ''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>" placeholder="Zoek in alle berichten" autocomplete="off"><button type="submit">Zoeken</button></form>
<?php foreach ($mailboxes as $mailbox): ?>
<a href="/office-test/email?folder=<?= $mailFolder ?>&amp;mailbox=<?= (int)$mailbox['id'] ?>"><?= htmlspecialchars((string)$mailbox['label'], ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></a>
<?php endforeach; ?>
<a href="/office-test/email">Postvak IN</a> <a href="/office-test/email?view=board">Werkverdeling</a>
<span class="muted">Persoonlijke push: nog niet aangesloten</span>
</div>
<?php if (!$mailSchemaReady): ?>
<section class="candidate-panel" role="status" aria-label="E-mail nog niet geactiveerd">
<h2>Postvak IN nog niet beschikbaar</h2>
<p>De Mail-database is voor deze testomgeving nog niet vrijgegeven. De inbox blijft uitgeschakeld totdat de tabellen en toegangsrechten gecontroleerd zijn.</p>
<p class="muted">Beheercontrole: voer de bestaande read-only CLI-preflight <code>office-independent/bin/office-mail-preflight.php</code> uit met de Office-test configuratie. Activeer geen mailflags zonder een geslaagde schemacontrole.</p>
</section>
<?php endif; ?>
<?php if ($mailSchemaReady): ?>
<section id="mailbord"><h2><?= $mailView === "board" ? "Werkverdeling per module" : ($mailFolder === "sent" ? "Verzonden" : "Postvak IN") ?></h2><p class="muted">Persoonlijke berichten blijven privé. Office-labels zijn werkverdeling, geen afzonderlijke mailboxen.</p>
<?php if (!$boardEnabled): ?><p class="status">Modulebord-database nog niet geactiveerd.</p>
<?php else: ?>
<div class="mail-workspace<?= $openedMessage !== null ? ' is-open' : '' ?><?= $mailView === 'inbox' ? ' is-inbox' : '' ?>">
<?php if ($openedMessage !== null): ?>
<?php if ($mailView === 'board'): ?>
<div class="mail-thread-list" aria-label="Berichten in huidige module">
<a class="back-link" href="/office-test/email<?= $mailView === "board" ? "?view=board" : "?folder=".$mailFolder ?>#mailbord">← Terug naar overzicht</a>
<h3><?= htmlspecialchars((string)($selectedCard['module_key'] ?? 'E-mail'),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></h3>
<?php foreach ($boardCards as $threadCard): if ($mailView === 'board' && $threadCard['module_key'] !== $selectedCard['module_key']) continue; ?>
<a class="thread-item<?= (int)$threadCard['id']===$selectedMailId ? ' active' : '' ?>" href="/office-test/email?inspect_mail=<?= (int)$threadCard['id'] ?><?= $mailView === "board" ? "&amp;view=board" : "" ?>#mailbord">
<strong><?= htmlspecialchars((string)$threadCard['subject'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></strong>
<small><?= htmlspecialchars((string)$threadCard['sender'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></small>
</a>
<?php endforeach; ?>
</div>
<?php endif; ?>
<article class="mail-reading" aria-label="Geopende e-mail">
<?php if (($_GET['context_saved']??'')==='1'): ?><p role="status">Dossierkoppeling bijgewerkt.</p><?php endif; ?>
<h2><?= htmlspecialchars((string)$openedMessage['subject'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></h2>
<p><strong>Van:</strong> <?= htmlspecialchars((string)$openedMessage['sender'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></p>
<p><strong>Aan:</strong> <?= htmlspecialchars((string)$openedMessage['recipient'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></p>
<?php if($openedCrmRecognition!==null): ?>
<div class="candidate-panel" aria-label="CRM-relatieherkenning">
<h3>CRM-relatieherkenning</h3>
<p><strong><?= htmlspecialchars(\Brebo\Office\Crm\OfficeCrmMailRelationCandidates::label($openedCrmRecognition),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></strong></p>
<?php if(isset($openedCrmRecognition['receipt_checked_at'])):?>
<p class="muted">Automatische importcontrole: <?= htmlspecialchars($openedCrmRecognition['receipt_checked_at'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?> UTC. Het getoonde relatievoorstel is opnieuw gecontroleerd tegen het actuele CRM.</p>
<?php endif?>
<?php if($openedCrmRecognition['forwarded']):?><p>Doorgestuurd bericht. Oorspronkelijke afzender uit berichttekst: <?= htmlspecialchars($openedCrmRecognition['address']?:'niet eenduidig',ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>. Controleer deze identiteit; de doorstuurder is niet automatisch de leverancier.</p><?php endif?>
<?php if($crmRelationCandidates!==[]):?><ul><?php foreach($crmRelationCandidates as$c):?>
<li><a href="/office-test/crm/relaties/detail?id=<?= urlencode($c['id']) ?>"><?= htmlspecialchars($c['display_name'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></a> · <?= $c['supplier']?'Leverancier':'Geen leveranciersrol' ?> · <?= htmlspecialchars($c['status'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?> — <?= htmlspecialchars($c['reason'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></li>
<?php endforeach?></ul><?php endif?>
<?php if($openedCrmRecognition['may_create']&&getenv('OFFICE_CRM_RELATIONS_WRITE_ENABLED')==='enabled'):?>
<p><a href="/office-test/crm/relaties/nieuw?mail_message_id=<?= (int)$selectedMailId ?>">Nieuwe relatie voorstellen vanuit deze e-mail</a></p>
<?php endif?>
<p class="muted">Herkenning is een voorstel; nooit automatisch een leveranciersrol, nieuwe relatie of dossierkoppeling.</p>
</div>
<?php elseif($crmRecognitionStatus==='unavailable'):?><p class="muted">CRM-relatieherkenning tijdelijk niet beschikbaar.</p><?php endif?>
<p class="muted"><?= htmlspecialchars((string)$openedMessage['received_at'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></p>
<hr>
<div class="mail-reader-tools"><button type="button" id="mail-print">Bericht afdrukken</button><button type="button" id="mail-copy-body">Berichttekst kopiëren</button><span id="mail-reader-feedback" role="status" aria-live="polite"></span></div>

<?php if ($mailStatesEnabled && $mailView === 'inbox'): ?>
<form method="post" action="/office-test/email" class="mail-state-actions">
<input type="hidden" name="action" value="mail_state">
<input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>">
<input type="hidden" name="message_id" value="<?= (int)$selectedMailId ?>">
<input type="hidden" name="return_folder" value="<?= htmlspecialchars($mailFolder,ENT_QUOTES,'UTF-8') ?>">
<?php $openedState=$mailStates[(int)$selectedMailId] ?? ['folder'=>'inbox','is_read'=>0]; ?>
<?php if ((int)$openedState['is_read'] === 0): ?><button type="submit" name="state_action" value="read">Markeer gelezen</button><?php else: ?><button type="submit" name="state_action" value="unread">Markeer ongelezen</button><?php endif; ?>
<?php if ($openedState['folder'] !== 'archive'): ?><button type="submit" name="state_action" value="archive">Archiveren</button><?php endif; ?>
<?php if ($openedState['folder'] !== 'trash'): ?><button type="submit" name="state_action" value="trash">Prullenbak</button><?php endif; ?>
<?php if ($openedState['folder'] !== 'spam'): ?><button type="submit" name="state_action" value="spam">Ongewenst</button><?php endif; ?>
<?php if ($openedState['folder'] !== 'inbox'): ?><button type="submit" name="state_action" value="restore">Terug naar Postvak IN</button><?php endif; ?>
</form>
<?php endif; ?>
<section class="mail-attachments" aria-label="Bijlagen">
<h3>Bijlagen</h3>
<?php if ($attachmentStatus === 'unavailable'): ?>
<p class="muted">Bijlagegegevens tijdelijk niet beschikbaar.</p>
<?php elseif ($openedAttachments === []): ?>
<p class="muted">Geen opgeslagen bijlagen bij dit bericht.</p>
<?php else: ?>
<ul><?php foreach ($openedAttachments as $attachment): ?>
<li><strong><?= htmlspecialchars((string)$attachment['filename'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></strong>
<?php if (getenv('OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT')): ?>
<a href="/office-test/email?download_attachment=<?= (int)$attachment['id'] ?>" aria-label="Download bijlage">Download</a>
<?php endif; ?>
<small><?= htmlspecialchars((string)$attachment['content_type'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?> · <?= number_format((int)$attachment['byte_size']/1024,1,',','.') ?> KB</small>
<?php if (($attachmentDuplicateCounts[(string)$attachment['sha256']] ?? 0) > 1): ?>
<small class="status">Zelfde bestand aangetroffen in <?= (int)$attachmentDuplicateCounts[(string)$attachment['sha256']] ?> toegankelijke berichten</small>
<?php endif; ?></li>
<?php endforeach; ?></ul>
<p class="muted">Downloaden is alleen beschikbaar wanneer de private bijlagenopslag is geconfigureerd en het originele bestand aanwezig en intact is.</p>
<?php endif; ?>
</section>
<?php if (($selectedCard['module_key']??'prive')!=='prive'): ?>
<section id="mail-ai" class="mail-attachments" aria-label="AI-leesvoorstel">
<h3>AI-leesvoorstel</h3>
<?php if (!$mailAiAvailable): ?>
<p class="muted">AI-lezen nog niet vrijgegeven.</p>
<?php else: ?>
<p>Laat dit ene zakelijke bericht herkennen. Er wordt niets geboekt, gekoppeld of verzonden.</p>
<form method="post" action="/office-test/email?inspect_mail=<?= (int)$selectedMailId ?>#mail-ai" class="mail-review-form">
<input type="hidden" name="action" value="mail_ai_preview">
<input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>">
<input type="hidden" name="message_id" value="<?= (int)$selectedMailId ?>">
<label for="mail-ai-attachment">Bron voor herkenning</label>
<select id="mail-ai-attachment" name="attachment_id">
<option value="">Alleen onderwerp en berichttekst</option>
<?php if (\Brebo\Office\Mail\OfficeMailAiPreview::pdfEnabled()): foreach ($openedAttachments as $attachment):
if ($attachment['content_type']!=='application/pdf'||(int)$attachment['byte_size']<5||(int)$attachment['byte_size']>10485760) continue; ?>
<option value="<?= (int)$attachment['id'] ?>"<?= ($mailAiResult['attachment_id']??null)===(int)$attachment['id']?' selected':'' ?>>Bericht + <?= htmlspecialchars((string)$attachment['filename'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></option>
<?php endforeach; endif; ?>
</select>
<p><label><input type="checkbox" name="business_confirmation" value="1" required> Ik heb de geselecteerde bron gecontroleerd: uitsluitend zakelijke inhoud die via de bestaande AI- en eventueel documentdienst verwerkt mag worden. Geen privémail.</label></p>
<button type="submit">Lees en herken</button>
</form>
<?php if ($mailAiError): ?><p role="status">Geen AI-voorstel ontvangen. Controleer de bron, AI- en documentconfiguratie.</p><?php endif; ?>
<?php if ($mailAiResult!==null&&$selectedMailId===$mailAiMessageId):
$intentLabels=['new_enquiry'=>'Nieuwe aanvraag (CRM)','quote_request'=>'Offerteaanvraag (CRM)','quote_acceptance'=>'Offerteacceptatie controleren','direct_order'=>'Opdracht controleren','project_correspondence'=>'Projectcorrespondentie','invoice'=>'Factuur (FinanceCenter)','inspection_request'=>'Inspectieaanvraag','other'=>'Handmatig beoordelen'];
$invoiceLabels=['supplier'=>'Leverancier','invoice_number'=>'Factuurnummer','invoice_date'=>'Factuurdatum','amount_ex_vat'=>'Totaal exclusief btw','vat_amount'=>'Btw-bedrag','amount_inc_vat'=>'Totaal inclusief btw','iban'=>'IBAN (controleer onafhankelijk)'];
?>
<h4>Voorstel — menselijke beoordeling verplicht</h4>
<p><strong><?= htmlspecialchars($intentLabels[$mailAiResult['commercial']['intent']]??'Handmatig beoordelen',ENT_QUOTES,'UTF-8') ?></strong></p>
<p><?= htmlspecialchars($mailAiResult['summary'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></p>
<?php if ($mailAiResult['evidence']!==null): ?><p><strong>Bronfragment:</strong> <?= htmlspecialchars($mailAiResult['evidence'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></p><?php endif; ?>
<p class="muted"><?= $mailAiResult['attachment_id']===null?'Berichttekst':'Bericht en geselecteerde PDF' ?>. <?= $mailAiResult['source']['sourceTruncated']?'De bron is begrensd; ontbrekende tekst is niet beoordeeld. ':'' ?>Bronhash: <?= htmlspecialchars($mailAiResult['source']['sourceSha256'],ENT_QUOTES,'UTF-8') ?></p>
<?php if ($mailAiResult['commercial']['intent']==='invoice'): ?>
<h4>Uitgelezen factuurvelden (concept)</h4>
<?php if ($mailAiResult['invoice']===[]): ?><p>Geen voldoende betrouwbare factuurvelden gevonden. Controleer het origineel.</p><?php endif; ?>
<dl class="mail-invoice-fields"><?php foreach ($invoiceLabels as $key=>$label): ?>
<dt><?= htmlspecialchars($label,ENT_QUOTES,'UTF-8') ?></dt>
<dd><?php if (isset($mailAiResult['invoice'][$key])): ?><?= htmlspecialchars((string)$mailAiResult['invoice'][$key]['value'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?><?php if (isset($mailAiResult['invoice'][$key]['evidence'])): ?><small><?= $key==='invoice_number'&&isset($mailAiResult['invoice_number_source'])?'Bron (lokale PDF-tekst): ':'Bron: ' ?><?= htmlspecialchars($mailAiResult['invoice'][$key]['evidence'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></small><?php endif; ?><?php else: ?><span class="muted">Niet vastgesteld — controleer origineel</span><?php endif; ?></dd>
<?php endforeach; ?></dl>
<?php if (isset($mailAiResult['invoice_number_source'])): ?>
<p class="muted">Factuurnummer uit de lokale tekstlaag van exact dezelfde gecontroleerde PDF. Bronhash tekstlaag: <?= htmlspecialchars($mailAiResult['invoice_number_source']['sourceSha256'],ENT_QUOTES,'UTF-8') ?></p>
<?php endif; ?>
<?php if (is_string($mailAiResult['pdf_review_text']??null)): ?>
<details class="mail-body-more"><summary>Bekijk uitgelezen PDF-tekst (factuurnummer niet vastgesteld)</summary>
<p class="muted">Alleen de reeds geselecteerde zakelijke PDF-tekst; niet opgeslagen als nieuw dossier. Controleer het origineel.</p>
<div class="mail-body"><?= htmlspecialchars($mailAiResult['pdf_review_text'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></div>
</details>
<?php endif; ?>
<?php foreach ($mailAiResult['invoice_warnings']??[] as $warning): ?><p role="status"><?= htmlspecialchars($warning,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></p><?php endforeach; ?>
<?php endif; ?>
<p class="muted">Dit is een tijdelijk leesvoorstel. Er is geen dossier of factuur aangemaakt; het originele bericht blijft ongewijzigd.</p>
<?php endif; ?>
<?php endif; ?>
</section>
<?php endif; ?>
<?php
require_once dirname(__DIR__).'/src/Mail/OfficeMailReadingView.php';
$mailReading=\Brebo\Office\Mail\OfficeMailReadingView::parts((string)($openedMessage['body_text'] ?: 'Geen platte berichttekst beschikbaar.'));
?>
<section class="mail-attachments mail-message-content" aria-label="Berichttekst">
<h3>Berichttekst</h3>
<?php if ($mailReading['head']!==''): ?><div class="mail-body"><?= htmlspecialchars($mailReading['head'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></div><?php else: ?><p class="muted">Geen aanvullende berichttekst.</p><?php endif; ?>
<?php if ($mailReading['rest']!==''): ?>
<details class="mail-body-more"><summary>Volledige berichttekst, handtekening en doorgestuurd bericht</summary>
<div class="mail-body"><?= htmlspecialchars($mailReading['rest'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></div>
</details>
<?php endif; ?>
</section>
<div class="mail-reply-actions">
<button type="button" class="mail-compose-open" data-action="reply">Beantwoorden</button>
<button type="button" class="mail-compose-open" data-action="forward">Doorsturen</button>
</div>
<?php
$quotationCompose = is_string($_GET['quotation_number'] ?? null) ? trim($_GET['quotation_number']) : '';
if ($quotationCompose !== '' && !preg_match('/^O-[0-9]{6,18}-[0-9]{2,9}$/D', $quotationCompose)) $quotationCompose = '';
if ($quotationCompose !== '') {
  // A URL parameter is not authorization: verify access before pre-filling the composer.
  try {
    $parts = explode('-', $quotationCompose);
    $lookup = $db->prepare("SELECT n.quotation_id
      FROM office_order_quotation_numbers n
      JOIN office_quotations q ON q.id=n.quotation_id
      JOIN office_quotation_budget_bindings b ON b.quotation_id=n.quotation_id AND b.quotation_version=n.quotation_version
      JOIN office_calc_crm_drafts d ON d.id=b.draft_id AND d.opportunity_id=q.opportunity_id
      JOIN office_operator_accounts a ON a.id=? AND a.active=1 AND a.can_edit_crm=1
      WHERE n.series_id=? AND n.offer_revision=? AND b.opportunity_id=q.opportunity_id
        AND (d.created_by=a.id OR EXISTS (SELECT 1 FROM office_calc_crm_draft_collaborators c WHERE c.draft_id=d.id AND c.operator_id=a.id))
      LIMIT 2");
    $lookup->execute([$operatorId,(int)$parts[1],(int)$parts[2]]);
    if (count($lookup->fetchAll(PDO::FETCH_COLUMN)) !== 1) $quotationCompose = '';
  } catch (\Throwable $e) {
    $quotationCompose = '';
  }
}

?>
<?php $quotationRecipient = '';
if ($quotationCompose !== '' && is_string($_GET['recipient'] ?? null)) {
  $candidate = trim($_GET['recipient']);
  if (filter_var($candidate, FILTER_VALIDATE_EMAIL) && strlen($candidate) <= 254) {
    $quotationRecipient = $candidate;
  }
}
 ?>
<section id="mail-compose" class="mail-compose" <?= $quotationCompose !== '' ? '' : 'hidden' ?> aria-label="E-mailconcept">
<form method="post" action="/office-test/email">

<input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>">
<input type="hidden" name="message_id" value="<?= (int)$selectedMailId ?>">
<?php foreach ($openedAttachments as $attachment): if (strtolower((string)$attachment['content_type']) === 'application/pdf'): ?>
<label hidden class="mail-forward-pdf"><input type="radio" name="forward_pdf_id" value="<?= (int)$attachment['id'] ?>" checked> <?= htmlspecialchars((string)$attachment['filename'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></label>
<?php endif; endforeach; ?>
<input type="hidden" id="mail-compose-type" name="draft_type" value="reply">
<input type="hidden" name="send_nonce" value="<?= bin2hex(random_bytes(16)) ?>">
<h3 id="mail-compose-heading">Concept</h3>
<label for="mail-compose-mailbox">Afzenderaccount</label>
<select id="mail-compose-mailbox" name="mailbox_id">
<option value="">Kies een account</option>
<?php foreach ($mailboxes as $composeMailbox): ?>
<option value="<?= (int)$composeMailbox['id'] ?>"<?= $selectedMailbox === (int)$composeMailbox['id'] ? ' selected' : '' ?>><?= htmlspecialchars((string)$composeMailbox['label'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></option>
<?php endforeach; ?>
</select>
<p class="muted">Verzenden wordt pas beschikbaar na activering van de mailgateway.</p>
<label for="mail-compose-to">Aan</label>
<input id="mail-compose-to" name="recipient" type="text" autocomplete="off" placeholder="E-mailadres" value="<?= htmlspecialchars($quotationRecipient,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>">
<?php if (getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')==='enabled'): ?>
<label for="mail-quotation-number">Vrijgegeven offerte als PDF bijvoegen (optioneel)</label>
<input id="mail-quotation-number" name="quotation_number" type="text" placeholder="O-000123-01" value="<?= htmlspecialchars($quotationCompose,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>">
<?php endif; ?>
<label for="mail-compose-subject">Onderwerp</label>
<input id="mail-compose-subject" name="subject" type="text" value="<?= $quotationCompose !== '' ? htmlspecialchars('Offerte '.$quotationCompose,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') : '' ?>">
<label for="mail-compose-body">Bericht</label>
<textarea id="mail-compose-body" name="body_text" rows="9" placeholder="Schrijf je bericht..."></textarea>
<div class="mail-reply-actions">
<?php if ($draftsEnabled): ?><button type="submit" name="action" value="save_draft">Concept opslaan in Office</button><?php endif; ?>
<button type="submit" name="action" value="check_send">Verzending controleren (niet verzenden)</button>
<?php if (getenv('OFFICE_MAIL_OUTBOUND_ENABLED') === 'enabled' && getenv('OFFICE_MAIL_TRANSPORT_ENABLED') === 'enabled'): ?>
<button type="submit" name="action" value="send_mail" onclick="return confirm('Dit bericht daadwerkelijk verzenden?')">Verzenden</button>
<?php endif; ?>
<button type="button" id="mail-compose-copy">Kopieer concept</button>
<button type="button" id="mail-compose-close">Sluiten</button>
</div>
<p id="mail-compose-status" class="muted" role="status"></p>
</form>
</section>
<script type="application/json" id="mail-compose-source"><?= json_encode([
 'sender'=>(string)$openedMessage['sender'],
 'recipient'=>(string)$openedMessage['recipient'],
 'subject'=>(string)$openedMessage['subject'],
 'received_at'=>(string)$openedMessage['received_at'],
 'body'=>(string)($openedMessage['body_text'] ?? ''),
 'drafts'=>$savedDrafts,
 'saved'=>($_GET['draft'] ?? '') === 'saved',
 'saved_type'=>in_array(($_GET['draft_type'] ?? ''), ['reply','forward'], true) ? $_GET['draft_type'] : 'reply',
], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
</article>
<?php endif; ?>
<?php if ($mailView === 'board'): ?>
<aside class="mail-detail" aria-label="Dossierherkenning">
<?php if (is_int($selectedMailId)): ?>
<div class="candidate-panel"><h3>Automatische dubbelingencontrole - bericht #<?= (int)$selectedMailId ?></h3>
<p class="muted">Dit zijn uitsluitend mogelijke vervolgberichten met dezelfde afzender en hetzelfde onderwerp. Er wordt niets automatisch gekoppeld of aangemaakt.</p>
<h4>CRM-relatieherkenning</h4>
<?php if ($crmRecognitionStatus === 'checked'&&$openedCrmRecognition!==null): ?>
<p><?= htmlspecialchars(\Brebo\Office\Crm\OfficeCrmMailRelationCandidates::label($openedCrmRecognition),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>. Zie de relatievoorstellen bij het geopende bericht.</p>
<?php elseif ($crmRecognitionStatus === 'unavailable'): ?><p>CRM-herkenning tijdelijk niet beschikbaar; e-mailcontrole blijft actief.</p>
<?php else: ?><p>CRM-herkenning niet actief of geen toegang (privéberichten worden niet gecontroleerd).</p><?php endif; ?>
<h4>Dossiervoorstellen: gebouwen en projecten</h4>
<?php if ($selectedCard !== null && (string)$selectedCard['module_key'] !== 'prive'): ?>
<form method="post" action="/office-test/email#mailbord" class="mail-review-form">
<input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>">
<input type="hidden" name="message_id" value="<?= (int)$selectedMailId ?>">
<input type="hidden" name="module" value="nieuw">
<button type="submit">Later beoordelen (naar Nieuw)</button>
</form>
<?php endif; ?>
<p class="muted">Controleer alle gevonden adressen. Open het bestaande gebouw of CRM-dossier om de juiste vervolgactie te bepalen. Automatisch koppelen is uitgeschakeld.</p>
<?php if ($buildingRecognitionStatus === 'checked'): ?>
<?php if ($buildingProjectCandidates['buildings'] === []): ?><p>Geen toegankelijk gebouw gevonden op basis van postcodes in onderwerp of berichttekst.</p>
<?php else: ?>
<ul><?php foreach ($buildingProjectCandidates['buildings'] as $buildingCandidate): ?>
<li><a href="/office-test/gebouwen?id=<?= (int)$buildingCandidate['id'] ?>"><?= htmlspecialchars((string)$buildingCandidate['building_name'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></a> — <?= htmlspecialchars((string)$buildingCandidate['street_address'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>, <?= htmlspecialchars((string)$buildingCandidate['postal_code'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?> <?= htmlspecialchars((string)$buildingCandidate['city'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></li>
<?php endforeach; ?></ul>
<?php if ($buildingProjectCandidates['projects'] !== []): ?><p>Toegankelijke projecten bij deze gebouwen:</p><ul>
<?php foreach ($buildingProjectCandidates['projects'] as $projectCandidate): ?>
<li>Project #<?= (int)$projectCandidate['project_id'] ?> (gebouw #<?= (int)$projectCandidate['building_id'] ?>)</li>
<?php endforeach; ?></ul><?php endif; ?>
<p class="muted">Bij meerdere postcodes worden alle toegankelijke kandidaten getoond. Controleer straat, huisnummer en toevoeging voordat je een dossier kiest.</p>
<?php endif; ?>
<?php elseif ($buildingRecognitionStatus === 'unavailable'): ?><p>Gebouwenherkenning tijdelijk niet beschikbaar.</p>
<?php else: ?><p>Gebouwenherkenning niet actief of privébericht.</p><?php endif; ?>
<h4>Mogelijk eerdere e-mails</h4>
<?php if ($duplicateCandidates === []): ?><p>Geen overeenkomende e-mails gevonden in de gecontroleerde selectie.</p>
<?php else: ?><ul><?php foreach ($duplicateCandidates as $candidate): ?><li><strong><?= htmlspecialchars($candidate['subject'], ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></strong> - <?= htmlspecialchars($candidate['received_at'], ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?> (bericht #<?= (int)$candidate['id'] ?>)</li><?php endforeach; ?></ul><?php endif; ?>
</div>
<?php endif; ?>
</aside>
<?php endif; ?>
<?php if ($openedMessage === null && ($_GET['move'] ?? '') === 'saved'): ?><p>Bericht verplaatst. De wijziging is vastgelegd.</p><?php endif; ?>
<?php if ($openedMessage === null): ?>
<?php if ($mailView === 'inbox'): ?>
<?php
$folderCounts=$allFolderCounts;
$folderLabels=['inbox'=>'Postvak IN','unread'=>'Ongelezen','drafts'=>'Concepten','sent'=>'Verzonden','archive'=>'Archief','spam'=>'Ongewenst','trash'=>'Prullenbak'];
?>
<div class="mail-folder-layout">
<nav class="mail-folder-nav" aria-label="Postvakken">
<details class="mail-nav-section" open>
<summary>Mappen</summary>
<div class="mail-nav-links">
<?php foreach ($folderLabels as $folderKey=>$folderLabel): ?>
<a href="/office-test/email?folder=<?= $folderKey ?><?= $selectedMailbox !== null ? '&amp;mailbox='.(int)$selectedMailbox : '' ?>"<?= $mailFolder === $folderKey ? ' aria-current="page"' : '' ?>><span><?= $folderLabel ?></span><?php if ($folderKey !== 'drafts' && $folderKey !== 'sent' && ($mailStatesEnabled || $folderKey === 'inbox')): ?><small><?= (int)($folderCounts[$folderKey] ?? 0) ?></small><?php endif; ?></a>
<?php endforeach; ?>
</div>
</details>
<details class="mail-nav-section" open>
<summary>Accounts</summary>
<div class="mail-nav-links">
<a href="/office-test/email?folder=<?= $mailFolder ?>"<?= $selectedMailbox === null ? ' aria-current="page"' : '' ?>>Alle toegankelijke accounts</a>
<?php foreach ($mailboxes as $mailbox): ?>
<a href="/office-test/email?folder=<?= $mailFolder ?>&amp;mailbox=<?= (int)$mailbox['id'] ?>"<?= $selectedMailbox === (int)$mailbox['id'] ? ' aria-current="page"' : '' ?>><?= htmlspecialchars((string)$mailbox['label'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></a>
<?php endforeach; ?>
</div>
</details>
<small class="muted">Mappen zijn persoonlijke Office-weergaven.</small>
</nav>
<div class="mail-inbox-panel">
<?php if ($mailFolder === 'sent'): ?>
<?php
  require_once dirname(__DIR__) . '/src/Mail/OfficeMailOutboundDeliveryRepository.php';
  require_once dirname(__DIR__) . '/src/Mail/OfficeMailSentRepository.php';
  $sentLedger = new \Brebo\Office\Mail\OfficeMailOutboundDeliveryRepository($db);
  $sentRows = $sentLedger->schemaReady()
    ? (new \Brebo\Office\Mail\OfficeMailSentRepository($db))->deliveries($operatorId, 50, max(0, $mailPage - 1) * 50)
    : [];
?>
<div class="mail-inbox-heading"><div><strong>Verzendstatus</strong><small>Mailserveracceptatie is geen bewijs van aflevering of verwerking in Moneybird.</small></div></div>
<?php if (($_GET['send_outcome'] ?? '') === 'check'): ?><p class="mail-feature-note" role="status">Controleer de verzendregistratie. Bij een onzekere uitkomst niet opnieuw verzenden.</p><?php endif; ?>
<?php if (!$sentLedger->schemaReady()): ?><p class="mail-feature-note">Verzendregistratie is nog niet beschikbaar.</p><?php endif; ?>
<div class="mail-inbox-list" aria-label="Verzonden berichten">
<?php foreach ($sentRows as $sent): ?>
<div class="mail-inbox-item" id="delivery-<?= (int)$sent['id'] ?>"><strong><?= htmlspecialchars((string)$sent['subject'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></strong><span><?= htmlspecialchars((string)$sent['recipient'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></span><span class="status"><?= htmlspecialchars(\Brebo\Office\Mail\OfficeMailSentRepository::statusLabel((string)$sent['status']),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></span><small>Verzendreferentie <?= (int)$sent['id'] ?> · <?= htmlspecialchars((string)$sent['updated_at'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?> UTC</small></div>
<?php endforeach; ?>
<?php if ($sentRows === []): ?><p class="mail-feature-note">Geen verzendregistraties gevonden.</p><?php endif; ?>
</div>
<nav class="mail-pagination" aria-label="Bladeren door verzonden berichten">
<?php if ($mailPage > 1): ?><a href="/office-test/email?folder=sent&amp;page=<?= $mailPage - 1 ?>">Vorige</a><?php endif; ?>
<?php if (count($sentRows) === 50): ?><a href="/office-test/email?folder=sent&amp;page=<?= $mailPage + 1 ?>">Volgende</a><?php endif; ?>
</nav>
<?php else: ?>
<?php if (!$mailStatesEnabled): ?><p class="mail-feature-note">Mapacties en gelezenstatus zijn nog niet geactiveerd. De berichten blijven beschikbaar in Postvak IN.</p><?php endif; ?>
<div class="mail-inbox-heading"><div><strong><?= htmlspecialchars($folderLabels[$mailFolder],ENT_QUOTES,'UTF-8') ?></strong><small><?= $selectedMailbox === null ? 'Alle toegankelijke accounts' : 'Geselecteerd account' ?></small></div><div class="mail-inbox-filters"><label for="mail-list-filter">Filter</label><select id="mail-list-filter"><option value="all">Alle berichten</option><option value="unread">Ongelezen</option><option value="read">Gelezen</option></select><label for="mail-list-sort">Sorteren</label><select id="mail-list-sort"><option value="newest">Nieuwste eerst</option><option value="oldest">Oudste eerst</option><option value="sender">Afzender A-Z</option><option value="subject">Onderwerp A-Z</option></select></div></div>
<?php if ($mailFolder !== 'drafts'): ?>
<nav class="mail-pagination" aria-label="Bladeren door e-mail">
<span>Pagina <?= (int)$mailPage ?> · maximaal 200 berichten per pagina</span>
<?php if ($mailPage > 1): ?><a href="/office-test/email?folder=<?= $mailFolder ?>&amp;page=<?= $mailPage - 1 ?><?= ($mailQuery ?? '') !== '' ? '&amp;q='.rawurlencode($mailQuery) : '' ?><?= $selectedMailbox !== null ? '&amp;mailbox='.(int)$selectedMailbox : '' ?>#mailbord">← Vorige</a><?php endif; ?>
<?php if (count($boardCards) === 200): ?><a href="/office-test/email?folder=<?= $mailFolder ?>&amp;page=<?= $mailPage + 1 ?><?= ($mailQuery ?? '') !== '' ? '&amp;q='.rawurlencode($mailQuery) : '' ?><?= $selectedMailbox !== null ? '&amp;mailbox='.(int)$selectedMailbox : '' ?>#mailbord">Volgende →</a><?php endif; ?>
</nav>
<?php endif; ?>
<div class="mail-inbox-list" aria-label="Berichten in geselecteerde map">
<?php if ($mailFolder === 'drafts'): ?>
<?php foreach ($folderDrafts as $draft): ?>
<a class="mail-inbox-item" href="/office-test/email?inspect_mail=<?= (int)$draft['source_message_id'] ?>&amp;draft=saved&amp;draft_type=<?= urlencode((string)$draft['draft_type']) ?>#mail-compose"><strong><?= htmlspecialchars((string)$draft['subject'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></strong><span><?= htmlspecialchars((string)$draft['draft_type'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></span><small><?= htmlspecialchars((string)$draft['updated_at'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></small></a>
<?php endforeach; ?>
<?php else: ?>
<?php foreach ($boardCards as $card):
  if ($selectedMailbox !== null && (int)$card['mailbox_id'] !== $selectedMailbox) continue;
  $cardState=$mailStates[(int)$card['id']] ?? ['folder'=>'inbox','is_read'=>0];
  if ($mailFolder === 'unread') { if ($cardState['folder'] !== 'inbox' || (int)$cardState['is_read'] !== 0) continue; }
  elseif ($cardState['folder'] !== $mailFolder) continue;
?>
<a class="mail-inbox-item<?= (int)$cardState['is_read']===0 ? ' is-unread' : '' ?>" data-read="<?= (int)$cardState['is_read'] ?>" data-date="<?= htmlspecialchars((string)$card['received_at'],ENT_QUOTES,'UTF-8') ?>" data-sender="<?= htmlspecialchars((string)$card['sender'],ENT_QUOTES,'UTF-8') ?>" data-subject="<?= htmlspecialchars((string)$card['subject'],ENT_QUOTES,'UTF-8') ?>" href="/office-test/email?inspect_mail=<?= (int)$card['id'] ?>&amp;folder=<?= $mailFolder ?>#mailbord">
<strong><?= htmlspecialchars((string)$card['subject'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></strong>
<span><?= htmlspecialchars((string)$card['sender'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></span>
<?php if(isset($crmMailRecognition[(int)$card['id']])):?><small><?= htmlspecialchars(\Brebo\Office\Crm\OfficeCrmMailRelationCandidates::label($crmMailRecognition[(int)$card['id']]),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></small><?php endif?>
<small class="mail-inbox-meta"><time datetime="<?= htmlspecialchars((string)$card['received_at'],ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars((string)$card['received_at'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></time><span><?= htmlspecialchars((string)$card['module_key'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></span></small>
</a>
<?php endforeach; ?>
<?php endif; ?>
<p class="mail-inbox-empty" hidden>Geen berichten voor dit filter.</p>
</div>
<?php endif; ?>
</div>
</div>
<?php else: ?>
<div class="board" id="office-mail-columns">
<?php foreach (['nieuw'=>'Nieuw','prive'=>'Privé','crm'=>'CRM','projecten'=>'Projecten','finance'=>'Finance','documenten'=>'Documenten','inspecties'=>'Inspecties'] as $key=>$label): ?>
<section class="lane" data-module="<?= $key ?>"><h3><?= $label ?></h3>
<?php foreach ($boardCards as $card): if ($card['module_key'] !== $key) continue; ?>
<article class="mail-card" draggable="true" tabindex="0" role="link" aria-label="Open e-mail: <?= htmlspecialchars((string)$card['subject'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?>" data-message="<?= (int)$card['id'] ?>" data-open-url="/office-test/email?inspect_mail=<?= (int)$card['id'] ?>#mailbord">
<strong><?= htmlspecialchars((string)$card['subject'], ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></strong>
<p><a href="/office-test/email?inspect_mail=<?= (int)$card['id'] ?>#mailbord">Open e-mail en herkenning</a></p>
<p><?= htmlspecialchars((string)$card['sender'], ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></p>
<?php if(isset($crmMailRecognition[(int)$card['id']])):?><small><?= htmlspecialchars(\Brebo\Office\Crm\OfficeCrmMailRelationCandidates::label($crmMailRecognition[(int)$card['id']]),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></small><?php endif?>
<?php if (!empty($card['suggested_module'])): ?><small>AI-voorstel: <?= htmlspecialchars((string)$card['suggested_module'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></small><?php endif; ?>
<?php if ($key !== 'prive'): ?><form method="post" action="/office-test/email">
<input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken,ENT_QUOTES,'UTF-8') ?>">
<input type="hidden" name="message_id" value="<?= (int)$card['id'] ?>">
<label>Verplaatsen <select name="module">
<?php foreach (['nieuw'=>'Nieuw','prive'=>'Privé','crm'=>'CRM','projecten'=>'Projecten','finance'=>'Finance','documenten'=>'Documenten','inspecties'=>'Inspecties'] as $destination=>$destinationLabel): ?>
<option value="<?= $destination ?>" <?= $destination===$key?'selected':'' ?>><?= $destinationLabel ?></option>
<?php endforeach; ?></select></label><button type="submit">Verplaats</button>
</form><?php else: ?><small>Privé: niet automatisch deelbaar</small><?php endif; ?></article>
<?php endforeach; ?><div class="lane-resizer" role="separator" tabindex="0" aria-orientation="vertical" aria-label="Breedte <?= htmlspecialchars($label,ENT_QUOTES,'UTF-8') ?> aanpassen" title="Sleep om kolombreedte aan te passen"></div></section>
<?php endforeach; ?></div>
<?php endif; ?>
<?php endif; ?></div>
<script>
(() => {
 const printButton=document.getElementById('mail-print');
 if(printButton)printButton.addEventListener('click',()=>window.print());
 const printDetails=Array.from(document.querySelectorAll('.mail-body-more'));
 let previouslyClosed=[];
 window.addEventListener('beforeprint',()=>{previouslyClosed=printDetails.filter(d=>!d.open);previouslyClosed.forEach(d=>d.open=true);});
 window.addEventListener('afterprint',()=>{previouslyClosed.forEach(d=>d.open=false);previouslyClosed=[];});
 const copyBodyButton=document.getElementById('mail-copy-body');
 if(copyBodyButton)copyBodyButton.addEventListener('click',async()=>{
   const source=document.getElementById('mail-compose-source');
   const feedback=document.getElementById('mail-reader-feedback');
   if(!source)return;
   try{
     await navigator.clipboard.writeText(JSON.parse(source.textContent).body);
     if(feedback)feedback.textContent='Berichttekst gekopieerd.';
   }catch(e){
     if(feedback)feedback.textContent='Kopiëren niet toegestaan door de browser.';
   }
 });
 const search=document.getElementById('mail-search');
 const listFilter=document.getElementById('mail-list-filter');
 const listSort=document.getElementById('mail-list-sort');
 const inboxList=document.querySelector('.mail-inbox-list');
 if(listSort && inboxList)listSort.addEventListener('change',()=>{
   const mode=listSort.value;
   const items=Array.from(inboxList.querySelectorAll('.mail-inbox-item'));
   items.sort((a,b)=>{
     if(mode==='sender'||mode==='subject')return (a.dataset[mode]||'').localeCompare(b.dataset[mode]||'','nl',{sensitivity:'base'});
     const cmp=(a.dataset.date||'').localeCompare(b.dataset.date||'');
     return mode==='oldest'?cmp:-cmp;
   });
   items.forEach(item=>inboxList.appendChild(item));
 });
 const updateInbox=()=>{
   const q=''; // Server handles full-mailbox search; client filter only handles read status.
   const mode=listFilter?.value||'all';
   let visible=0;
   document.querySelectorAll('.mail-inbox-item').forEach(item=>{
     const matchesText=!q||item.textContent.toLocaleLowerCase('nl').includes(q);
     const matchesRead=mode==='all'||(mode==='unread'&&item.dataset.read==='0')||(mode==='read'&&item.dataset.read==='1');
     item.hidden=!(matchesText&&matchesRead);
     if(!item.hidden)visible++;
   });
   const empty=document.querySelector('.mail-inbox-empty');
   if(empty)empty.hidden=visible!==0;
 };
 if(listFilter)listFilter.addEventListener('change',updateInbox);
 
 updateInbox();
 if(search && !inboxList){
   const cards=Array.from(document.querySelectorAll('.mail-card'));
   search.addEventListener('input',()=>{
     const q=search.value.trim().toLocaleLowerCase('nl');
     cards.forEach(card=>{card.hidden=q!==''&&!card.textContent.toLocaleLowerCase('nl').includes(q);});
   });
 }

 let active=null;
 document.querySelectorAll('.mail-card').forEach(card=>{
   // Clicking the card opens its message; embedded controls keep their own actions.
   card.addEventListener('click',event=>{
     if(event.target.closest('a,button,select,input,textarea,label,form'))return;
     if(card.dataset.openUrl)window.location.assign(card.dataset.openUrl);
   });
   card.addEventListener('keydown',event=>{
     if(event.target!==card || (event.key!=='Enter' && event.key!==' '))return;
     event.preventDefault();
     if(card.dataset.openUrl)window.location.assign(card.dataset.openUrl);
   });
   card.addEventListener('dragstart',event=>{active=card;event.dataTransfer.setData('text/plain',card.dataset.message);});
   card.addEventListener('dragend',()=>{active=null;});
 });
 document.querySelectorAll('.lane').forEach(lane=>{
   lane.addEventListener('dragover',event=>{if(active && active.querySelector('form') && lane.dataset.module!=='prive')event.preventDefault();});
   lane.addEventListener('drop',event=>{
     event.preventDefault();
     if(!active)return;
     const form=active.querySelector('form');
     if(!form || lane.dataset.module==='prive')return;
     form.querySelector('select[name="module"]').value=lane.dataset.module;
     form.requestSubmit();
   });
 });

 // Prepare a reply or forward draft without invoking any outbound transport.
 const compose=document.getElementById('mail-compose');
 const sourceNode=document.getElementById('mail-compose-source');
 if(compose && sourceNode){
   const source=JSON.parse(sourceNode.textContent);
   const to=document.getElementById('mail-compose-to');
   const subject=document.getElementById('mail-compose-subject');
   const body=document.getElementById('mail-compose-body');
   const status=document.getElementById('mail-compose-status');
   const cleanAddress=value=>{
     const match=String(value).match(/<([^<>\s]+@[^<>\s]+)>/);
     return match?match[1]:(String(value).trim().match(/^[^\s@]+@[^\s@]+$/)?.[0]||'');
   };
   document.querySelectorAll('.mail-compose-open').forEach(button=>button.addEventListener('click',()=>{
     const forward=button.dataset.action==='forward';
     const type=forward?'forward':'reply';
     document.getElementById('mail-compose-type').value=type;
     document.querySelectorAll('.mail-forward-pdf').forEach(label => { label.hidden = !forward; });
     to.value=forward?'':cleanAddress(source.sender);
     subject.value=(forward?'Fwd: ':'Re: ')+source.subject.replace(/^(?:(?:re|fwd|fw):\s*)+/i,'');
     body.value=forward?'\n\n---------- Doorgestuurd bericht ----------\nVan: '+source.sender+'\nDatum: '+source.received_at+'\nOnderwerp: '+source.subject+'\n\n'+source.body:'\n\nOp '+source.received_at+' schreef '+source.sender+':\n'+source.body.split('\n').map(line=>'> '+line).join('\n');
     if(source.drafts && source.drafts[type]){
       to.value=source.drafts[type].recipient;
       subject.value=source.drafts[type].subject;
       body.value=source.drafts[type].body_text;
     }
     document.getElementById('mail-compose-heading').textContent=forward?'Doorsturen – concept':'Beantwoorden – concept';
     compose.hidden=false;
     status.textContent='';
     to.focus();
   }));
   if(source.saved){
     const draftType=source.saved_type;
     document.querySelector('.mail-compose-open[data-action="'+draftType+'"]')?.click();
     status.textContent='Concept opgeslagen in Office. Niet verzonden.';
   }
   document.getElementById('mail-compose-close').addEventListener('click',()=>{compose.hidden=true;});
   document.getElementById('mail-compose-copy').addEventListener('click',async()=>{
     const value='Aan: '+to.value+'\nOnderwerp: '+subject.value+'\n\n'+body.value;
     try{await navigator.clipboard.writeText(value);status.textContent='Concept gekopieerd. Niet verzonden.';}
     catch(_error){status.textContent='Kopiëren niet toegestaan door browser; selecteer en kopieer de tekst handmatig.';}
   });
 }
 // Column separators resize only the column to their left; message drag/drop remains separate.
 const board=document.getElementById('office-mail-columns');
 if(!board)return;
 const lanes=Array.from(board.querySelectorAll('.lane'));
 const storageKey='brebo-office-mail-widths-v1-<?= hash('sha256', (string)($operatorId ?? '')) ?>';
 const minWidth=145,maxWidth=900;
 const clamp=n=>Math.max(minWidth,Math.min(maxWidth,n));
 try {
   const stored=JSON.parse(localStorage.getItem(storageKey)||'{}');
   if(stored && typeof stored==='object' && !Array.isArray(stored)){
     lanes.forEach(lane=>{
       const value=stored[lane.dataset.module];
       if(Number.isFinite(value))lane.style.flexBasis=clamp(value)+'px';
     });
   }
 }catch(_error){}
 const saveWidths=()=>{
   const values={};
   lanes.forEach(lane=>values[lane.dataset.module]=Math.round(lane.getBoundingClientRect().width));
   try{localStorage.setItem(storageKey,JSON.stringify(values));}catch(_error){}
 };
 lanes.forEach(lane=>{
   const handle=lane.querySelector('.lane-resizer');
   handle.addEventListener('pointerdown',event=>{
     if(event.button!==0)return;
     event.preventDefault();
     const startX=event.clientX;
     const startWidth=lane.getBoundingClientRect().width;
     board.classList.add('is-resizing');
     handle.setPointerCapture(event.pointerId);
     const onMove=moveEvent=>{
       lane.style.flexBasis=clamp(startWidth+moveEvent.clientX-startX)+'px';
     };
     const finish=()=>{
       handle.removeEventListener('pointermove',onMove);
       handle.removeEventListener('pointerup',finish);
       handle.removeEventListener('pointercancel',finish);
       board.classList.remove('is-resizing');
       saveWidths();
     };
     handle.addEventListener('pointermove',onMove);
     handle.addEventListener('pointerup',finish);
     handle.addEventListener('pointercancel',finish);
   });
   handle.addEventListener('keydown',event=>{
     if(event.key!=='ArrowLeft'&&event.key!=='ArrowRight')return;
     event.preventDefault();
     lane.style.flexBasis=clamp(lane.getBoundingClientRect().width+(event.key==='ArrowRight'?20:-20))+'px';
     saveWidths();
   });
 });

})();
</script>
<?php endif; ?></section>
<?php endif; ?>

<?php if (getenv('OFFICE_TEST_MAIL_CONTEXT_LINKS_ENABLED') === 'enabled' && $openedMessage !== null && is_int($selectedMailId)): ?>
<section aria-label="E-mail koppelen aan dossier">
<h2>Koppel deze e-mail aan een dossier</h2>
<p>Het bericht blijft in de oorspronkelijke mailbox. Een koppeling geeft geen extra leesrechten.</p>
<form method="post" action="/office-test/email">
<input type="hidden" name="csrf" value="<?= htmlspecialchars($csrfToken,ENT_QUOTES,'UTF-8') ?>">
<input type="hidden" name="message_id" value="<?= (int)$selectedMailId ?>">
<label for="mail-context-module">Module</label>
<select id="mail-context-module" name="module" required>
<option value="leads">Lead</option><option value="crm">CRM-relatie</option><option value="projects">Project</option>
</select>
<label for="mail-context-entity">Dossiernummer</label>
<input id="mail-context-entity" name="entity_id" type="number" min="1" step="1" required>
<button type="submit" name="action" value="context_link">Koppelen</button>
<button type="submit" name="action" value="context_unlink">Ontkoppelen</button>
</form>
</section>
<?php endif; ?>
<p><a href="/office-test/">Terug naar Office</a></p>
</main></body></html>
