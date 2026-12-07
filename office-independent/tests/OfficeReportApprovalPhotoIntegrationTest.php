<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportApproval;
use Brebo\Office\Documents\OfficeReportApprovalStore;
use Brebo\Office\Documents\OfficeReportApprovalManifestStore;

require_once __DIR__.'/../src/Documents/OfficeReportApproval.php';
require_once __DIR__.'/../src/Documents/OfficeReportApprovalStore.php';

function check(string $label,bool $ok):void {
    if (!$ok) {
        throw new RuntimeException($label.' FAIL');
    }
    echo $label." PASS\n";
}

$db=new PDO(
    'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=brebo_report_studio_dev_20261207;charset=utf8mb4',
    'root','',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
);

check(
    'ISOLATED_DATABASE',
    $db->query('SELECT DATABASE()')->fetchColumn()
    ==='brebo_report_studio_dev_20261207'
);

putenv('OFFICE_TEST_REPORT_MANIFEST_ENABLED=enabled');

$report='TEST_PHOTO_'.bin2hex(random_bytes(8));

$image=imagecreatetruecolor(20,20);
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
    if (!in_array($actor,['7','8'],true)
        || $type!=='project'
        || $id!=='12'
        || $documentId!=='15') {
        throw new RuntimeException('photo_access_denied');
    }

    return $bytes;
};

$draft=[
    'schema_version'=>1,
    'status'=>'draft',
    'title'=>'Foto integratietest',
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
                        'caption'=>'Originele foto'
                    ]
                ]
            ]
        ]
    ]
];

$db->beginTransaction();

try {
    $q=$db->prepare(
        'INSERT INTO office_report_draft_revisions
         (context_type,context_id,report_id,
          revision,actor_id,draft_json)
         VALUES (?,?,?,?,?,?)'
    );

    $q->execute([
        'project','12',$report,1,'7',
        json_encode($draft,JSON_THROW_ON_ERROR)
    ]);

    $store=new OfficeReportApprovalStore(
        $db,$resolve
    );

    $submitted=$store->submit(
        'project','12',$report,1,'7'
    );

    check(
        'PHOTO_REPORT_SUBMITTED',
        $submitted['status']==='submitted'
    );

    $manifest=(new OfficeReportApprovalManifestStore(
        $db
    ))->read('project','12',$report,1);

    check(
        'ORIGINAL_PHOTO_HASH_PERSISTED',
        $manifest['photo1']['original_sha256']
        ===hash('sha256',$original)
    );

    $bytes=$replacement;

    try {
        $store->review(
            'project','12',$report,1,'8',true
        );

        throw new LogicException(
            'CHANGED_PHOTO_NOT_BLOCKED'
        );
    } catch (RuntimeException $error) {
        check(
            'CHANGED_PHOTO_APPROVAL_BLOCKED',
            $error->getMessage()
            ==='approved_photo_manifest_changed'
        );
    }

    $bytes=$original;

    $approved=$store->review(
        'project','12',$report,1,'8',true
    );

    check(
        'ORIGINAL_PHOTO_APPROVED',
        $approved['status']==='approved'
    );

    check(
        'INDEPENDENT_REVIEWER',
        $approved['reviewed_by']==='8'
    );

} finally {
    $db->rollBack();
}

foreach ([
    'office_report_draft_revisions',
    'office_report_approvals',
    'office_report_approval_manifests'
] as $table) {
    $q=$db->prepare(
        "SELECT COUNT(*) FROM $table WHERE report_id=?"
    );

    $q->execute([$report]);

    check(
        strtoupper($table).'_ROLLBACK',
        (int)$q->fetchColumn()===0
    );
}

putenv('OFFICE_TEST_REPORT_MANIFEST_ENABLED');

echo "REPORT_APPROVAL_PHOTO_INTEGRATION=PASS\n";
