<?php
declare(strict_types=1);
use Brebo\Office\Documents\{OfficeReportContextGate,OfficeReportProjectAuthorization,OfficeReportDraftService,OfficePdoReportDraftStore,OfficeReportSaveHandler};
use Brebo\Office\Documents\OfficeReportAuthorization;
use Brebo\Office\Documents\OfficeReportDealAuthorization;
use Brebo\Office\Intake\{WebsiteOfficeCrmCookieSessionProvider,WebsiteOfficeCrmSessionRepository};
use Brebo\Office\Project\OfficeNativeProjectAccess;
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; form-action 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'");
if (getenv('OFFICE_TEST_REPORT_STUDIO_ENABLED') !== 'enabled' || getenv('OFFICE_TEST_REPORT_SCHEMA_VERIFIED') !== 'enabled'
    || getenv('OFFICE_BASE_PATH') !== '/office-test' || ($_SERVER['HTTPS'] ?? '') !== 'on'
    || ($_SERVER['HTTP_HOST'] ?? '') !== 'office-test.brebobv.nl') {http_response_code(404);exit;}
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method,['GET','POST'],true)) {header('Allow: GET, POST');http_response_code(405);exit;}
try {
    $src=dirname(__DIR__).'/src/';
    foreach (['OfficeMount','WebsiteCrmOperatorContext','WebsiteCrmOperatorSessionProviderInterface','WebsiteOfficeCrmSessionRepository','WebsiteOfficeCrmCookieSessionProvider'] as $name) require_once $src.'Intake/'.$name.'.php';
    require_once $src.'Project/OfficeNativeProjectAccess.php';
    foreach (['OfficeReportContextGate','OfficeReportAuthorization','OfficeReportDealAuthorization','OfficeReportProjectAuthorization','OfficeReportDraftStore','OfficePdoReportDraftStore','OfficeReportDraftService','OfficeReportSaveHandler','OfficeReportStudioView'] as $name) require_once $src.'Documents/'.$name.'.php';
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '',getenv('OFFICE_INTAKE_DB_USER') ?: '',getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $operator=(new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
    if (!$operator) {http_response_code(401);exit;}
    $actor=(string)$operator->operatorId;
    $id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $report=$_GET['report']??'';
    if (!$id || !is_string($report) || ($report!=='' && !preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$report))) {http_response_code(400);exit;}
    $type=$_GET['context']??'project';
    if (!in_array($type,['deal','project'],true)) {
        http_response_code(400);exit;
    }
    $projectAuth=new OfficeReportProjectAuthorization(new OfficeNativeProjectAccess($db));
    $dealAuth=new OfficeReportDealAuthorization($db);
    $auth=new OfficeReportAuthorization(
        Closure::fromCallable($projectAuth),
        static fn($a,$t,$i,$action) =>
            ($action!=='edit' || $operator->canEditCrm)
            && $dealAuth($a,$t,$i,$action)
    );
    $canEdit=$auth($actor,$type,(string)$id,'edit');
    if (!$auth($actor,$type,(string)$id,'read')) {
        http_response_code(403);exit;
    }
    $approvalPost=$method==='POST'
        && array_key_exists('approval_action',$_POST);

    if ($method==='POST' && !$canEdit && !$approvalPost) {
        http_response_code(403);exit;
    }
    $gate=new OfficeReportContextGate(Closure::fromCallable($auth));
    $service=new OfficeReportDraftService($gate,new OfficePdoReportDraftStore($db));
    $approvalEnabled=$type==='project'
        && getenv('OFFICE_TEST_REPORT_APPROVAL_ENABLED')==='enabled'
        && getenv('OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED')==='enabled';

    $issuanceEnabled=$approvalEnabled
        && getenv('OFFICE_TEST_REPORT_ISSUANCE_ENABLED')==='enabled'
        && getenv('OFFICE_TEST_REPORT_ISSUANCE_SCHEMA_VERIFIED')==='enabled'
        && getenv('OFFICE_TEST_REPORT_MANIFEST_ENABLED')==='enabled';

    $reportStorageRoot=getenv(
        'OFFICE_TEST_REPORT_DOCUMENT_STORAGE_ROOT'
    );

    $reportAdministration=getenv(
        'OFFICE_TEST_REPORT_ADMINISTRATION_CODE'
    );

    $issuanceConfigured=$issuanceEnabled
        && is_string($reportStorageRoot)
        && $reportStorageRoot!==''
        && is_string($reportAdministration)
        && preg_match(
            '/^[A-Z0-9_-]{1,40}$/D',
            $reportAdministration
        )===1;

    $approvalHtml='';

    if ($approvalEnabled) {
        foreach ([
            'OfficeReportCentralAccess',
            'OfficeReportApprovalAuthorization',
            'OfficeReportApproval',
            'OfficeReportApprovalStore',
            'OfficeReportApprovalService',
            'OfficeReportApprovalStatus',
            'OfficeReportApprovalView',
            'OfficeReportApprovalHandler'
        ] as $class) {
            require_once $src.'Documents/'.$class.'.php';
        }

        $centralAccess=new \Brebo\Office\Documents\OfficeReportCentralAccess($db);

        $approvalAuth=new \Brebo\Office\Documents\OfficeReportApprovalAuthorization(
            $gate,\Closure::fromCallable($centralAccess)
        );
    }

    if ($approvalPost
        && ($_POST['approval_action']??null)==='issue') {

        if (!$issuanceConfigured || $report==='') {
            http_response_code(404);exit;
        }

        foreach ([
            'OfficePrivateFileStorage',
            'OfficeDocumentRegistry',
            'OfficeProjectDocumentService',
            'OfficeReportPhotoResolver',
            'OfficeReportPhotoFactory',
            'OfficeReportIssuanceService',
            'OfficeReportIssuanceHandler'
        ] as $class) {
            require_once $src.'Documents/'.$class.'.php';
        }

        $storage=new \Brebo\Office\Documents\OfficePrivateFileStorage(
            $reportStorageRoot
        );

        $photoResolver=static function(
            string $photoActor,
            string $photoType,
            string $photoContext,
            string $documentId
        ) use ($db,$gate,$reportStorageRoot):array {
            return \Brebo\Office\Documents\OfficeReportPhotoFactory::create(
                $db,$gate,$reportStorageRoot
            )->resolve(
                $photoActor,$photoType,
                $photoContext,$documentId
            );
        };

        $issuanceService=new \Brebo\Office\Documents\OfficeReportIssuanceService(
            $db,$approvalAuth,$storage,
            static fn(string $project):string =>
                $reportAdministration,
            $photoResolver
        );

        $handler=new \Brebo\Office\Documents\OfficeReportIssuanceHandler(
            $issuanceService
        );

        $cookie=$_COOKIE['office_report_csrf']??'';

        [$code,$result]=$handler->handle(
            $actor,$type,(string)$id,$report,$_POST,
            is_string($cookie)?$cookie:''
        );

        if ($code===200) {
            header(
                'Location: /office-test/rapportagestudio?context=project'
                .'&id='.$id.'&report='.rawurlencode($report),
                true,303
            );
            exit;
        }

        http_response_code($code);
        header('Content-Type: application/json');
        echo json_encode($result,JSON_THROW_ON_ERROR);
        exit;
    }

    if ($method==='GET'
        && ($_GET['view']??null)==='issued-pdf') {

        if (!$issuanceEnabled || $report==='') {
            http_response_code(404);exit;
        }

        if (!$auth($actor,$type,(string)$id,'export')) {
            http_response_code(403);exit;
        }

        if (!is_string($reportStorageRoot)
            || $reportStorageRoot==='') {
            http_response_code(503);exit;
        }

        $query=$db->prepare(
            'SELECT report_number,document_id,pdf_hash
             FROM office_report_issuances
             WHERE project_id=? AND report_id=?
               AND revision=?
             LIMIT 1'
        );

        $downloadRevision=filter_var(
            $_GET['revision']??null,
            FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]
        );

        if ($downloadRevision===false) {
            http_response_code(400);exit;
        }

        $query->execute([
            (string)$id,$report,$downloadRevision
        ]);

        $receipt=$query->fetch(PDO::FETCH_ASSOC);

        if (!$receipt) {
            http_response_code(404);exit;
        }

        foreach ([
            'OfficePrivateFileStorage',
            'OfficeDocumentRegistry',
            'OfficeProjectDocumentService'
        ] as $class) {
            require_once $src.'Documents/'.$class.'.php';
        }

        $storage=new \Brebo\Office\Documents\OfficePrivateFileStorage(
            $reportStorageRoot
        );

        $documents=new \Brebo\Office\Documents\OfficeProjectDocumentService(
            $db,$storage,
            new \Brebo\Office\Documents\OfficeDocumentRegistry($db),
            new OfficeNativeProjectAccess($db)
        );

        try {
            $document=$documents->authorizedDownload(
                (int)$actor,$id,(int)$receipt['document_id']
            );
        } catch (RuntimeException $error) {
            http_response_code(403);exit;
        }

        $number=$receipt['report_number'];

        if (!preg_match('/^R[0-9]{4}-[0-9]{6,}$/D',$number)
            || $document['mime_type']!=='application/pdf') {
            http_response_code(409);exit;
        }

        $bytes=file_get_contents($document['path']);

        if ($bytes===false
            || !hash_equals(
                $receipt['pdf_hash'],hash('sha256',$bytes)
            )) {
            http_response_code(409);exit;
        }

        header('Content-Type: application/pdf');
        header(
            'Content-Disposition: attachment; filename="'
            .$number.'.pdf"'
        );
        header('Content-Length: '.strlen($bytes));

        echo $bytes;
        exit;
    }

    if ($approvalPost) {
        if (!$approvalEnabled || $report==='') {
            http_response_code(404);exit;
        }

        $approvalPhotoBytes=static function(
            string $photoActor,
            string $photoType,
            string $photoContext,
            string $documentId
        ) use ($db,$gate,$src): string {

            $storageRoot=getenv(
                'OFFICE_TEST_REPORT_DOCUMENT_STORAGE_ROOT'
            );

            if ($photoType!=='project'
                || !is_string($storageRoot)
                || $storageRoot==='') {
                throw new \RuntimeException(
                    'approval_photo_storage_unavailable'
                );
            }

            foreach ([
                'OfficePrivateFileStorage',
                'OfficeDocumentRegistry',
                'OfficeProjectDocumentService',
                'OfficeReportPhotoResolver',
                'OfficeReportPhotoFactory'
            ] as $class) {
                require_once $src.'Documents/'.$class.'.php';
            }

            $resolver=\Brebo\Office\Documents\OfficeReportPhotoFactory::create(
                $db,$gate,$storageRoot
            );

            $photo=$resolver->resolve(
                $photoActor,
                $photoType,
                $photoContext,
                $documentId
            );

            return $photo['bytes'];
        };

        $approvalService=new \Brebo\Office\Documents\OfficeReportApprovalService(
            $db,$approvalAuth,$approvalPhotoBytes
        );

        $approvalHandler=new \Brebo\Office\Documents\OfficeReportApprovalHandler(
            $approvalService
        );

        $cookie=$_COOKIE['office_report_csrf']??'';

        [$code,$result]=$approvalHandler->handle(
            $actor,$type,(string)$id,$report,$_POST,
            is_string($cookie)?$cookie:''
        );

        if ($code===200) {
            header(
                'Location: /office-test/rapportagestudio?context='
                .$type.'&id='.$id.'&report='.rawurlencode($report),
                true,303
            );
            exit;
        }

        http_response_code($code);
        header('Content-Type: application/json');
        echo json_encode($result,JSON_THROW_ON_ERROR);
        exit;
    }

    if (in_array($_GET['view']??null,['photo-list','photo-upload'],true)) {
        header('Content-Type: application/json');
        if ($type!=='project' || !is_string($reportStorageRoot) || $reportStorageRoot==='') {
            http_response_code(503);exit;
        }
        foreach (['OfficePrivateFileStorage','OfficeDocumentRegistry','OfficeProjectDocumentService'] as $class) require_once $src.'Documents/'.$class.'.php';
        $documents=new \Brebo\Office\Documents\OfficeProjectDocumentService(
            $db,new \Brebo\Office\Documents\OfficePrivateFileStorage($reportStorageRoot),
            new \Brebo\Office\Documents\OfficeDocumentRegistry($db),new OfficeNativeProjectAccess($db)
        );
        if ($_GET['view']==='photo-list' && $method==='GET') {
            echo json_encode(['photos'=>$documents->listPhotos((int)$actor,$id)],JSON_THROW_ON_ERROR);exit;
        }
        if ($_GET['view']!=='photo-upload' || $method!=='POST') {http_response_code(405);exit;}
        $cookie=$_COOKIE['office_report_csrf']??'';
        $token=$_SERVER['HTTP_X_CSRF_TOKEN']??'';
        if (!$canEdit || !is_string($cookie) || $cookie==='' || !hash_equals($cookie,$token)) {http_response_code(403);exit;}
        $file=$_FILES['photo']??null;
        if (!is_array($file) || ($file['error']??null)!==UPLOAD_ERR_OK || !is_string($file['tmp_name']??null) || !is_string($file['name']??null) || !is_uploaded_file($file['tmp_name'])) {http_response_code(400);exit;}
        $info=@getimagesize($file['tmp_name']);
        if (!$info || !in_array($info['mime'],['image/jpeg','image/png'],true) || $info[0]*$info[1]>12000000) {http_response_code(400);exit;}
        $documentId=$documents->upload((int)$actor,$id,$file['tmp_name'],$file['name'],$file['name']);
        echo json_encode(['document_id'=>(string)$documentId],JSON_THROW_ON_ERROR);exit;
    }

    if ($report==='') {
        require_once $src.'Documents/OfficeReportTemplates.php';
        require_once $src.'Documents/OfficeReportFactory.php';
        require_once $src.'Documents/OfficeReportCreateService.php';
        require_once $src.'Documents/OfficeReportLibraryService.php';
        require_once $src.'Documents/OfficeReportLibraryView.php';

        $csrf=$_COOKIE['office_report_csrf']??'';
        $validCsrf=is_string($csrf)
            && strlen($csrf)===64
            && ctype_xdigit($csrf);

        if ($method==='POST') {
            $token=$_POST['csrf']??null;

            if (!$canEdit || !$validCsrf
                || !is_string($token)
                || !hash_equals($csrf,$token)) {
                http_response_code(403);exit;
            }

            $title=$_POST['title']??null;
            $reportType=$_POST['report_type']??null;

            if (($_POST['action']??'')!=='create'
                || !is_string($title)
                || !is_string($reportType)) {
                http_response_code(400);exit;
            }

            try {
                $creator=new \Brebo\Office\Documents\OfficeReportCreateService($service);

                $created=$creator->create(
                    $actor,$type,(string)$id,$title,$reportType
                );
            } catch (InvalidArgumentException $error) {
                http_response_code(400);
                exit('Ongeldige rapportnaam of rapportagetype.');
            } catch (RuntimeException $error) {
                if ($error->getMessage()==='report_deal_locked'
                    || $error->getMessage()==='report_revision_conflict') {
                    http_response_code(409);exit;
                }
                if ($error->getMessage()==='report_context_access_denied') {
                    http_response_code(403);exit;
                }
                throw $error;
            }

            header('Location: /office-test/rapportagestudio?context='
                .$type.'&id='.$id.'&report='
                .rawurlencode($created['report_id']),true,303);
            exit;
        }

        if (!$validCsrf && $canEdit) {
            $csrf=bin2hex(random_bytes(32));
            setcookie('office_report_csrf',$csrf,[
                'path'=>'/office-test',
                'secure'=>true,
                'httponly'=>true,
                'samesite'=>'Strict'
            ]);
        }

        $library=new \Brebo\Office\Documents\OfficeReportLibraryService(
            new OfficeReportContextGate(Closure::fromCallable($auth)),
            new OfficePdoReportDraftStore($db)
        );

        $reports=$library->listReports($actor,$type,(string)$id);

        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/office-test/rapportagestudio/style.css"><title>Rapportagebibliotheek · CompanyControl</title></head><body class="office-report-page">'
            .OfficeReportLibraryView::render(
                $reports,$type,(string)$id,$canEdit,$canEdit?$csrf:''
            ).'</body></html>';
        exit;
    }

    $csrf=$_COOKIE['office_report_csrf']??'';
    $aiEnabled=$type==='project' && $canEdit
        && getenv('OFFICE_TEST_REPORT_AI_ENABLED')==='enabled'
        && getenv('OFFICE_TEST_AI_PROPOSALS_ENABLED')==='enabled'
        && getenv('OFFICE_TEST_AI_KNOWLEDGE_ENABLED')==='enabled'
        && getenv('OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED')==='enabled'
        && is_file($src.'Documents/OfficeAiProposalClient.php');
    if ($method==='POST' && ($_GET['view']??'')==='ai-proposal') {
        header('Content-Type: application/json');
        if (!$aiEnabled) {http_response_code(404);exit;}
        if (!is_string($csrf)||strlen($csrf)!==64||!ctype_xdigit($csrf)
            || !hash_equals($csrf,(string)($_SERVER['HTTP_X_CSRF_TOKEN']??''))) {http_response_code(403);exit;}
        try {
            $input=json_decode(file_get_contents('php://input',false,null,0,16385),true,16,JSON_THROW_ON_ERROR);
            if (!is_array($input)||!is_int($input['revision']??null)||!is_string($input['chapterId']??null)
                ||!is_string($input['action']??null)||!is_string($input['instruction']??null)) throw new InvalidArgumentException();
            $savedAi=$service->read($actor,$type,(string)$id,$report);
            if (!$savedAi||$savedAi['revision']!==$input['revision']) {http_response_code(409);exit;}
            foreach (['OfficeAiKnowledgeAccess','OfficeAiKnowledgeStore','OfficeAiKnowledgeView','OfficeAiKnowledgeContext','OfficeAiProposalClient','OfficeReportAiAssistant'] as $class) require_once $src.'Documents/'.$class.'.php';
            $access=new \Brebo\Office\Documents\OfficeAiKnowledgeAccess($db);
            if (!$access($actor,'project',(string)$id,'read')) {http_response_code(403);exit;}
            $store=new \Brebo\Office\Documents\OfficeAiKnowledgeStore($db,Closure::fromCallable($access));
            $client=new \Brebo\Office\Documents\OfficeAiProposalClient(new \Brebo\Office\Documents\OfficeAiKnowledgeContext($store));
            $assistant=new \Brebo\Office\Documents\OfficeReportAiAssistant(Closure::fromCallable([$client,'propose']));
            $knowledgeIds=[];
            $knowledgeBytes=0;
            foreach ($store->approved($actor,'project',(string)$id,'inspection') as $source) {
                $size=strlen($source['content'])+strlen($source['title'])+strlen($source['source_reference']);
                if (count($knowledgeIds)>=20 || $knowledgeBytes+$size>12000) break;
                $knowledgeIds[]=$source['knowledge_id'];
                $knowledgeBytes+=$size;
            }
            $proposal=$assistant->propose($actor,(string)$id,$savedAi['draft'],$input['chapterId'],$input['action'],$input['instruction'],$knowledgeIds);
            echo json_encode($proposal,JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException|JsonException $error) {http_response_code(400);}
          catch (Throwable $error) {http_response_code(503);}
        exit;
    }
    if ($method==='POST') {
        $handler=new OfficeReportSaveHandler($service,static fn($a,$token):bool=>is_string($csrf)&&strlen($csrf)===64&&ctype_xdigit($csrf)&&hash_equals($csrf,$token));
        [$code,$body]=$handler->handle($actor,$type,(string)$id,$report,(string)($_SERVER['HTTP_X_CSRF_TOKEN']??''),file_get_contents('php://input',false,null,0,2000001));
        http_response_code($code);header('Content-Type: application/json');echo json_encode($body,JSON_THROW_ON_ERROR);exit;
    }
    if (!is_string($csrf)||strlen($csrf)!==64||!ctype_xdigit($csrf)) {
        $csrf=bin2hex(random_bytes(32));
        setcookie('office_report_csrf',$csrf,['path'=>'/office-test','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    }
    $saved=$service->read($actor,$type,(string)$id,$report);
    if (!$canEdit && !$saved) {
        http_response_code(404);exit;
    }
    $draft=$saved['draft']??['schema_version'=>1,'status'=>'draft','chapters'=>[]];
    $url='/office-test/rapportagestudio?context='.$type.'&id='.$id.'&report='.rawurlencode($report);
    if (($_GET['view']??'')==='photo') {
        if ($type!=='project') {
            http_response_code(404);exit;
        }

        $storageRoot=getenv('OFFICE_TEST_REPORT_DOCUMENT_STORAGE_ROOT');

        if (!is_string($storageRoot) || $storageRoot==='') {
            http_response_code(503);exit;
        }

        foreach ([
            'OfficePrivateFileStorage',
            'OfficeDocumentRegistry',
            'OfficeProjectDocumentService',
            'OfficeReportPhotoResolver',
            'OfficeReportPhotoHandler'
        ] as $class) {
            require_once $src.'Documents/'.$class.'.php';
        }

        $storage=new \Brebo\Office\Documents\OfficePrivateFileStorage(
            $storageRoot
        );

        $registry=new \Brebo\Office\Documents\OfficeDocumentRegistry($db);

        $documents=new \Brebo\Office\Documents\OfficeProjectDocumentService(
            $db,$storage,$registry,new OfficeNativeProjectAccess($db)
        );

        $resolver=new \Brebo\Office\Documents\OfficeReportPhotoResolver(
            $gate,\Closure::fromCallable([$documents,'authorizedDownload'])
        );

        $handler=new \Brebo\Office\Documents\OfficeReportPhotoHandler(
            $resolver
        );

        $documentId=$_GET['document']??'';

        if (!is_string($documentId)) {
            http_response_code(400);exit;
        }

        $response=$handler->handle(
            $actor,$type,(string)$id,$documentId
        );

        http_response_code($response['status']);

        foreach ($response['headers'] as $name=>$value) {
            header($name.': '.$value);
        }

        echo $response['body'];
        exit;
    }

    if (($_GET['view']??'')==='word') {
        if (!$saved) {
            http_response_code(404);exit;
        }

        if (!$auth($actor,$type,(string)$id,'export')) {
            http_response_code(403);exit;
        }

        require_once $src.'Documents/OfficeReportWordRenderer.php';

        foreach ([
            'OfficePrivateFileStorage',
            'OfficeDocumentRegistry',
            'OfficeProjectDocumentService',
            'OfficeReportPhotoResolver',
            'OfficeReportPhotoFactory',
            'OfficeReportAnnotation',
            'OfficeReportPhotoInstrument'
        ] as $class) {
            require_once $src.'Documents/'.$class.'.php';
        }

        $photoCallback=null;

        if (\Brebo\Office\Documents\OfficeReportPhotoFactory::requiresPhotos($draft)) {
            $storageRoot=getenv('OFFICE_TEST_REPORT_DOCUMENT_STORAGE_ROOT');

            if ($type!=='project'
                || !is_string($storageRoot)
                || $storageRoot==='') {
                http_response_code(503);exit;
            }

            $photoResolver=\Brebo\Office\Documents\OfficeReportPhotoFactory::create(
                $db,$gate,$storageRoot
            );

            $photoCallback=static fn(string $documentId):array =>
                $photoResolver->resolve(
                    $actor,$type,(string)$id,$documentId
                );
        }

        $word=\Brebo\Office\Documents\OfficeReportWordRenderer::render(
            $draft,(int)$saved['revision'],$photoCallback);

        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="rapportage-'
            .$report.'-r'.(int)$saved['revision'].'.docx"');
        header('Content-Length: '.strlen($word));

        echo $word;
        exit;
    }

    if (($_GET['view']??'')==='pdf') {
        if (!$saved) {
            http_response_code(404);exit;
        }

        if (!$auth($actor,$type,(string)$id,'export')) {
            http_response_code(403);exit;
        }

        require_once $src.'Documents/OfficePdfWriter.php';
        require_once $src.'Documents/OfficeReportPdfRenderer.php';

        foreach ([
            'OfficePrivateFileStorage',
            'OfficeDocumentRegistry',
            'OfficeProjectDocumentService',
            'OfficeReportPhotoResolver',
            'OfficeReportPhotoFactory',
            'OfficeReportAnnotation',
            'OfficeReportPhotoInstrument'
        ] as $class) {
            require_once $src.'Documents/'.$class.'.php';
        }

        $photoCallback=null;

        if (\Brebo\Office\Documents\OfficeReportPhotoFactory::requiresPhotos($draft)) {
            $storageRoot=getenv('OFFICE_TEST_REPORT_DOCUMENT_STORAGE_ROOT');

            if ($type!=='project'
                || !is_string($storageRoot)
                || $storageRoot==='') {
                http_response_code(503);exit;
            }

            $photoResolver=\Brebo\Office\Documents\OfficeReportPhotoFactory::create(
                $db,$gate,$storageRoot
            );

            $photoCallback=static fn(string $documentId):array =>
                $photoResolver->resolve(
                    $actor,$type,(string)$id,$documentId
                );
        }

        $pdf=\Brebo\Office\Documents\OfficeReportPdfRenderer::render(
            $draft,(int)$saved['revision'],$photoCallback);

        header('Content-Type: application/pdf');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="rapportage-'
            .$report.'-r'.(int)$saved['revision'].'.pdf"');
        header('Content-Length: '.strlen($pdf));

        echo $pdf;
        exit;
    }

    if (($_GET['view']??'')==='print') {
        if (!$saved) {
            http_response_code(404);exit;
        }
        require_once $src.'Documents/OfficeReportPrintView.php';

        foreach ([
            'OfficePrivateFileStorage',
            'OfficeDocumentRegistry',
            'OfficeProjectDocumentService',
            'OfficeReportPhotoResolver',
            'OfficeReportPhotoFactory',
            'OfficeReportAnnotation',
            'OfficeReportPhotoInstrument',
            'OfficeReportPhotoHtml'
        ] as $class) {
            require_once $src.'Documents/'.$class.'.php';
        }

        $photoCallback=null;

        if (\Brebo\Office\Documents\OfficeReportPhotoFactory::requiresPhotos($draft)) {
            $storageRoot=getenv('OFFICE_TEST_REPORT_DOCUMENT_STORAGE_ROOT');

            if ($type!=='project'
                || !is_string($storageRoot)
                || $storageRoot==='') {
                http_response_code(503);exit;
            }

            $photoResolver=\Brebo\Office\Documents\OfficeReportPhotoFactory::create(
                $db,$gate,$storageRoot
            );

            $photoCallback=static fn(string $documentId):array =>
                $photoResolver->resolve(
                    $actor,$type,(string)$id,$documentId
                );
        }


        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="nl"><meta charset="utf-8">'
            .'<link rel="stylesheet" href="/office-test/rapportagestudio/style.css">'
            .'<title>Rapportage afdrukvoorbeeld</title>'
            .OfficeReportPrintView::render($draft,(int)$saved['revision'],$photoCallback)
            .'</html>';
        exit;
    }
    if ($approvalEnabled && $saved) {
        $approvalStatus=new \Brebo\Office\Documents\OfficeReportApprovalStatus(
            $db,$gate
        );

        $approval=$approvalStatus->read(
            $actor,$type,(string)$id,$report,
            (int)$saved['revision']
        );

        $permissions=[];

        foreach (['submit','review','issue'] as $action) {
            try {
                $approvalAuth->requireAccess(
                    $actor,$type,(string)$id,$action
                );

                $permissions[$action]=true;

            } catch (\RuntimeException $error) {
                $permissions[$action]=false;
            }
        }

        if ($approval['status']==='submitted') {
            $authors=$db->prepare(
                'SELECT DISTINCT actor_id
                 FROM office_report_draft_revisions
                 WHERE context_type=? AND context_id=?
                   AND report_id=? AND revision<=?'
            );

            $authors->execute([
                $type,(string)$id,$report,
                (int)$saved['revision']
            ]);

            foreach ($authors->fetchAll(PDO::FETCH_COLUMN) as $author) {
                try {
                    \Brebo\Office\Documents\OfficeReportApprovalAuthorization::
                        requireIndependentReviewer(
                            $actor,(string)$author,
                            (string)$approval['submitted_by']
                        );
                } catch (\RuntimeException $error) {
                    $permissions['review']=false;
                }
            }
        }

        $permissions['issuance_enabled']=$issuanceConfigured;
        $permissions['download']=$issuanceEnabled
            && $auth($actor,$type,(string)$id,'export');

        $approvalHtml=\Brebo\Office\Documents\OfficeReportApprovalView::render(
            $approval,$permissions,$url,$csrf
        );

        if (!in_array(
            $approval['status'],['draft','rejected'],true
        )) {
            $canEdit=false;
        }
    }

    $e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    if (!$canEdit) {
        require_once $src.'Documents/OfficeReportReadOnlyView.php';
        header('Content-Type: text/html; charset=UTF-8');
        $readonlyToolbar='<nav class="report-toolbar"><a href="/office-test/rapportagestudio?context='.$e($type).'&amp;id='.$e($id).'">Rapportagebibliotheek</a> <a href="'.$e($url.'&view=print').'">Afdrukvoorbeeld</a></nav>';
        $readonlyView=OfficeReportReadOnlyView::render($draft,(int)($saved['revision']??0));
        $readonlyView=str_replace('<main class="office-report-readonly">','<main class="office-report-readonly">'.$readonlyToolbar.$approvalHtml,$readonlyView);
        echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/office-test/rapportagestudio/style.css"><title>Rapportagestudio · CompanyControl</title></head><body class="office-report-page">'
            .$readonlyView.'</body></html>';
        exit;
    }
    $libraryUrl='/office-test/rapportagestudio?context='.$type.'&id='.$id;
    $toolbar='<nav class="report-toolbar"><a href="'.$e($libraryUrl).'">Rapportagebibliotheek</a>';
    if ($saved) {
        $toolbar.=' <a href="'.$e($url.'&view=print').'" target="_blank" rel="noopener">Afdrukvoorbeeld opgeslagen revisie</a>';
    }
    if ($saved && $auth($actor,$type,(string)$id,'export')) {
        $toolbar.=' <a href="'.$e($url.'&view=pdf').'">Concept-PDF downloaden</a>';
        $toolbar.=' <a href="'.$e($url.'&view=word').'">Concept-Word downloaden</a>';

    }
    $toolbar.='</nav>';
    $view=OfficeReportStudioView::render($draft,'/office-test/rapportagestudio/editor.js');
    if ($aiEnabled) $view=str_replace('data-report-studio aria-label=', 'data-report-studio data-ai-enabled="1" aria-label=', $view);
    $view=str_replace('data-report-studio '.($aiEnabled?'data-ai-enabled="1" ':'').'aria-label=', 'data-report-studio '.($aiEnabled?'data-ai-enabled="1" ':'').'data-save-url="'.$e($url).'" data-csrf="'.$e($csrf).'" data-revision="'.$e($saved['revision']??0).'" aria-label=', $view);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/office-test/rapportagestudio/style.css"><title>Rapportagestudio · CompanyControl</title></head><body class="office-report-page"><main>'.$toolbar.$approvalHtml.$view.'<script defer src="/office-test/rapportagestudio/autosave.js"></script></main></body></html>';
} catch (Throwable $error) {
    error_log('Office report studio: '.get_class($error));
    http_response_code(503);exit('Rapportagestudio tijdelijk niet beschikbaar.');
}
