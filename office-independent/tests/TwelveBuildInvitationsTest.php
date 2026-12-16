<?php
declare(strict_types=1);

foreach (['Client', 'Authentication', 'Invitations'] as $class) {
    require_once __DIR__ . '/../src/Integrations/TwelveBuild/TwelveBuild' . $class . '.php';
}
use Brebo\Office\Integrations\TwelveBuild\TwelveBuildClient;
use Brebo\Office\Integrations\TwelveBuild\TwelveBuildAuthentication;
use Brebo\Office\Integrations\TwelveBuild\TwelveBuildInvitations;

$calls = [];
$archive = array_map(static fn (int $id): array => ['id' => 'A_' . $id, 'lastUpdated' => 'fixture', 'status' => 'archive'], range(1, 10));
$recent = [['id' => 'R_1', 'lastUpdated' => 'fixture', 'status' => 'recent']];
$transport = static function (string $url, array $request, array $headers) use (&$calls, $archive, $recent): array {
    $calls[] = [$url, $request, $headers];
    if (str_ends_with($url, '/tokens')) {
        return ['token' => 'fixture-token'];
    }
    if (str_ends_with($url, '/invitation/list')) {
        $q = $request['query'];
        $rows = $q['type'] === 'recent' ? $recent : $archive;
        $page = array_slice($rows, $q['offset'], $q['limit']);
        return ['count' => ['total' => count($rows), 'result' => count($page)], 'rows' => $page];
    }
    return [];
};
$make = static fn (callable $transport): TwelveBuildInvitations => new TwelveBuildInvitations(
    new TwelveBuildClient('https://example.invalid', 'fixture-key', '/tokens', $transport),
    static fn (string $key): array => TwelveBuildAuthentication::request('fixture', $key),
    [TwelveBuildAuthentication::class, 'parse']
);
$api = $make($transport);
if ($api->all('recent', 4) !== $recent || $api->all('archive', 4) !== $archive) {
    throw new RuntimeException('Invitation pagination or source row preservation failed.');
}
$api->communication('ABC_123');
$api->projectDocuments('ABC_123');
if (count($calls) !== 7 || $calls[0][1] !== ['method' => 'POST', 'query' => ['login' => 'fixture', 'apiKey' => 'fixture-key']]
    || $calls[0][2] !== []) {
    throw new RuntimeException('Unexpected authentication or number of requests.');
}
$expectedPages = [['recent', 0], ['archive', 0], ['archive', 4], ['archive', 8]];
foreach ($expectedPages as $i => [$type, $offset]) {
    [$url, $request, $headers] = $calls[$i + 1];
    if (!str_ends_with($url, '/invitation/list')
        || $request !== ['method' => 'POST', 'query' => ['type' => $type, 'offset' => $offset, 'limit' => 4, 'sort' => 'desc']]
        || $headers !== ['X-Auth-Token' => 'fixture-token']) {
        throw new RuntimeException('Invitation list query or authentication mismatch.');
    }
}
if (!str_ends_with($calls[5][0], '/invitation/ABC_123/communication')
    || !str_ends_with($calls[6][0], '/invitation/ABC_123/projectDocuments')) {
    throw new RuntimeException('Communication or document route mismatch.');
}
foreach (['../evil', 'bad/id', ''] as $invalid) {
    try {
        $api->communication($invalid);
        throw new RuntimeException('Invalid invitation ID accepted.');
    } catch (InvalidArgumentException $expected) {
    }
}
foreach ([['type'=>'other','offset'=>0,'limit'=>4], ['type'=>'recent','offset'=>-1,'limit'=>4], ['type'=>'archive','offset'=>0,'limit'=>0]] as $invalid) {
    try {
        $api->list($invalid);
        throw new RuntimeException('Invalid page request accepted.');
    } catch (InvalidArgumentException $expected) {
    }
}
$empty = $make(static fn (string $url): array => str_ends_with($url, '/tokens')
    ? ['token' => 'fixture-token'] : ['count' => ['total' => 0, 'result' => 0], 'rows' => []]);
if ($empty->all('recent') !== []) {
    throw new RuntimeException('Empty collection failed.');
}
foreach ([
    ['count' => ['total' => 1, 'result' => 0], 'rows' => []],
    ['count' => ['total' => 2, 'result' => 2], 'rows' => [['id' => 'A']]],
    ['count' => ['total' => -1, 'result' => 0], 'rows' => []],
    ['items' => []],
] as $badPage) {
    $bad = $make(static fn (string $url): array => str_ends_with($url, '/tokens') ? ['token' => 'fixture-token'] : $badPage);
    try {
        $bad->all('recent');
        throw new RuntimeException('Partial or invalid page accepted.');
    } catch (UnexpectedValueException $expected) {
    }
}
$changing = $make(static function (string $url, array $request): array {
    if (str_ends_with($url, '/tokens')) {
        return ['token' => 'fixture-token'];
    }
    return ['count' => ['total' => $request['query']['offset'] === 0 ? 2 : 3, 'result' => 1], 'rows' => [['id' => 'A']]];
});
try {
    $changing->all('archive', 1);
    throw new RuntimeException('Changing total accepted as a complete collection.');
} catch (UnexpectedValueException $expected) {
}
echo "12Build invitation query and bounded pagination fixture tests passed\n";
