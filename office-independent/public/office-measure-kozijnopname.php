<?php
declare(strict_types=1);

use Brebo\Office\Process\OfficeCl204KozijnMeasureHttp as Http;
use Brebo\Office\Process\OfficeCl204KozijnMeasureService as Service;
use Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider;
use Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository;

require_once dirname(__DIR__)
    . '/src/Process/OfficeCl204KozijnMeasureHttp.php';

$emit = static function(array $response): never {
    http_response_code($response['status']);

    foreach ($response['headers'] as $name=>$value) {
        header($name.': '.$value);
    }

    header('Referrer-Policy: no-referrer');

    echo $response['body'];
    exit;
};

$deny = static function(
    int $status,
    string $code
) use ($emit): never {
    $emit(Http::error($status,$code));
};

if (
    getenv('OFFICE_BASE_PATH') !== '/office-test'
    || getenv('OFFICE_TEST_MEASURE_KOZIJN_API_ENABLED') !== 'enabled'
    || getenv('OFFICE_NATIVE_PROJECTS_ENABLED') !== 'enabled'
    || getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') !== 'enabled'
    || getenv('OFFICE_TEST_CL204_OPNAMES_READ_ENABLED') !== 'enabled'
) {
    $deny(503,'MEASURE_NOT_ENABLED');
}

$host=$_SERVER['HTTP_HOST'] ?? '';
$allowed=getenv('OFFICE_PUBLIC_HOST');

if (
    !is_string($host)
    || !is_string($allowed)
    || $allowed===''
    || !hash_equals($allowed,$host)
    || empty($_SERVER['HTTPS'])
    || $_SERVER['HTTPS']==='off'
) {
    $deny(403,'ACCESS_DENIED');
}

$method=$_SERVER['REQUEST_METHOD'] ?? '';

if (!in_array($method,['GET','PUT'],true)) {
    $response=Http::error(405,'METHOD_NOT_ALLOWED');
    $response['headers']['Allow']='GET, PUT';
    $emit($response);
}

$buildingId=filter_input(
    INPUT_GET,
    'building_id',
    FILTER_VALIDATE_INT,
    ['options'=>['min_range'=>1]]
);

$opnameId=filter_input(
    INPUT_GET,
    'opname_id',
    FILTER_VALIDATE_INT,
    ['options'=>['min_range'=>1]]
);

if (!is_int($buildingId) || !is_int($opnameId)) {
    $deny(400,'INVALID_CONTEXT');
}

try {
    foreach ([
        'OfficeMount.php',
        'WebsiteCrmOperatorContext.php',
        'WebsiteCrmOperatorSessionProviderInterface.php',
        'WebsiteOfficeCrmSessionRepository.php',
        'WebsiteOfficeCrmCookieSessionProvider.php'
    ] as $file) {
        require_once dirname(__DIR__)
            . '/src/Intake/'.$file;
    }

    require_once dirname(__DIR__)
        . '/src/Process/OfficeCl204KozijnMeasureService.php';

    $dsn=getenv('OFFICE_INTAKE_PDO_DSN');

    if (!is_string($dsn)
        || !str_starts_with($dsn,'mysql:')) {
        $deny(503,'STORAGE_UNAVAILABLE');
    }

    $db=new PDO(
        $dsn,
        getenv('OFFICE_INTAKE_DB_USER') ?: '',
        getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
        [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES=>false
        ]
    );

    $provider=new WebsiteOfficeCrmCookieSessionProvider(
        new WebsiteOfficeCrmSessionRepository($db),
        $_COOKIE,
        time()
    );

    $operator=$provider->currentOperator();

    if ($operator===null) {
        $deny(401,'LOGIN_REQUIRED');
    }

    $operatorId=(int)$operator->operatorId;

    if ($operatorId<1) {
        $deny(403,'ACCESS_DENIED');
    }

    $service=new Service($db);

    $secret=getenv('OFFICE_CL204_CSRF_SECRET');
    $session=(string)$operator->sessionId;

    $writeEnabled=
        getenv('OFFICE_TEST_CL204_OPNAMES_WRITE_ENABLED')
            ==='enabled'
        && is_string($secret)
        && strlen($secret)>=32
        && strlen($session)===64;

    $csrf='';

    if ($writeEnabled) {
        $csrf=hash_hmac(
            'sha256',
            'MEASURE:CL204:'.$buildingId.':'.$opnameId,
            $session.$secret
        );
    }

    if ($method==='PUT') {
        if (!$writeEnabled) {
            $deny(403,'WRITE_DISABLED');
        }

        $origin=$_SERVER['HTTP_ORIGIN'] ?? '';

        if (!is_string($origin)
            || !hash_equals('https://'.$host,$origin)) {
            $deny(403,'ACCESS_DENIED');
        }

        $provided=$_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

        if (!is_string($provided)
            || !hash_equals($csrf,$provided)) {
            $deny(403,'ACCESS_DENIED');
        }
    }

    $body='';

    if ($method==='PUT') {
        $stream=fopen('php://input','rb');

        if ($stream===false) {
            $deny(400,'INVALID_SUBMISSION');
        }

        $body=stream_get_contents(
            $stream,
            Http::MAX_BODY_BYTES+1
        );

        fclose($stream);

        if (!is_string($body)) {
            $deny(400,'INVALID_SUBMISSION');
        }
    }

    $response=Http::dispatch(
        $method,
        $operatorId,
        $buildingId,
        $opnameId,
        true,
        (string)($_SERVER['CONTENT_TYPE'] ?? ''),
        $body,
        [$service,'load'],
        [$service,'save']
    );

    if ($method==='GET'
        && $response['status']===200
        && $writeEnabled) {

        $q=$db->prepare(
            "SELECT 1
               FROM office_project_buildings pb
               JOIN office_project_memberships m
                 ON m.project_id=pb.project_id
               JOIN office_operator_accounts a
                 ON a.id=m.operator_id AND a.active=1
               JOIN office_buildings b
                 ON b.id=pb.building_id AND b.active=1
              WHERE pb.building_id=?
                AND m.operator_id=?
                AND m.permission='manage'
              LIMIT 1"
        );

        $q->execute([$buildingId,$operatorId]);

        if ($q->fetchColumn()!==false) {
            $response['headers']['X-CSRF-Token']=$csrf;
        }
    }

    $emit($response);

} catch (Throwable $e) {
    error_log(
        'Office Measure survey: '.get_class($e)
    );

    $deny(503,'MEASURE_UNAVAILABLE');
}
