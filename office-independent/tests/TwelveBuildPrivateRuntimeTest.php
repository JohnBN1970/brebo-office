<?php
declare(strict_types=1);

foreach (['Client', 'Authentication', 'HttpTransport', 'PrivateConfig', 'Invitations', 'Factory'] as $class) {
    require_once __DIR__ . '/../src/Integrations/TwelveBuild/TwelveBuild' . $class . '.php';
}

use Brebo\Office\Integrations\TwelveBuild\TwelveBuildPrivateConfig;
use Brebo\Office\Integrations\TwelveBuild\TwelveBuildFactory;
use Brebo\Office\Integrations\TwelveBuild\TwelveBuildHttpTransport;
use Brebo\Office\Integrations\TwelveBuild\TwelveBuildInvitations;

$path = tempnam(sys_get_temp_dir(), '12build-config-');
if ($path === false) {
    throw new RuntimeException('Unable to create fixture.');
}
$fixture = [
    'login' => 'fixture+office@example.invalid',
    'api_key' => 'fixture&key=+ /?',
    'base_url' => 'https://app.12build.com/nl_NL/rest/bs_1.0',
];
$oldLogin = getenv('TWELVEBUILD_LOGIN', true);
$oldKey = getenv('TWELVEBUILD_API_KEY', true);
try {
    file_put_contents($path, '<?php return ' . var_export($fixture, true) . ';');
    chmod($path, 0600);
    $config = TwelveBuildPrivateConfig::load($path);
    $client = TwelveBuildFactory::fromPrivateConfig($path);
    if ($config !== $fixture || !is_object($client)) {
        throw new RuntimeException('Connector factory failed.');
    }
    [$build, $parse] = TwelveBuildFactory::authCallbacks($config);
    $request = $build($fixture['api_key']);
    if ($request !== ['method' => 'POST', 'query' => ['login' => $fixture['login'], 'apiKey' => $fixture['api_key']]]) {
        throw new RuntimeException('12Build authentication query invalid.');
    }
    $urlBuilder = new ReflectionMethod(TwelveBuildHttpTransport::class, 'requestUrl');
    $url = $urlBuilder->invoke(null, $fixture['base_url'] . '/tokens', $request);
    if ($url !== $fixture['base_url'] . '/tokens?login=fixture%2Boffice%40example.invalid&apiKey=fixture%26key%3D%2B%20%2F%3F') {
        throw new RuntimeException('12Build query encoding invalid.');
    }
    $listUrl = $urlBuilder->invoke(null, $fixture['base_url'] . '/invitation/list', [
        'method' => 'POST', 'query' => ['type' => 'archive', 'offset' => 50, 'limit' => 50, 'sort' => 'desc'],
    ]);
    if ($listUrl !== $fixture['base_url'] . '/invitation/list?type=archive&offset=50&limit=50&sort=desc') {
        throw new RuntimeException('12Build list URL invalid.');
    }
    if ($parse(['token' => 'fixture-token']) !== ['token' => 'fixture-token', 'expires_in' => 3600]) {
        throw new RuntimeException('Token parsing failed.');
    }
    foreach ([['error' => 'unauthorized'], ['token' => "bad\r\nheader"], ['accessToken' => 'wrong-contract']] as $invalid) {
        try {
            $parse($invalid);
            throw new RuntimeException('Invalid token accepted.');
        } catch (UnexpectedValueException $expected) {
        }
    }
    foreach (['http://example.invalid/tokens', 'https://user@example.invalid/tokens', 'https://example.invalid/tokens?existing=1'] as $badUrl) {
        try {
            $urlBuilder->invoke(null, $badUrl, $request);
            throw new RuntimeException('Unsafe URL accepted.');
        } catch (InvalidArgumentException $expected) {
        }
    }
    putenv('TWELVEBUILD_LOGIN=' . $fixture['login']);
    putenv('TWELVEBUILD_API_KEY=' . $fixture['api_key']);
    if (TwelveBuildPrivateConfig::fromProcessEnvironment() !== $fixture
        || !(TwelveBuildFactory::invitationsFromProcessEnvironment() instanceof TwelveBuildInvitations)) {
        throw new RuntimeException('CLI environment configuration failed.');
    }
    putenv('TWELVEBUILD_API_KEY');
    $rejected = false;
    try {
        TwelveBuildPrivateConfig::fromProcessEnvironment();
    } catch (RuntimeException $expected) {
        $rejected = true;
    }
    if (!$rejected) {
        throw new RuntimeException('Missing CLI key accepted.');
    }
    chmod($path, 0644);
    clearstatcache(true, $path);
    $rejected = false;
    try {
        TwelveBuildPrivateConfig::load($path);
    } catch (RuntimeException $expected) {
        $rejected = true;
    }
    if (!$rejected) {
        throw new RuntimeException('Public config accepted.');
    }
    chmod($path, 0600);
    clearstatcache(true, $path);
    $invalidBase = $fixture;
    $invalidBase['base_url'] .= '/api';
    file_put_contents($path, '<?php return ' . var_export($invalidBase, true) . ';');
    $rejected = false;
    try {
        TwelveBuildPrivateConfig::load($path);
    } catch (RuntimeException $expected) {
        $rejected = true;
    }
    if (!$rejected) {
        throw new RuntimeException('Unverified base accepted.');
    }
} finally {
    putenv($oldLogin === false ? 'TWELVEBUILD_LOGIN' : 'TWELVEBUILD_LOGIN=' . $oldLogin);
    putenv($oldKey === false ? 'TWELVEBUILD_API_KEY' : 'TWELVEBUILD_API_KEY=' . $oldKey);
    unlink($path);
}
echo "12Build private runtime and query encoding fixture tests passed\n";
