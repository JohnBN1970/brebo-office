<?php

declare(strict_types=1);

// Office Projectmanager authorization.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (!in_array(($_SERVER['REQUEST_METHOD'] ?? ''), ['GET', 'POST'], true)) {
  header('Allow: GET, POST');
  http_response_code(405);
  exit;
}
if (getenv('OFFICE_NATIVE_PROJECTS_ENABLED') !== 'enabled'
  || getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') !== 'enabled') {
  http_response_code(503);
  exit('Projecten zijn nog niet beschikbaar.');
}
$host = $_SERVER['HTTP_HOST'] ?? '';
$allowedHost = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowedHost) || $allowedHost === '' || !hash_equals($allowedHost, (string) $host)
  || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
  http_response_code(403);
  exit;
}
try {
  foreach ([
    'OfficeMount.php',
    'WebsiteCrmOperatorContext.php',
    'WebsiteCrmOperatorSessionProviderInterface.php',
    'WebsiteOfficeCrmSessionRepository.php',
    'WebsiteOfficeCrmCookieSessionProvider.php',
  ] as $file) {
    require_once dirname(__DIR__) . '/src/Intake/' . $file;
  }
  // Project detail uses the same native project schema as the portfolio.
  // Do not require legacy project classes absent from the VPS release.
  require_once dirname(__DIR__) . '/src/Project/OfficeNativeProjectAccess.php';
  $dsn = getenv('OFFICE_INTAKE_PDO_DSN');
  if (!is_string($dsn) || $dsn === '') throw new RuntimeException('Office database unavailable.');
  $db = new PDO($dsn, getenv('OFFICE_INTAKE_DB_USER') ?: '', getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
  ]);
  $sessions = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
    new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time()
  );
  $operator = $sessions->currentOperator();
  if ($operator === null) {
    $queryRouter = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === '/index.php';
    header('Location: ' . (\Brebo\Office\Intake\OfficeMount::isTest() ? \Brebo\Office\Intake\OfficeMount::route('inloggen') : ($queryRouter ? '/index.php?office_route=inloggen' : '/office/inloggen')), true, 302);
    exit;
  }
  $projectId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
  if (!is_int($projectId)) {
    http_response_code(400);
    exit('Ongeldig projectnummer.');
  }
  if (!(new \Brebo\Office\Project\OfficeNativeProjectAccess($db))->canRead((int) $operator->operatorId, $projectId)) {
    http_response_code(404);
    exit('Project niet gevonden.');
  }
  $projectQuery = $db->prepare('SELECT id, code, title, status FROM office_projects WHERE id = :project_id LIMIT 1');
  $projectQuery->execute([':project_id' => $projectId]);
  $project = $projectQuery->fetch(PDO::FETCH_ASSOC) ?: null;
  if ($project === null) {
    http_response_code(404);
    exit('Project niet gevonden.');
  }
  $canManage = (new \Brebo\Office\Project\OfficeNativeProjectAccess($db))->canManage((int) $operator->operatorId, $projectId);

  if (!\Brebo\Office\Intake\OfficeMount::isTest()
      || getenv('OFFICE_TEST_PROJECTMANAGER_ENABLED') !== 'enabled') {
    http_response_code(503);
    exit('Projectmanager is nog niet vrijgegeven.');
  }


  $projectDocuments = static function () use ($db): \Brebo\Office\Documents\OfficeProjectDocumentService {
    foreach (['OfficePrivateFileStorage', 'OfficeDocumentRegistry', 'OfficeProjectDocumentService'] as $file) {
      require_once dirname(__DIR__).'/src/Documents/'.$file.'.php';
    }
    return new \Brebo\Office\Documents\OfficeProjectDocumentService(
      $db,
      new \Brebo\Office\Documents\OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT')),
      new \Brebo\Office\Documents\OfficeDocumentRegistry($db),
      new \Brebo\Office\Project\OfficeNativeProjectAccess($db)
    );
  };

  if (isset($_GET['document'])) {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
      http_response_code(405);
      exit;
    }
    $documentId = filter_var($_GET['document'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($documentId === false) {
      http_response_code(400);
      exit;
    }
    try {
      $file = $projectDocuments()->authorizedDownload((int)$operator->operatorId, $projectId, $documentId);
      $inline = ($_GET['inline'] ?? '') === '1' && in_array($file['mime_type'], ['image/jpeg', 'image/png'], true);
      header('Content-Type: '.($inline ? $file['mime_type'] : 'application/octet-stream'));
      header('Content-Disposition: '.($inline ? 'inline' : 'attachment')."; filename*=UTF-8''".rawurlencode($file['filename']));
      readfile($file['path']);
    } catch (\RuntimeException) {
      http_response_code(404);
    }
    exit;
  }

  // PROJECTMANAGER_API_V1
  if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=UTF-8');

    $respond = static function (int $status, array $data): never {
      http_response_code($status);
      echo json_encode($data, JSON_THROW_ON_ERROR);
      exit;
    };

    require_once dirname(__DIR__)
      . '/src/Project/OfficeProjectmanagerRepository.php';

    $repo = new \Brebo\Office\Project\OfficeProjectmanagerRepository($db);
    $actor = (int)$operator->operatorId;

    $financePermissions = new \Brebo\Office\Finance\OfficeFinanceAccess($db, (string)$actor);
    $financeTypes = \Brebo\Office\Project\OfficeProjectmanagerFinance::TYPES;
    try {
      if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $type = $_GET['type'] ?? '';

        if (!is_string($type)) {
          $respond(400, ['error'=>'Ongeldig recordtype']);
        }

        $financial = in_array($type, $financeTypes, true);
        if ($financial && !$financePermissions->allows('read')) {
          $respond(403, ['error'=>'Financiële toegang geweigerd']);
        }

        $token = $_COOKIE['office_pm_csrf'] ?? '';
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
          $token = bin2hex(random_bytes(32));
        }

        setcookie('office_pm_csrf', $token, [
          'path'=>'/office-test/',
          'secure'=>true,
          'httponly'=>true,
          'samesite'=>'Strict'
        ]);

        if (isset($_GET['history'])) {
          if (!is_string($_GET['history']) || (isset($_GET['entry']) && !is_string($_GET['entry']))) {
            $respond(400, ['error'=>'Ongeldige recordsleutel']);
          }
          $respond(200, ['history'=>$repo->history($projectId, $actor, $type, $_GET['history'], $_GET['entry'] ?? null)]);
        }

        $respond(200, [
          'project'=>[
            'id'=>(int)$project['id'],
            'code'=>$project['code'],
            'title'=>$project['title'],
            'status'=>$project['status']
          ],
          'canManage'=>$canManage,
          'canFinanceWrite'=>$financial && $canManage && $financePermissions->allows('draft_edit'),
          'csrf'=>$token,
          'records'=>$repo->list($projectId, $actor, $type)
        ]);
      }

      if (!$canManage) {
        $respond(403, ['error'=>'Geen schrijfrechten']);
      }

      $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
      $cookie = $_COOKIE['office_pm_csrf'] ?? '';

      if (!is_string($csrf) || !is_string($cookie)
          || strlen($csrf) !== 64
          || !ctype_xdigit($csrf)
          || !hash_equals($cookie, $csrf)) {
        $respond(403, ['error'=>'Ongeldige formulierbeveiliging']);
      }

      $contentType = strtolower(
        trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])
      );

      if (($_GET['type'] ?? '') === 'photo_upload') {
        $upload = $_FILES['photo'] ?? [];
        if ($contentType !== 'multipart/form-data' || ($upload['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($upload['tmp_name'] ?? null)) {
          $respond(422, ['error'=>'Kies een geldige foto']);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
          $respond(422, ['error'=>'Kies een JPEG- of PNG-foto']);
        }
        $documentId = $projectDocuments()->upload($actor, $projectId, $upload['tmp_name'],
          'projectmanager-foto-'.bin2hex(random_bytes(6)).($mime === 'image/png' ? '.png' : '.jpg'), 'Projectmanager-foto');
        $respond(200, ['documentId'=>$documentId]);
      }

      if ($contentType !== 'application/json') {
        $respond(415, ['error'=>'JSON vereist']);
      }

      $raw = file_get_contents('php://input', false, null, 0, 2100001);

      if ($raw === false || strlen($raw) > 2100000) {
        $respond(413, ['error'=>'Verzoek te groot']);
      }

      $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);

      if (!is_array($data)
          || !is_string($data['type'] ?? null)
          || !is_string($data['key'] ?? null)
          || !is_string($data['title'] ?? null)
          || !is_array($data['payload'] ?? null)
          || !is_int($data['revision'] ?? null)
          || (isset($data['documentId']) && !is_int($data['documentId']))) {
        $respond(422, ['error'=>'Ongeldige recordgegevens']);
      }

      if (in_array($data['type'], $financeTypes, true)
          && (!$financePermissions->allows('read') || !$financePermissions->allows('draft_edit'))) {
        $respond(403, ['error'=>'Financiële schrijfrechten vereist']);
      }

      $revision = $repo->save(
        $projectId,
        $actor,
        $data['type'],
        $data['key'],
        $data['title'],
        $data['payload'],
        $data['revision'],
        $data['documentId'] ?? null
      );

      $respond(200, [
        'saved'=>true,
        'revision'=>$revision
      ]);

    } catch (\JsonException $error) {
      $respond(400, ['error'=>'Ongeldige JSON']);
    } catch (\DomainException $error) {
      $respond(409, ['error'=>$error->getMessage()]);
    } catch (\Throwable $error) {
      error_log('Projectmanager API: '.get_class($error));
      $respond(503, ['error'=>'Centrale opslag niet beschikbaar']);
    }
  }

  if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
  }

  header('Content-Type: text/html; charset=UTF-8');

  // Render only the reviewed test interface; no production route.
  $nonce = base64_encode(random_bytes(24));
  header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce' blob:; worker-src blob:; connect-src 'self' blob:; img-src 'self' data: blob:; style-src 'unsafe-inline'; font-src data: blob:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
  require_once dirname(__DIR__).'/src/Project/OfficeProjectmanagerContext.php';
  $officeContext = (new \Brebo\Office\Project\OfficeProjectmanagerContext($db))->read(
    $projectId, (string)$operator->operatorId, $operator->canEditCrm
  );
  $context = json_encode(['project'=>[
    'id'=>(string)$projectId, 'name'=>(string)$project['title'],
    'code'=>$project['code'], 'status'=>$project['status'],
    'client'=>$officeContext['client'] ?? 'Opdrachtgever',
    'storage'=>'brebo-projectmanager:'.$projectId,
  ], 'office'=>$officeContext, 'canManage'=>$canManage, 'csrf'=>''],
    JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
  $html = file_get_contents(dirname(__DIR__).'/src/Project/Projectmanager/integrated-v27.html');
  if ($html === false || substr_count($html, '<script>') !== 1) {
    throw new RuntimeException('Interface unavailable');
  }
  $integration = file_get_contents(dirname(__DIR__).'/src/Project/Projectmanager/office-context.js');
  if ($integration === false || stripos($integration, '</script') !== false
      || substr_count($html, '</script>') !== 1) {
    throw new RuntimeException('Office context interface unavailable');
  }
  $html = str_replace('</script>', '</script><script nonce="'.$nonce.'">'.$integration.'</script>', $html);
  echo str_replace('<script>', '<script nonce="'.$nonce.'">window.OFFICE_PM='.$context.';</script><script nonce="'.$nonce.'">', $html);

} catch (\Throwable $error) {
  error_log('Office Projectmanager: '.get_class($error));
  http_response_code(503);
  exit('Projectmanager tijdelijk niet beschikbaar.');
}
