<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure CRDT LWW-Element-Set merge engine and category-driven status invariant calculator
 * for multi-node, multi-tier Newsletter subscriptions (`Shop[1..N] <-> Panel <-> CRM`).
 *
 * Invariant:
 * - A subscription is `subscribed` if and only if at least 1 confirmed category is active
 *   (`count(categories) >= 1`) and the address is not marked `bounced`.
 * - When timestamps tie during cross-node merging, `unsubscribed` wins (Opt-Out Safety).
 *
 * @package App\Core\Sync\Domain\Service
 */
final readonly class NewsletterCategoryMergeEngine
{
    public const string STATUS_PENDING = 'pending_confirmation';
    public const string STATUS_SUBSCRIBED = 'subscribed';
    public const string STATUS_UNSUBSCRIBED = 'unsubscribed';
    public const string STATUS_BOUNCED = 'bounced';

    public const string DEFAULT_CATEGORY = 'shop_news';
    public const int DEFAULT_CLOCK_SKEW_SECONDS = 300;

    /**
     * Parses raw JSON string or array into normalized per-category state entries.
     *
     * @param mixed $raw JSON string or associative array.
     * @return array<string, array{status: string, updated_at: string, source: string}>
     */
    public function parseCategoryStates(mixed $raw): array
    {
        $decoded = $this->decodeRawStates($raw);
        if (!is_array($decoded)) {
            return [];
        }

        $states = [];
        foreach ($decoded as $catKey => $entry) {
            $cleanKey = $this->sanitizeCategoryKey((string) $catKey);
            if ($cleanKey === '' || !is_array($entry)) {
                continue;
            }
            $status = ((string) ($entry['status'] ?? '')) === self::STATUS_SUBSCRIBED
                ? self::STATUS_SUBSCRIBED
                : self::STATUS_UNSUBSCRIBED;
            $states[$cleanKey] = [
                'status'     => $status,
                'updated_at' => $this->normalizeTimestamp((string) ($entry['updated_at'] ?? '')),
                'source'     => trim((string) ($entry['source'] ?? 'sync')) ?: 'sync',
            ];
        }

        return $states;
    }

    /** @return array<mixed>|null */
    private function decodeRawStates(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    /**
     * Serializes a normalized category state map into JSON.
     *
     * @param array<string, array{status: string, updated_at: string, source: string}> $categoryStates
     */
    public function encodeStates(array $categoryStates): string
    {
        if ($categoryStates === []) {
            return '{}';
        }
        ksort($categoryStates);

        return json_encode($categoryStates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    /**
     * Merges two category state maps using LWW-Element-Set with receive-time clamping on remote
     * timestamps and Opt-Out (`unsubscribed`) priority within the clock-skew tolerance window.
     *
     * @param array<string, array{status: string, updated_at: string, source: string}> $localStates
     * @param array<string, array{status: string, updated_at: string, source: string}> $remoteStates
     * @return array<string, array{status: string, updated_at: string, source: string}>
     */
    public function mergeStates(
        array $localStates,
        array $remoteStates,
        ?string $referenceNow = null,
        int $unsubscribeSkewSeconds = self::DEFAULT_CLOCK_SKEW_SECONDS,
    ): array {
        $receiveNow = $referenceNow !== null
            ? $this->normalizeTimestamp($referenceNow)
            : (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        $skewTolerance = max(0, $unsubscribeSkewSeconds);
        $merged = $localStates;

        foreach ($remoteStates as $catKey => $remoteEntry) {
            $clampedRemote = $this->clampEntryTimestamp($remoteEntry, $receiveNow);
            if (!isset($merged[$catKey])) {
                $merged[$catKey] = $clampedRemote;
                continue;
            }
            $merged[$catKey] = $this->resolveWinningState(
                $merged[$catKey],
                $clampedRemote,
                $receiveNow,
                $skewTolerance
            );
        }

        ksort($merged);

        return $merged;
    }

    /**
     * Extracts active (`subscribed`) category keys from a state map.
     *
     * @param array<string, array{status: string, updated_at: string, source: string}> $categoryStates
     * @return list<string>
     */
    public function extractActiveCategories(array $categoryStates): array
    {
        $active = [];
        foreach ($categoryStates as $catKey => $entry) {
            if ($entry['status'] === self::STATUS_SUBSCRIBED) {
                $active[] = $catKey;
            }
        }

        return $active;
    }

    /**
     * Applies an explicit list of selected categories onto an existing state map.
     *
     * @param array<string, array{status: string, updated_at: string, source: string}> $existingStates
     * @param array<int, string>                                                       $selectedCategories
     * @return array<string, array{status: string, updated_at: string, source: string}>
     */
    public function applyExplicitSelection(
        array $existingStates,
        array $selectedCategories,
        string $timestamp,
        string $source,
        bool $clearRemoved = true
    ): array {
        $normTs = $this->normalizeTimestamp($timestamp);
        $cleanSelected = $this->sanitizeCategoryList($selectedCategories);
        $selectedLookup = array_fill_keys($cleanSelected, true);
        $updated = $existingStates;

        foreach ($cleanSelected as $catKey) {
            $updated[$catKey] = [
                'status'     => self::STATUS_SUBSCRIBED,
                'updated_at' => $normTs,
                'source'     => $source,
            ];
        }

        if ($clearRemoved) {
            foreach ($updated as $catKey => $entry) {
                if (!isset($selectedLookup[$catKey]) && $entry['status'] === self::STATUS_SUBSCRIBED) {
                    $updated[$catKey] = [
                        'status'     => self::STATUS_UNSUBSCRIBED,
                        'updated_at' => $normTs,
                        'source'     => $source,
                    ];
                }
            }
        }

        ksort($updated);

        return $updated;
    }

    /**
     * Marks all known and previously tracked categories as `unsubscribed`.
     *
     * @param array<string, array{status: string, updated_at: string, source: string}> $existingStates
     * @param array<int, string>                                                       $knownCategories
     * @return array<string, array{status: string, updated_at: string, source: string}>
     */
    public function markAllUnsubscribed(
        array $existingStates,
        array $knownCategories,
        string $timestamp,
        string $source
    ): array {
        $normTs = $this->normalizeTimestamp($timestamp);
        $updated = $existingStates;
        $allKeys = array_unique(
            array_merge(array_keys($existingStates), $this->sanitizeCategoryList($knownCategories))
        );

        foreach ($allKeys as $catKey) {
            $updated[$catKey] = [
                'status'     => self::STATUS_UNSUBSCRIBED,
                'updated_at' => $normTs,
                'source'     => $source,
            ];
        }

        ksort($updated);

        return $updated;
    }

    /**
     * Computes canonical subscription status from confirmed categories, state history, and bounce flag.
     *
     * @param list<string>                                                             $activeCategories
     * @param array<string, array{status: string, updated_at: string, source: string}> $categoryStates
     */
    public function resolveOverallStatus(
        array $activeCategories,
        array $categoryStates,
        string $currentStatus = '',
        bool $hasPendingCategories = false
    ): string {
        if ($currentStatus === self::STATUS_BOUNCED || $activeCategories !== []) {
            return $currentStatus === self::STATUS_BOUNCED ? self::STATUS_BOUNCED : self::STATUS_SUBSCRIBED;
        }

        $isUnsubscribed = ($categoryStates !== [] || $currentStatus === self::STATUS_UNSUBSCRIBED)
            && !($hasPendingCategories && $categoryStates === [] && $currentStatus !== self::STATUS_UNSUBSCRIBED);

        return $isUnsubscribed ? self::STATUS_UNSUBSCRIBED : self::STATUS_PENDING;
    }

    /**
     * Sanitizes an arbitrary category list into unique safe dictionary keys.
     *
     * @param array<int, mixed> $categories
     * @return list<string>
     */
    public function sanitizeCategoryList(array $categories): array
    {
        $clean = [];
        foreach ($categories as $cat) {
            if (!is_scalar($cat)) {
                continue;
            }
            $key = $this->sanitizeCategoryKey((string) $cat);
            if ($key !== '' && !in_array($key, $clean, true)) {
                $clean[] = $key;
            }
        }

        return $clean;
    }

    public function sanitizeCategoryKey(string $rawKey): string
    {
        $trimmed = strtolower(trim($rawKey));

        return preg_match('/^[a-z0-9_\-]{1,64}$/', $trimmed) === 1 ? $trimmed : '';
    }

    /**
     * @param array{status: string, updated_at: string, source: string} $entry
     * @return array{status: string, updated_at: string, source: string}
     */
    private function clampEntryTimestamp(array $entry, string $receiveNow): array
    {
        $norm = $this->normalizeTimestamp($entry['updated_at']);
        $entry['updated_at'] = strcmp($norm, $receiveNow) > 0 ? $receiveNow : $norm;

        return $entry;
    }

    /**
     * @param array{status: string, updated_at: string, source: string} $local
     * @param array{status: string, updated_at: string, source: string} $remote
     * @return array{status: string, updated_at: string, source: string}
     */
    private function resolveWinningState(
        array $local,
        array $remote,
        string $receiveNow,
        int $skewTolerance,
    ): array {
        $normLocal = $this->clampEntryTimestamp($local, $receiveNow);
        $localEpoch = $this->toMicroEpochSeconds($normLocal['updated_at']);
        $remoteEpoch = $this->toMicroEpochSeconds($remote['updated_at']);
        $withinSkew = abs($remoteEpoch - $localEpoch) <= (float) $skewTolerance;

        if ($withinSkew && $normLocal['status'] !== $remote['status']) {
            $winner = $remote['status'] === self::STATUS_UNSUBSCRIBED ? $remote : $normLocal;
            $winner['updated_at'] = strcmp($remote['updated_at'], $normLocal['updated_at']) > 0
                ? $remote['updated_at']
                : $normLocal['updated_at'];

            return $winner;
        }

        return strcmp($remote['updated_at'], $normLocal['updated_at']) > 0 ? $remote : $normLocal;
    }

    private function toMicroEpochSeconds(string $normalizedTimestamp): float
    {
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $normalizedTimestamp, new \DateTimeZone('UTC'));

        return $dt instanceof \DateTimeImmutable ? (float) $dt->format('U.u') : 0.0;
    }

    private function normalizeTimestamp(string $raw): string
    {
        $trimmed = trim(str_replace('T', ' ', $raw));
        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?/', $trimmed, $m) === 1) {
            $micro = isset($m[2]) ? str_pad($m[2], 6, '0', STR_PAD_RIGHT) : '000000';
            return $m[1] . '.' . $micro;
        }

        return '1970-01-01 00:00:00.000000';
    }
}
