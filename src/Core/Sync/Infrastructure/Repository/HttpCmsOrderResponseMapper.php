<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;

/**
 * Unwraps REST API envelopes, correlates remote Shop <-> CRM order pairs, and matches
 * remote CRM currency records for HttpCmsOrderSyncRepository.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class HttpCmsOrderResponseMapper
{
    /**
     * @param list<array<string, mixed>> $shopRows
     * @param list<array<string, mixed>> $crmRows
     * @return list<array<string, mixed>>
     */
    public function correlateRemoteOrderPairs(array $shopRows, array $crmRows): array
    {
        $crmById = [];
        $crmByNumber = [];
        foreach ($crmRows as $crm) {
            $cid = (int) ($crm['id'] ?? 0);
            $num = trim((string) ($crm['order_number'] ?? ''));
            if ($cid > 0) {
                $crmById[$cid] = $crm;
            }
            if ($num !== '') {
                $crmByNumber[$num] = $crm;
            }
        }

        $pairs = [];
        foreach ($shopRows as $shop) {
            $sid = (int) ($shop['id'] ?? 0);
            $mappedId = (int) ($shop['mapped_workspace_id'] ?? 0);
            $num = trim((string) ($shop['order_number'] ?? ''));
            $matched = $mappedId > 0 ? ($crmById[$mappedId] ?? null) : ($crmByNumber[$num] ?? null);
            if ($sid > 0 && $matched !== null) {
                $pairs[] = [
                    'crm_id'         => (int) ($matched['id'] ?? 0),
                    'order_number'   => (string) ($matched['order_number'] ?? $num),
                    'order_status'   => (string) ($matched['order_status'] ?? ''),
                    'special_access' => (int) ($matched['special_access'] ?? 1),
                    'shop_id'        => $sid,
                    'shop_status'    => (string) ($shop['status'] ?? ''),
                    'is_mapped'      => $mappedId > 0 && $mappedId === (int) ($matched['id'] ?? 0),
                ];
            }
        }

        return $pairs;
    }

    /**
     * @param array<string, mixed>                 $query
     * @param callable(array<string, mixed>): bool $matcher
     */
    public function findExactRemoteRecordId(
        TierRestApiClientInterface $client,
        string $endpoint,
        array $query,
        callable $matcher
    ): ?int {
        $res = $client->get($endpoint, $query);
        if (!$res->isSuccess()) {
            return null;
        }
        foreach ($this->unwrapRecordList($res->data) as $row) {
            $id = isset($row['id']) ? (int) $row['id'] : 0;
            if ($id > 0 && $matcher($row)) {
                return $id;
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $rows */
    public function findCurrencyIdByCode(array $rows, string $normalizedCode): ?int
    {
        foreach ($rows as $row) {
            if ((int) ($row['special_access'] ?? 1) !== 1) {
                continue;
            }
            $rowCode = strtoupper(trim((string) ($row['code'] ?? ($row['currency_code'] ?? ''))));
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0 && $rowCode === $normalizedCode) {
                return $id;
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $rows */
    public function findBaseCurrencyId(array $rows): ?int
    {
        foreach ($rows as $row) {
            if ((int) ($row['special_access'] ?? 1) !== 1) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0 && (int) ($row['is_base'] ?? 0) === 1) {
                return $id;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    public function extractRecordId(array $data): ?int
    {
        $unwrapped = $this->unwrapRecord($data);
        $id = isset($unwrapped['id']) ? (int) $unwrapped['id'] : 0;

        return $id > 0 ? $id : null;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function unwrapRecord(array $data): ?array
    {
        if (isset($data['data']) && is_array($data['data'])) {
            return $data['data'];
        }

        return $data !== [] ? $data : null;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    public function unwrapRecordList(array $data): array
    {
        $items = $data['data']['items'] ?? ($data['data'] ?? ($data['items'] ?? []));
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }

        return $out;
    }
}
