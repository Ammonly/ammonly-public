<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Client\TierApiResponse as PlaneApiResponse;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Sync\Infrastructure\Client\Dto\TierApiResponse;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Remote System-Plane HTTP gateway for cross-tier Newsletter synchronization (`/api/v1/system/sync/newsletter`)
 * with signed Panel Ed25519/Tier transport (`TierApiClientInterface`) and legacy 404-only fallback.
 *
 * Encapsulates JSON response envelope unwrapping, record/list extraction, error propagation, and party normalization.
 *
 * @package App\Core\Sync\Infrastructure\Client
 */
final class NewsletterPeerHttpGateway
{
    public const string CANONICAL_SYNC_ENDPOINT = '/api/v1/system/sync/newsletter';
    public const string SYSTEM_PLANE_SYNC_PATH = '/sync/newsletter';

    private ?string $lastError = null;

    public function __construct(
        private readonly TierRestApiClientInterface|TierApiClientInterface $client,
        private readonly string $syncEndpoint = self::CANONICAL_SYNC_ENDPOINT,
        private readonly string $engineEndpoint = '',
        private readonly ?AppTier $targetTier = null,
    ) {
    }

    public function consumeLastError(): ?string
    {
        $err = $this->lastError;
        $this->lastError = null;

        return $err;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function pushConfig(array $payload): array
    {
        $res = $this->callSystemPut(['operation' => 'sync_config'] + $payload);

        return $res['ok'] ? $this->unwrapData($res['data']) : [];
    }

    /** @return array<string, mixed>|null */
    public function fetchById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $res = $this->callSystemGet(['id' => $id]);
        if ($res['ok']) {
            $data = $this->unwrapData($res['data']);

            return is_array($data['record'] ?? null) ? $data['record'] : null;
        }

        $record = null;
        if ($this->canUseLegacyEngineFallback($res['status'])) {
            $fallback = $this->legacyRestClient()->get($this->engineEndpoint . '/' . $id);
            $data = $fallback->isSuccess() ? $this->unwrapData($fallback->data) : [];
            $candidate = isset($data['id']) ? $data : ($data['record'] ?? null);
            $record = is_array($candidate) ? $candidate : null;
        }

        return $record;
    }

    /** @return array<string, mixed>|null */
    public function fetchByEventUuid(string $eventUuid): ?array
    {
        $clean = trim($eventUuid);
        if ($clean === '') {
            return null;
        }
        $res = $this->callSystemGet(['event_uuid' => $clean]);
        if ($res['ok']) {
            $data = $this->unwrapData($res['data']);

            return is_array($data['record'] ?? null) ? $data['record'] : null;
        }

        $matched = null;
        if ($this->canUseLegacyEngineFallback($res['status'])) {
            $fallback = $this->legacyRestClient()->get($this->engineEndpoint, ['search' => $clean, 'limit' => 10]);
            if ($fallback->isSuccess()) {
                foreach ($this->extractList($fallback->data) as $row) {
                    if (trim((string) ($row['event_uuid'] ?? '')) === $clean) {
                        $matched = $row;
                        break;
                    }
                }
            }
        }

        return $matched;
    }

    /** @return array<string, mixed>|null */
    public function fetchByEmail(string $email): ?array
    {
        $clean = strtolower(trim($email));
        if ($clean === '') {
            return null;
        }
        $res = $this->callSystemGet(['email' => $clean]);
        if ($res['ok']) {
            $data = $this->unwrapData($res['data']);

            return is_array($data['record'] ?? null) ? $data['record'] : null;
        }

        $matched = null;
        if ($this->canUseLegacyEngineFallback($res['status'])) {
            $fallback = $this->legacyRestClient()->get($this->engineEndpoint, ['search' => $clean, 'limit' => 20]);
            if ($fallback->isSuccess()) {
                foreach ($this->extractList($fallback->data) as $row) {
                    if (strtolower(trim((string) ($row['email'] ?? ''))) === $clean) {
                        $matched = $row;
                        break;
                    }
                }
            }
        }

        return $matched;
    }

    /** @return list<array<string, mixed>> */
    public function fetchRecentBatch(int $limit): array
    {
        $res = $this->callSystemGet(['limit' => $limit]);
        if ($res['ok']) {
            return $this->extractList($res['data']);
        }
        if (!$this->canUseLegacyEngineFallback($res['status'])) {
            return [];
        }

        $fallback = $this->legacyRestClient()->get($this->engineEndpoint, ['limit' => $limit]);

        return $fallback->isSuccess() ? $this->extractList($fallback->data) : [];
    }

    /** @param array<string, mixed> $payload */
    public function upsertRecord(array $payload, ?int $existingId = null): int
    {
        $res = $this->callSystemPut([
            'operation' => 'upsert',
            'record_id' => $existingId,
            'record'    => $payload,
        ]);
        if ($res['ok']) {
            $data = $this->unwrapData($res['data']);

            return (int) ($data['record_id'] ?? $data['id'] ?? $existingId ?? 0);
        }
        if (!$this->canUseLegacyEngineFallback($res['status'])) {
            return 0;
        }

        $rest = $this->legacyRestClient();
        $resultId = 0;
        if ($existingId !== null && $existingId > 0) {
            $resultId = $rest->put($this->engineEndpoint . '/' . $existingId, $payload)->isSuccess() ? $existingId : 0;
        } else {
            $postRes = $rest->post($this->engineEndpoint, $payload);
            $data = $this->unwrapData($postRes->data);
            $resultId = $postRes->isSuccess() ? (int) ($data['id'] ?? $data['record_id'] ?? 0) : 0;
        }

        return $resultId;
    }

    /**
     * @return array{
     *     contact_id: ?int,
     *     company_id: ?int,
     *     partner_id: ?int,
     *     related_party_ref: ?string,
     *     first_name: string,
     *     last_name: string
     * }|null
     */
    public function resolveCrmPartyByEmail(string $email): ?array
    {
        $clean = strtolower(trim($email));
        if ($clean === '') {
            return null;
        }
        $res = $this->callSystemGet(['resolve_party_email' => $clean]);
        $match = $res['ok'] ? ($this->unwrapData($res['data'])['party_match'] ?? null) : null;
        if (is_array($match)) {
            return $this->normalizePartyMatch($match);
        }

        return $this->canUseLegacyEngineFallback($res['status'])
            ? $this->fallbackContactSearch($clean)
            : null;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{ok: bool, status: int, data: array<string, mixed>}
     */
    private function callSystemGet(array $query): array
    {
        if ($this->client instanceof TierApiClientInterface && $this->targetTier !== null) {
            return $this->normalizePlaneResponse(
                $this->client->get($this->targetTier, self::SYSTEM_PLANE_SYNC_PATH, $query, ApiPlane::System)
            );
        }

        return $this->normalizeRestResponse($this->legacyRestClient()->get($this->syncEndpoint, $query));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status: int, data: array<string, mixed>}
     */
    private function callSystemPut(array $payload): array
    {
        if ($this->client instanceof TierApiClientInterface && $this->targetTier !== null) {
            return $this->normalizePlaneResponse(
                $this->client->put($this->targetTier, self::SYSTEM_PLANE_SYNC_PATH, $payload, ApiPlane::System)
            );
        }

        return $this->normalizeRestResponse($this->legacyRestClient()->put($this->syncEndpoint, $payload));
    }

    /** @return array{ok: bool, status: int, data: array<string, mixed>} */
    private function normalizePlaneResponse(PlaneApiResponse $res): array
    {
        if (!$res->isSuccessful()) {
            $detail = trim((string) ($res->error ?? $res->data['error'] ?? $res->data['error_code'] ?? ''));
            $this->lastError = sprintf('HTTP %d%s', $res->statusCode, $detail !== '' ? ': ' . $detail : '');
        }

        return ['ok' => $res->isSuccessful(), 'status' => $res->statusCode, 'data' => $res->data];
    }

    /** @return array{ok: bool, status: int, data: array<string, mixed>} */
    private function normalizeRestResponse(TierApiResponse $res): array
    {
        if (!$res->isSuccess()) {
            $detail = trim((string) (
                $res->data['error_code'] ?? $res->data['error'] ?? $res->data['message'] ?? ''
            ));
            $this->lastError = sprintf('HTTP %d%s', $res->statusCode, $detail !== '' ? ': ' . $detail : '');
        }

        return ['ok' => $res->isSuccess(), 'status' => $res->statusCode, 'data' => $res->data];
    }

    private function canUseLegacyEngineFallback(int $status): bool
    {
        return $status === 404
            && $this->engineEndpoint !== ''
            && $this->client instanceof TierRestApiClientInterface;
    }

    private function legacyRestClient(): TierRestApiClientInterface
    {
        if (!$this->client instanceof TierRestApiClientInterface) {
            throw new \LogicException('Legacy REST client required when targetTier is not configured.');
        }

        return $this->client;
    }

    /**
     * @param array<string, mixed> $match
     * @return array{
     *     contact_id: ?int,
     *     company_id: ?int,
     *     partner_id: ?int,
     *     related_party_ref: ?string,
     *     first_name: string,
     *     last_name: string
     * }
     */
    private function normalizePartyMatch(array $match): array
    {
        return [
            'contact_id'        => !empty($match['contact_id']) ? (int) $match['contact_id'] : null,
            'company_id'        => !empty($match['company_id']) ? (int) $match['company_id'] : null,
            'partner_id'        => !empty($match['partner_id']) ? (int) $match['partner_id'] : null,
            'related_party_ref' => !empty($match['related_party_ref']) ? (string) $match['related_party_ref'] : null,
            'first_name'        => trim((string) ($match['first_name'] ?? '')),
            'last_name'         => trim((string) ($match['last_name'] ?? '')),
        ];
    }

    /**
     * @return array{
     *     contact_id: ?int,
     *     company_id: ?int,
     *     partner_id: ?int,
     *     related_party_ref: ?string,
     *     first_name: string,
     *     last_name: string
     * }|null
     */
    private function fallbackContactSearch(string $email): ?array
    {
        $res = $this->legacyRestClient()->get('/api/v1/workspace/engine/contacts', ['search' => $email, 'limit' => 10]);
        if (!$res->isSuccess()) {
            return null;
        }
        foreach ($this->extractList($res->data) as $row) {
            if (strtolower(trim((string) ($row['email'] ?? ''))) !== $email) {
                continue;
            }
            $cid = (int) ($row['id'] ?? 0);
            $compId = !empty($row['company_id']) ? (int) $row['company_id'] : null;
            $partId = !empty($row['partner_id']) ? (int) $row['partner_id'] : null;
            $ref = null;
            if ($compId !== null) {
                $ref = 'companies:' . $compId;
            } elseif ($partId !== null) {
                $ref = 'partners:' . $partId;
            }

            return [
                'contact_id'        => $cid > 0 ? $cid : null,
                'company_id'        => $compId,
                'partner_id'        => $partId,
                'related_party_ref' => $ref,
                'first_name'        => trim((string) ($row['first_name'] ?? '')),
                'last_name'         => trim((string) ($row['last_name'] ?? '')),
            ];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function unwrapData(array $raw): array
    {
        return is_array($raw['data'] ?? null) ? $raw['data'] : $raw;
    }

    /**
     * @param array<string, mixed> $raw
     * @return list<array<string, mixed>>
     */
    private function extractList(array $raw): array
    {
        $unwrapped = $this->unwrapData($raw);
        $candidates = $unwrapped['items'] ?? $unwrapped['records'] ?? $unwrapped;
        if (!is_array($candidates)) {
            return [];
        }

        return array_values(array_filter($candidates, 'is_array'));
    }
}
