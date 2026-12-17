<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

/** Verified read-only invitation list boundary; storage and CRM remain separate. */
final class TwelveBuildInvitations
{
    private const MAX_PAGES = 1000;
    private const MAX_PAGE_SIZE = 100;

    private TwelveBuildClient $client;
    /** @var callable */
    private $authRequest;
    /** @var callable */
    private $authParse;

    public function __construct(TwelveBuildClient $client, callable $authRequest, callable $authParse)
    {
        $this->client = $client;
        $this->authRequest = $authRequest;
        $this->authParse = $authParse;
    }

    public function list(array $payload): array
    {
        $type = $payload['type'] ?? null;
        $offset = $payload['offset'] ?? null;
        $limit = $payload['limit'] ?? null;
        $sort = $payload['sort'] ?? 'desc';
        if (!in_array($type, ['recent', 'archive'], true) || !is_int($offset) || $offset < 0
            || !is_int($limit) || $limit < 1 || $limit > self::MAX_PAGE_SIZE || $sort !== 'desc') {
            throw new \InvalidArgumentException('Invalid 12Build invitation page parameters.');
        }
        return $this->client->request('/invitation/list', [
            'method' => 'POST',
            'query' => ['type' => $type, 'offset' => $offset, 'limit' => $limit, 'sort' => $sort],
        ], $this->authRequest, $this->authParse);
    }

    /**
     * Read a complete collection, preserving source rows. Fail instead of
     * delivering a partial collection on inconsistent counts or a page limit.
     * Storage-level deduplication and reconciliation are a separate step.
     */
    public function all(string $type, int $limit = 50): array
    {
        $offset = 0;
        $expectedTotal = null;
        $all = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $this->list(['type' => $type, 'offset' => $offset, 'limit' => $limit, 'sort' => 'desc']);
            $count = $response['count'] ?? null;
            $rows = $response['rows'] ?? null;
            if (!is_array($count) || !is_array($rows) || !array_is_list($rows)) {
                throw new \UnexpectedValueException('Invalid 12Build invitation page.');
            }
            $total = self::countValue($count['total'] ?? null);
            $result = self::countValue($count['result'] ?? null);
            if ($result !== count($rows) || $result > $limit || $offset > $total || $result > $total - $offset
                || ($expectedTotal !== null && $total !== $expectedTotal)) {
                throw new \UnexpectedValueException('Inconsistent 12Build invitation counts.');
            }
            $expectedTotal = $total;
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw new \UnexpectedValueException('Invalid 12Build invitation row.');
                }
                $all[] = $row;
            }
            $offset += $result;
            if ($offset === $total) {
                return $all;
            }
            if ($result === 0) {
                throw new \UnexpectedValueException('12Build pagination stopped before completion.');
            }
        }
        throw new \RuntimeException('12Build pagination safety limit reached.');
    }

    private static function countValue(mixed $value): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D', $value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($parsed !== false) {
                return $parsed;
            }
        }
        throw new \UnexpectedValueException('Invalid 12Build invitation count.');
    }

    public function communication(string $id): array
    {
        return $this->client->request('/invitation/' . $this->safeId($id) . '/communication', [
            'method' => 'GET',
        ], $this->authRequest, $this->authParse);
    }

    public function projectDocuments(string $id): array
    {
        return $this->client->request('/invitation/' . $this->safeId($id) . '/projectDocuments', [
            'method' => 'GET',
        ], $this->authRequest, $this->authParse);
    }

    private function safeId(string $id): string
    {
        if ($id === '' || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $id)) {
            throw new \InvalidArgumentException('Invalid 12Build invitation ID.');
        }
        return $id;
    }
}
