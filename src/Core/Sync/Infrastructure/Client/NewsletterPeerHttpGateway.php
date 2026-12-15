<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Remote System-Plane HTTP gateway for cross-tier Newsletter synchronization (`/api/v1/{tier}/system/sync/newsletter`)
 * with automatic Central Engine REST fallback (`/api/v1/{tier}/engine/{module}`).
 *
 * Encapsulates JSON response envelope unwrapping, record/list extraction, and party lookup normalization.
 *
 * @package App\Core\Sync\Infrastructure\Client
 */
final readonly class NewsletterPeerHttpGateway
{
    public function __construct(
        private TierRestApiClientInterface $client,
        private string $syncEndpoint,
        private string $engineEndpoint,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function pushConfig(array $payload): array
    {
        $res = $this->client->put($this->syncEndpoint, ['operation' => 'sync_config'] + $payload);

        return $res->isSuccess() ? $this->unwrapData($res->data) : [];
    }

    /** @return array<string, mixed>|null */
    public function fetchById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $res = $this->client->get($this->syncEndpoint, ['id' => $id]);
        if ($res->isSuccess()) {
            $data = $this->unwrapData($res->data);

            return is_array($data['record'] ?? null) ? $data['record'] : null;
        }

        $fallback = $this->client->get($this->engineEndpoint . '/' . $id);
        $data = $fallback->isSuccess() ? $this->unwrapData($fallback->data) : [];
        $record = isset($data['id']) ? $data : ($data['record'] ?? null);

        return is_array($record) ? $record : null;
    }

    /** @return array<string, mixed>|null */
    public function fetchByEventUuid(string $eventUuid): ?array
    {
        $clean = trim($eventUuid);
        if ($clean === '') {
            return null;
        }
        $res = $this->client->get($this->syncEndpoint, ['event_uuid' => $clean]);
        if ($res->isSuccess()) {
            $data = $this->unwrapData($res->data);

            return is_array($data['record'] ?? null) ? $data['record'] : null;
        }

        $fallback = $this->client->get($this->engineEndpoint, ['search' => $clean, 'limit' => 10]);
        $matched = null;
        if ($fallback->isSuccess()) {
            foreach ($this->extractList($fallback->data) as $row) {
                if (trim((string) ($row['event_uuid'] ?? '')) === $clean) {
                    $matched = $row;
                    break;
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
        $res = $this->client->get($this->syncEndpoint, ['email' => $clean]);
        if ($res->isSuccess()) {
            $data = $this->unwrapData($res->data);

            return is_array($data['record'] ?? null) ? $data['record'] : null;
        }

        $fallback = $this->client->get($this->engineEndpoint, ['search' => $clean, 'limit' => 20]);
        $matched = null;
        if ($fallback->isSuccess()) {
            foreach ($this->extractList($fallback->data) as $row) {
                if (strtolower(trim((string) ($row['email'] ?? ''))) === $clean) {
                    $matched = $row;
                    break;
                }
            }
        }

        return $matched;
    }

    /** @return list<array<string, mixed>> */
    public function fetchRecentBatch(int $limit): array
    {
        $res = $this->client->get($this->syncEndpoint, ['limit' => $limit]);
        if ($res->isSuccess()) {
            return $this->extractList($res->data);
        }

        $fallback = $this->client->get($this->engineEndpoint, ['limit' => $limit]);

        return $fallback->isSuccess() ? $this->extractList($fallback->data) : [];
    }

    /** @param array<string, mixed> $payload */
    public function upsertRecord(array $payload, ?int $existingId = null): int
    {
        $res = $this->client->put($this->syncEndpoint, [
            'operation' => 'upsert',
            'record_id' => $existingId,
            'record'    => $payload,
        ]);
        if ($res->isSuccess()) {
            $data = $this->unwrapData($res->data);

            return (int) ($data['record_id'] ?? $data['id'] ?? $existingId ?? 0);
        }

        if ($existingId !== null && $existingId > 0) {
            $putRes = $this->client->put($this->engineEndpoint . '/' . $existingId, $payload);

            return $putRes->isSuccess() ? $existingId : 0;
        }
        $postRes = $this->client->post($this->engineEndpoint, $payload);
        $data = $this->unwrapData($postRes->data);

        return $postRes->isSuccess() ? (int) ($data['id'] ?? $data['record_id'] ?? 0) : 0;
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
        $res = $this->client->get($this->syncEndpoint, ['resolve_party_email' => $clean]);
        $match = $res->isSuccess() ? ($this->unwrapData($res->data)['party_match'] ?? null) : null;
        if (is_array($match)) {
            return $this->normalizePartyMatch($match);
        }

        return $this->fallbackContactSearch($clean);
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
        $res = $this->client->get('/api/v1/crm/engine/contacts', ['search' => $email, 'limit' => 10]);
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
