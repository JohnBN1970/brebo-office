<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Engineering/OfficeEngineeringReview.php';
require_once __DIR__.'/../src/Engineering/OfficeEngineeringMemoMail.php';
use Brebo\Office\Engineering\OfficeEngineeringReview;
use Brebo\Office\Engineering\OfficeEngineeringMemoMail;

$memo = OfficeEngineeringReview::draft(['project_id'=>7,'building_id'=>8], [
 ['discipline'=>'bouwkundig','question'=>'Welke detaillering?','source_ref'=>'drawing:12'],
]);
$memo = OfficeEngineeringReview::submitForReview($memo);
$body = 'Memo versie 1: Welke detaillering?';
$memo = OfficeEngineeringReview::authorizeSending($memo, 9, 'consultant@example.test', hash('sha256',$body));
$memo['reviewer_operator_id'] = $memo['reviewer_id'];
$memo['document_sha256'] = $memo['issued_document_hash'];
unset($memo['reviewer_id'], $memo['issued_document_hash']);
unset($memo['send_authorized']);
$prepared = OfficeEngineeringMemoMail::prepare($memo,$body,'RFI');
if ($prepared['status'] !== 'requires_office_mail_dispatch' || $prepared['document_hash'] !== hash('sha256',$body)) {
 throw new RuntimeException('Memo dispatch contract invalid');
}
try {
 OfficeEngineeringMemoMail::prepare($memo,$body.' modified','Engineeringmemo');
 throw new RuntimeException('Modified memo was accepted');
} catch (RuntimeException $e) {
 if ($e->getMessage() !== 'Engineeringmemo is gewijzigd na autorisatie') throw $e;
}
echo "Engineering memo mail contract PASS\n";

$missingReviewer=$memo;
unset($missingReviewer['reviewer_operator_id']);
try {
 OfficeEngineeringMemoMail::prepare($missingReviewer,$body,'RFI');
 throw new RuntimeException('Missing persisted reviewer accepted');
} catch (RuntimeException $e) {
 if ($e->getMessage() !== 'Engineeringmemo niet verzendgereed') throw $e;
}

$firstRfi = $memo;
$firstRfi['id'] = 101;
$secondRfi = $memo;
$secondRfi['id'] = 102;
$firstDispatch = OfficeEngineeringMemoMail::prepare($firstRfi,$body,'RFI');
$secondDispatch = OfficeEngineeringMemoMail::prepare($secondRfi,$body,'RFI');
if ($firstDispatch['idempotency_key'] === $secondDispatch['idempotency_key']) {
 throw new RuntimeException('Different RFIs share mail dispatch idempotency key');
}
if ($firstDispatch['idempotency_key'] !== OfficeEngineeringMemoMail::prepare($firstRfi,$body,'RFI')['idempotency_key']) {
 throw new RuntimeException('Repeated RFI preparation is not idempotent');
}

$invalidRecipient=$memo;
$invalidRecipient['recipient']="test@example.test\r\nBcc: other@example.test";
try {
 OfficeEngineeringMemoMail::prepare($invalidRecipient,$body,'RFI');
 throw new RuntimeException('Header injection recipient accepted');
} catch (\InvalidArgumentException $e) {
 if ($e->getMessage() !== 'Ongeldig ontvangstadres.') throw $e;
}
$invalidSubject="RFI\nBcc: other@example.test";
try {
 OfficeEngineeringMemoMail::prepare($memo,$body,$invalidSubject);
 throw new RuntimeException('Header injection subject accepted');
} catch (\InvalidArgumentException $e) {
 if ($e->getMessage() !== 'Ongeldig onderwerp.') throw $e;
}
