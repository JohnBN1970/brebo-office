<?php
declare(strict_types=1);
if (!isset($db,$rights,$actor,$draft,$method,$writeAuthorized) || !$writeAuthorized) return;
$documentTakeoff=null;$documentTakeoffNotice='Documentopname is nog niet beschikbaar voor deze omgeving.';
require_once dirname(__DIR__).'/src/Documents/OfficeBuildingDocumentTakeoff.php';
if (\Brebo\Office\Documents\OfficeBuildingDocumentTakeoff::enabled()) {
    try {
        require_once dirname(__DIR__).'/src/Materials/MaterialManagedExtraction.php';
        $documentTakeoff=new \Brebo\Office\Documents\OfficeBuildingDocumentTakeoff($db,$rights,
            new \Brebo\Office\Documents\OfficePrivateFileStorage((string)(getenv('OFFICE_DOCUMENT_STORAGE_ROOT')?:'')),
            \Brebo\Office\Materials\MaterialManagedExtraction::fromEnvironment());
        $documentTakeoffNotice='';
    } catch (Throwable) { $documentTakeoffNotice='De bestaande documentopslag of herkenning is nog niet beschikbaar.'; }
}
$documentReviewSession=static function()use($actor):void {
    if (session_status()!==PHP_SESSION_ACTIVE) {
        ini_set('session.use_strict_mode','1');session_name('brebo_calc_document_review');
        session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Strict','path'=>'/office-test']);
        if (!session_start()) throw new DomainException('De documentreview kon niet worden geopend.');
    }
    $_SESSION['calc_document_reviews']??=[];
    foreach ($_SESSION['calc_document_reviews'] as $token=>$review)
        if (!is_array($review)||($review['actor_id']??null)!==$actor||($review['expires']??0)<time()) unset($_SESSION['calc_document_reviews'][$token]);
};
if ($method==='GET' && isset($_GET['document_preview_id'])) {
    try {
        if ($documentTakeoff===null) throw new DomainException('Documentopname niet beschikbaar.');
        foreach (['document_preview_id','takeoff_building_id'] as $key)
            if (!is_string($_GET[$key]??null)||!preg_match('/^[1-9][0-9]{0,17}$/D',$_GET[$key])) throw new DomainException('Ongeldige documentselectie.');
        $original=$documentTakeoff->download($actor,$draft,(int)$_GET['takeoff_building_id'],(int)$_GET['document_preview_id']);
        header('Content-Type: '.$original['mime_type']);
        header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; frame-ancestors 'none'");
        header("Content-Disposition: inline; filename*=UTF-8''".rawurlencode(basename($original['filename'])));
        header('Content-Length: '.strlen($original['bytes']));echo $original['bytes'];exit;
    } catch (Throwable) { http_response_code(403);exit('Document niet beschikbaar of onvoldoende toegang.'); }
}
if ($method==='POST' && in_array($_POST['action']??'',['propose_document_takeoff','publish_document_takeoff'],true)
    || $method==='GET' && isset($_GET['document_review'])) $documentReviewSession();
