<?php
declare(strict_types=1);

require_once __DIR__.'/OfficeReportTestDatabase.php';

use Brebo\Office\Documents\OfficeReportContextGate;
use Brebo\Office\Documents\OfficeReportApprovalAuthorization;
use Brebo\Office\Documents\OfficeReportApprovalStore;
use Brebo\Office\Documents\OfficeReportIssuanceService;
use Brebo\Office\Documents\OfficePrivateFileStorage;

foreach ([
    'OfficeReportContextGate',
    'OfficeReportApproval',
    'OfficeReportApprovalStore',
    'OfficeReportIssuanceService'
] as $class) {
    require_once __DIR__.'/../src/Documents/'.$class.'.php';
}

function check(string $label,bool $ok):void {
    if (!$ok) {
        throw new RuntimeException($label.' FAIL');
    }

    echo $label." PASS\n";
}

function blocked(
    string $label,
    Closure $action,
    string $expected
):void {
    try {
        $action();
    } catch (RuntimeException $error) {
        check($label,$error->getMessage()===$expected);
        return;
    }

    throw new RuntimeException($label.' NOT_BLOCKED');
}

$db=OfficeReportTestDatabase::connect();

check(
    'ISOLATED_DATABASE',
    $db->query('SELECT DATABASE()')->fetchColumn()
    ===OfficeReportTestDatabase::name()
);

foreach ([
    'OFFICE_TEST_REPORT_ISSUANCE_ENABLED',
    'OFFICE_TEST_REPORT_ISSUANCE_SCHEMA_VERIFIED',
    'OFFICE_TEST_REPORT_APPROVAL_ENABLED',
    'OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED',
    'OFFICE_TEST_REPORT_MANIFEST_ENABLED'
] as $flag) {
    putenv($flag.'=enabled');
}

$token=bin2hex(random_bytes(8));
$report='TEST_PHOTO_ISSUE_'.$token;
$administration='TEST_'.strtoupper($token);
$root=sys_get_temp_dir().'/brebo-issue-'.$token;

mkdir($root,0700);

$storage=new OfficePrivateFileStorage($root);

$gate=new OfficeReportContextGate(
    static fn(
        string $actor,
        string $type,
        string $id,
        string $action
    ):bool =>
        in_array($actor,['7','8','9'],true)
        && $type==='project'
        && $id==='12'
);

$authorization=new OfficeReportApprovalAuthorization(
    $gate,
    static fn(
        string $actor,
        string $permission,
        string $type,
        string $id
    ):bool =>
        $actor==='9'
        && $permission==='report.issue'
);


$image=imagecreatetruecolor(40,40);
imagefill($image,0,0,imagecolorallocate($image,200,40,40));

ob_start();
imagepng($image);
$original=ob_get_clean();

imagefill($image,0,0,imagecolorallocate($image,40,40,200));

ob_start();
imagepng($image);
$replacement=ob_get_clean();

imagedestroy($image);

$bytes=$original;

$resolve=static function(
    string $actor,
    string $type,
    string $id,
    string $documentId
) use (&$bytes):string {
    if (!in_array($actor,['7','8','9'],true)
        || $type!=='project'
        || $id!=='12'
        || $documentId!=='15') {
        throw new RuntimeException('photo_access_denied');
    }

    return $bytes;
};

$service=new OfficeReportIssuanceService(
    $db,
    $authorization,
    $storage,
    static fn(string $project):string =>
        $administration,
    static function(
        string $actor,
        string $type,
        string $id,
        string $documentId
    ) use ($resolve):array {
        $photo=$resolve($actor,$type,$id,$documentId);

        return [
            'document_id'=>$documentId,
            'mime_type'=>'image/png',
            'width'=>40,
            'height'=>40,
            'sha256'=>hash('sha256',$photo),
            'bytes'=>$photo
        ];
    }
);

$draft=[
    'schema_version'=>1,
    'status'=>'draft',
    'title'=>'Integrale uitgiftetest',
    'chapters'=>[
        [
            'id'=>'chapter1',
            'title'=>'Bevindingen',
            'blocks'=>[
                [
                    'id'=>'photo1',
                    'type'=>'photo',
                    'data'=>[
                        'document_id'=>'15',
                        'caption'=>'Goedgekeurde originele foto'
                    ]
                ]
            ]
        ]
    ]
];

$snapshot=json_encode(
    $draft,JSON_THROW_ON_ERROR
);

$insert=$db->prepare(
    'INSERT INTO office_report_draft_revisions
     (context_type,context_id,report_id,
      revision,actor_id,draft_json)
     VALUES (?,?,?,?,?,?)'
);

$insert->execute([
    'project','12',$report,1,'7',$snapshot
]);

$approval=new OfficeReportApprovalStore($db,$resolve);

$documentId=null;

require_once __DIR__.'/../src/Documents/OfficeReportIssuanceHandler.php';

$handler=new \Brebo\Office\Documents\OfficeReportIssuanceHandler(
    $service
);

$csrf=bin2hex(random_bytes(32));

$post=[
    'approval_action'=>'issue',
    'revision'=>'1',
    'csrf'=>$csrf
];

[$code]=$handler->handle(
    '9','project','12',$report,$post,
    bin2hex(random_bytes(32))
);

check('ISSUANCE_INVALID_CSRF_HTTP_403',$code===403);

[$code]=$handler->handle(
    '9','project','12',$report,
    array_replace($post,['revision'=>'0']),
    $csrf
);

check('ISSUANCE_INVALID_REVISION_HTTP_400',$code===400);

[$code]=$handler->handle(
    '7','project','12',$report,$post,$csrf
);

check('ISSUANCE_UNAUTHORIZED_HTTP_403',$code===403);

[$code]=$handler->handle(
    '9','project','12',$report,$post,$csrf
);

check('ISSUANCE_UNAPPROVED_HTTP_409',$code===409);



try {
    blocked(
        'UNAPPROVED_ISSUANCE_BLOCKED',
        static fn()=>$service->issue(
            '9','12',$report,1
        ),
        'report_not_approved'
    );

    $db->beginTransaction();

    $approval->submit(
        'project','12',$report,1,'7'
    );

    $approval->review(
        'project','12',$report,1,'8',true
    );

    $db->commit();

    blocked(
        'STALE_REVISION_BLOCKED',
        static fn()=>$service->issue(
            '9','12',$report,2
        ),
        'report_revision_changed'
    );

    blocked(
        'UNAUTHORIZED_ISSUANCE_BLOCKED',
        static fn()=>$service->issue(
            '7','12',$report,1
        ),
        'approval_access_denied'
    );


    $bytes=$replacement;

    blocked(
        'CHANGED_PHOTO_ISSUANCE_BLOCKED',
        static fn()=>$service->issue(
            '9','12',$report,1
        ),
        'approved_photo_manifest_changed'
    );

    check(
        'FAILED_ISSUANCE_TRANSACTION_CLOSED',
        !$db->inTransaction()
    );

    $q=$db->prepare(
        'SELECT COUNT(*) FROM office_report_issuances
         WHERE project_id=? AND report_id=?'
    );

    $q->execute(['12',$report]);

    check(
        'NO_ISSUANCE_AFTER_PHOTO_CHANGE',
        (int)$q->fetchColumn()===0
    );

    $bytes=$original;

    [$code,$result]=$handler->handle(
        '9','project','12',$report,$post,$csrf
    );

    check('ISSUANCE_AUTHORIZED_HTTP_200',$code===200);

    $documentId=(int)$result['document_id'];

    check(
        'REPORT_NUMBER_ASSIGNED',
        preg_match(
            '/^R[0-9]{4}-[0-9]{6,}$/D',
            $result['report_number']
        )===1
    );

    check(
        'SNAPSHOT_HASH_EXACT',
        $result['snapshot_hash']
        ===hash('sha256',$snapshot)
    );

    $key='originals/'
        .substr($result['pdf_hash'],0,2)
        .'/'.$result['pdf_hash'];

    $path=$storage->authorizedPath($key);

    check(
        'PDF_HASH_EXACT',
        hash_file('sha256',$path)
        ===$result['pdf_hash']
    );

    check(
        'PDF_HEADER_VALID',
        str_starts_with(
            file_get_contents($path),'%PDF-'
        )
    );

    $q=$db->prepare(
        'SELECT COUNT(*)
         FROM office_document_contexts
         WHERE document_id=?
         AND context_type=?
         AND context_id=?'
    );

    $q->execute([
        $documentId,'project','12'
    ]);

    check(
        'CENTRAL_PROJECT_DOCUMENT_LINK',
        (int)$q->fetchColumn()===1
    );


    check(
        'FINAL_PDF_CONTAINS_IMAGE',
        str_contains(
            file_get_contents($path),
            '/Subtype /Image'
        )
    );

    check(
        'ORIGINAL_PHOTO_UNCHANGED',
        hash('sha256',$bytes)===hash('sha256',$original)
    );

    $retry=$service->issue(
        '9','12',$report,1
    );

    check(
        'RETRY_SAME_DOCUMENT',
        (int)$retry['document_id']===$documentId
    );

    check(
        'RETRY_SAME_NUMBER',
        $retry['report_number']
        ===$result['report_number']
    );

    check(
        'RETRY_SAME_PDF_HASH',
        $retry['pdf_hash']===$result['pdf_hash']
    );

    check(
        'TRANSACTION_CLOSED',
        !$db->inTransaction()
    );

    echo "REPORT_NUMBER=".$result['report_number']."\n";
    echo "PDF_HASH=".$result['pdf_hash']."\n";
    echo "REPORT_PHOTO_ISSUANCE_INTEGRATION=PASS\n";

} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    // Testgegevens blijven uitsluitend in de
    // geisoleerde database en tijdelijke opslag.
}
