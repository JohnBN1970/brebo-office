<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

/** Proposal-only transport. Live dossier rights and deliberate context selection belong to the controller. */
final class OfficeMarketingAiClient
{
    private const CONTRACT = 'marketing-proposal-v1';
    private const PATH = '/v1/marketing/propose';
    private const ENDPOINT = 'https://brebo-integration-api.john-boon.workers.dev'.self::PATH;
    private const MAX_BODY_BYTES = 32768;
    private const MAX_RESPONSE_BYTES = 65536;
    private const MAX_PROPOSAL_BYTES = 20000;

    private readonly \Closure $transport;
    private readonly \Closure $clock;
    private readonly \Closure $requestId;

    /** Test transports receive the fixed URL, exact signed body and signed headers; never request parameters. */
    public function __construct(?callable $transport = null, ?callable $clock = null, ?callable $requestId = null)
    {
        $this->transport = \Closure::fromCallable($transport ?? self::send(...));
        $this->clock = \Closure::fromCallable($clock ?? static fn(): int => time());
        $this->requestId = \Closure::fromCallable($requestId ?? self::uuid(...));
    }

    public function propose(string $actor, array $draft): array
    {
        require_once __DIR__.'/OfficeMarketingAvailability.php';
        require_once __DIR__.'/OfficeMarketingContentDraft.php';
        require_once __DIR__.'/OfficeMarketingContentPrompt.php';
        if (!preg_match('/^[1-9][0-9]{0,18}$/D', $actor)) throw new \InvalidArgumentException('Ongeldige Marketinggebruiker.');
        if (!OfficeMarketingAvailability::aiReady()) throw new \RuntimeException('marketing_ai_unavailable');
        $validated = OfficeMarketingContentDraft::validate($draft);
        $task = OfficeMarketingContentPrompt::build($validated);
        $draftJson = json_encode($validated, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $draftHash = hash('sha256', $draftJson);
        $body = json_encode([
            'contract' => self::CONTRACT, 'actorId' => $actor, 'task' => $task,
            'draftHash' => $draftHash, 'contentType' => $validated['content_type'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($body) > self::MAX_BODY_BYTES) throw new \InvalidArgumentException('De AI-opdracht is te groot voor de koppeling.');
        $requestId = ($this->requestId)();
        $timestamp = ($this->clock)();
        if (!is_string($requestId) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/Di', $requestId)
            || !is_int($timestamp) || $timestamp <= 0) throw new \RuntimeException('marketing_ai_unavailable');
        $canonical = implode("\n", ['POST', self::PATH, hash('sha256', $body), (string)$timestamp, $requestId]);
        $headers = [
            'Content-Type: application/json', 'Accept: application/json',
            'X-BREBO-Request-Id: '.$requestId, 'X-BREBO-Timestamp: '.$timestamp,
            'X-BREBO-Signature: v1='.hash_hmac('sha256', $canonical, (string)getenv('OFFICE_INTEGRATION_SHARED_SECRET')),
        ];
        try {
            $response = ($this->transport)(self::ENDPOINT, $body, $headers);
        } catch (\Throwable) {
            throw new \RuntimeException('marketing_ai_unconfirmed');
        }
        if (!is_array($response) || ($response['status'] ?? null) !== 200 || !is_string($response['body'] ?? null)
            || strlen($response['body']) > self::MAX_RESPONSE_BYTES) throw new \RuntimeException('marketing_ai_unconfirmed');
        try {
            $result = json_decode($response['body'], true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('marketing_ai_invalid_response');
        }
        if (!is_array($result) || ($result['status'] ?? null) !== 'ok' || ($result['contract'] ?? null) !== self::CONTRACT
            || ($result['request_id'] ?? null) !== $requestId || ($result['draft_hash'] ?? null) !== $draftHash
            || array_diff(array_keys($result), ['status', 'contract', 'request_id', 'draft_hash', 'proposal', 'stored', 'sent', 'published']) !== []) {
            throw new \RuntimeException('marketing_ai_invalid_response');
        }
        foreach (['stored', 'sent', 'published'] as $action) {
            if (array_key_exists($action, $result) && $result[$action] !== false) throw new \RuntimeException('marketing_ai_invalid_response');
        }
        $proposal = $result['proposal'] ?? null;
        if (!is_array($proposal) || array_diff(array_keys($proposal), ['text', 'humanReviewRequired', 'suggestedTools']) !== []
            || ($proposal['humanReviewRequired'] ?? null) !== true || ($proposal['suggestedTools'] ?? null) !== []
            || !is_string($proposal['text'] ?? null) || trim($proposal['text']) === '' || strlen($proposal['text']) > self::MAX_PROPOSAL_BYTES
            || !mb_check_encoding($proposal['text'], 'UTF-8') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $proposal['text'])) {
            throw new \RuntimeException('marketing_ai_invalid_response');
        }
        return ['text' => $proposal['text'], 'humanReviewRequired' => true, 'suggestedTools' => []];
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function send(string $url, string $body, array $headers): array
    {
        if ($url !== self::ENDPOINT || !function_exists('curl_init')) throw new \RuntimeException('marketing_ai_unavailable');
        $curl = curl_init(self::ENDPOINT);
        if ($curl === false) throw new \RuntimeException('marketing_ai_unavailable');
        $response = '';
        $configured = curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 35,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROXY => '', CURLOPT_NETRC => CURL_NETRC_IGNORED,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > self::MAX_RESPONSE_BYTES) return 0;
                $response .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!$configured) { curl_close($curl); throw new \RuntimeException('marketing_ai_unavailable'); }
        $success = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($success === false) throw new \RuntimeException('marketing_ai_unconfirmed');
        return ['status' => $status, 'body' => $response];
    }
}
