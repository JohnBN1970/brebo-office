<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Marketing/OfficeMarketingAiClient.php';
require_once __DIR__.'/../src/Marketing/OfficeMarketingContentDraft.php';
require_once __DIR__.'/../src/Marketing/OfficeMarketingContentPrompt.php';

use Brebo\Office\Marketing\OfficeMarketingAiClient;
use Brebo\Office\Marketing\OfficeMarketingContentDraft;
use Brebo\Office\Marketing\OfficeMarketingContentPrompt;

$expect = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$denied = static function (callable $call, string $message) use ($expect): void {
    $failed = false;
    try { $call(); } catch (RuntimeException | InvalidArgumentException) { $failed = true; }
    $expect($failed, $message);
};
$configuration = [
    'OFFICE_BASE_PATH' => '/office-test', 'OFFICE_TEST_CRM_ENABLED' => 'enabled',
    'OFFICE_CRM_AUTH_MODE' => 'session_only', 'OFFICE_CRM_SESSION_MODE' => 'enabled',
    'OFFICE_LOGIN_ENABLED' => 'enabled', 'OFFICE_CRM_LEADS_SCHEMA_VERIFIED' => 'enabled',
    'OFFICE_TEST_MARKETING_ENABLED' => 'enabled', 'OFFICE_TEST_AI_PROPOSALS_ENABLED' => 'enabled',
    'OFFICE_MARKETING_AI_CONTRACT' => 'marketing-proposal-v1',
    'OFFICE_INTEGRATION_SHARED_SECRET' => 'fictitious-marketing-test-secret-only',
];
$previous = [];
foreach ($configuration as $name => $value) {
    $previous[$name] = getenv($name);
    putenv($name.'='.$value);
}
try {
    $id = '11111111-2222-4333-8444-555555555555';
    $now = 1796806800;
    $draft = ['content_type' => 'website', 'title' => 'Fictieve bedrijfstekst', 'source_facts' => 'Uitsluitend fictieve bronfeiten.',
        'source_reference' => 'Fictieve bron DOC-TEST', 'project_id' => null, 'published' => true, 'tools' => ['publish']];
    $calls = [];
    $transport = static function (string $url, string $body, array $headers) use (&$calls, $expect, $id, $now, $configuration): array {
        $expect($url === 'https://brebo-integration-api.john-boon.workers.dev/v1/marketing/propose', 'Native client used an unexpected endpoint');
        $request = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        $expect(array_keys($request) === ['contract', 'actorId', 'task', 'draftHash', 'contentType'], 'Unexpected request context or tools entered the envelope');
        $expect($request['contract'] === 'marketing-proposal-v1' && $request['actorId'] === '17', 'Request contract or actor changed');
        $headerMap = [];
        foreach ($headers as $header) { [$key, $value] = explode(': ', $header, 2); $headerMap[$key] = $value; }
        $expect(($headerMap['X-BREBO-Request-Id'] ?? null) === $id && ($headerMap['X-BREBO-Timestamp'] ?? null) === (string)$now, 'Request identity or clock was not signed');
        $signature = hash_hmac('sha256', implode("\n", ['POST', '/v1/marketing/propose', hash('sha256', $body), (string)$now, $id]), $configuration['OFFICE_INTEGRATION_SHARED_SECRET']);
        $expect(($headerMap['X-BREBO-Signature'] ?? null) === 'v1='.$signature, 'HMAC did not bind the exact method, route and request bytes');
        $calls[] = $request;
        return ['status' => 200, 'body' => json_encode([
            'status' => 'ok', 'contract' => 'marketing-proposal-v1', 'request_id' => $id,
            'draft_hash' => $request['draftHash'], 'stored' => false, 'sent' => false, 'published' => false,
            'proposal' => ['text' => 'Fictief voorstel voor menselijke beoordeling.', 'humanReviewRequired' => true, 'suggestedTools' => []],
        ], JSON_THROW_ON_ERROR)];
    };
    $client = new OfficeMarketingAiClient($transport, static fn(): int => $now, static fn(): string => $id);
    foreach (array_keys(array_diff_key(OfficeMarketingContentDraft::TYPES,['annual_plan'=>true])) as $type) {
        $input = $draft;
        $input['content_type'] = $type;
        if ($type === 'website_project') $input['project_id'] = 51;
        $proposal = $client->propose('17', $input);
        $request = $calls[array_key_last($calls)];
        $validated = OfficeMarketingContentDraft::validate($input);
        $expect($request['task'] === OfficeMarketingContentPrompt::build($input) && $request['contentType'] === $type, 'Native client bypassed the reviewed prompt');
        $expect($request['draftHash'] === hash('sha256', json_encode($validated, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), 'Draft hash differs from the content store hash');
        $expect($proposal['humanReviewRequired'] === true && $proposal['suggestedTools'] === [] && count($proposal) === 3, 'Proposal carries an action or missing review requirement');
        if ($type !== 'website_project') $expect(str_contains($request['task'], '"project_id": null') && !array_key_exists('projectId', $request), 'Company-wide context received a fictional project');
        $expect(!str_contains($request['task'], '"published"') && !str_contains($request['task'], '"tools"'), 'Untrusted form control fields entered the prompt');
    }

    $before = count($calls);
    $privatePlan = array_replace($draft,['content_type'=>'annual_plan','plan_brand'=>'Fictief merk','plan_year'=>'2030']);
    $denied(static fn() => $client->propose('17', $privatePlan), 'Internal annual plan reached external AI');
    $expect(count($calls) === $before, 'Private annual plan reached the AI transport');
    foreach (['0', '-1', '1e2', '01', '', '99999999999999999999'] as $actor) $denied(static fn() => $client->propose($actor, $draft), 'Invalid actor was accepted');
    $denied(static fn() => $client->propose('17', $draft + ['landing_url' => 'http://example.test/']), 'Invalid draft bypassed validation');
    $oversized = $draft;
    $oversized['source_facts'] = str_repeat('€', 4000);
    $denied(static fn() => $client->propose('17', $oversized), 'UTF-8 prompt byte limit was bypassed');
    foreach (['OFFICE_TEST_MARKETING_ENABLED' => 'disabled', 'OFFICE_TEST_AI_PROPOSALS_ENABLED' => 'disabled',
        'OFFICE_MARKETING_AI_CONTRACT' => 'old-contract', 'OFFICE_INTEGRATION_SHARED_SECRET' => 'short', 'OFFICE_BASE_PATH' => '/office'] as $name => $value) {
        putenv($name.'='.$value);
        $denied(static fn() => $client->propose('17', $draft), 'Availability gate was bypassed: '.$name);
        putenv($name.'='.$configuration[$name]);
    }
    $expect(count($calls) === $before, 'Rejected input or disabled availability reached the transport');

    $responseFor = static function (callable $change) use ($draft, $id): array {
        $validated = OfficeMarketingContentDraft::validate($draft);
        $result = ['status' => 'ok', 'contract' => 'marketing-proposal-v1', 'request_id' => $id,
            'draft_hash' => hash('sha256', json_encode($validated, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            'stored' => false, 'sent' => false, 'published' => false,
            'proposal' => ['text' => 'Fictief voorstel.', 'humanReviewRequired' => true, 'suggestedTools' => []]];
        return ['status' => 200, 'body' => json_encode($change($result), JSON_THROW_ON_ERROR)];
    };
    $invalidResults = [
        static function (array $r): array { $r['request_id'] = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'; return $r; },
        static function (array $r): array { $r['contract'] = 'other-v1'; return $r; },
        static function (array $r): array { $r['draft_hash'] = str_repeat('0', 64); return $r; },
        static function (array $r): array { $r['published'] = true; return $r; },
        static function (array $r): array { $r['sent'] = true; return $r; },
        static function (array $r): array { $r['stored'] = true; return $r; },
        static function (array $r): array { $r['proposal']['humanReviewRequired'] = false; return $r; },
        static function (array $r): array { $r['proposal']['suggestedTools'] = ['publish']; return $r; },
        static function (array $r): array { $r['proposal']['text'] = " \n\t "; return $r; },
        static function (array $r): array { $r['proposal']['text'] = str_repeat('€', 6667); return $r; },
        static function (array $r): array { $r['proposal']['text'] = "content\x00hidden"; return $r; },
        static function (array $r): array { $r['proposal']['publish'] = true; return $r; },
        static function (array $r): array { $r['execute'] = 'publish'; return $r; },
    ];
    foreach ($invalidResults as $change) {
        $bad = new OfficeMarketingAiClient(static fn(): array => $responseFor($change), static fn(): int => $now, static fn(): string => $id);
        $denied(static fn() => $bad->propose('17', $draft), 'An unbound or actionable response was accepted');
    }
    foreach ([['status' => 302, 'body' => '{}'], ['status' => 429, 'body' => '{}'], ['status' => 200, 'body' => 'not JSON'],
        ['status' => 200, 'body' => str_repeat('x', 65537)], ['status' => 200, 'body' => "\xff"]] as $response) {
        $bad = new OfficeMarketingAiClient(static fn(): array => $response, static fn(): int => $now, static fn(): string => $id);
        $denied(static fn() => $bad->propose('17', $draft), 'An unconfirmed HTTP response was accepted');
    }
    $broken = new OfficeMarketingAiClient(static fn() => throw new RuntimeException('fictitious-private-marker'), static fn(): int => $now, static fn(): string => $id);
    try { $broken->propose('17', $draft); throw new LogicException('Transport failure did not fail'); }
    catch (RuntimeException $error) { $expect($error->getMessage() === 'marketing_ai_unconfirmed', 'Provider failure leaked internal detail'); }
    echo "MARKETING_AI_CLIENT=PASS\n";
} finally {
    foreach ($previous as $name => $value) putenv($value === false ? $name : $name.'='.$value);
}
