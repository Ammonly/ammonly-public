<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use Exception;

/**
 * Enriches audit timeline events with human-readable user and profile display labels.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlAuditTimelineEnricher
{
    /**
     * SqlAuditTimelineEnricher constructor.
     *
     * @param PDO $pdo Database handle.
     */
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Enriches audit events with human-readable user and profile display labels.
     *
     * @param list<array<string, mixed>> $events
     * @param string $pfx Table prefix.
     * @return list<array<string, mixed>>
     */
    public function enrich(array $events, string $pfx): array
    {
        if ($events === []) {
            return [];
        }

        $userIds = [];
        $profileIds = [];

        foreach ($events as $evt) {
            $payload = is_array($evt['payload'] ?? null) ? $evt['payload'] : [];
            $this->collectPayloadIds($payload, $userIds, $profileIds);

            if (isset($evt['actor_id']) && is_numeric($evt['actor_id'])) {
                $userIds[(int) $evt['actor_id']] = true;
            }

            $this->collectChangeIds($evt['changes'] ?? [], $userIds, $profileIds);
        }

        $userMap = $this->loadUserDisplayNames(array_keys($userIds), $pfx);
        $profileMap = $this->loadProfileDisplayNames(array_keys($profileIds), $pfx);

        foreach ($events as &$evt) {
            if (is_array($evt['payload'] ?? null)) {
                $this->applyEnrichmentToPayload($evt['payload'], $userMap, $profileMap);
            }
            if (is_array($evt['changes'] ?? null)) {
                $this->applyEnrichmentToChanges($evt['changes'], $userMap, $profileMap);
            }
        }
        unset($evt);

        return $events;
    }

    /**
     * Collects referenced IDs from event payload.
     *
     * @param array<string, mixed> $payload
     * @param array<int, bool>     $userIds
     * @param array<int, bool>     $profileIds
     */
    private function collectPayloadIds(array $payload, array &$userIds, array &$profileIds): void
    {
        foreach (['created_by', 'owner'] as $k) {
            if (isset($payload[$k]) && is_numeric($payload[$k])) {
                $userIds[(int) $payload[$k]] = true;
            }
        }
        $this->collectCoOwnerIds($payload, $userIds);
        if (isset($payload['profile_id']) && is_numeric($payload['profile_id'])) {
            $profileIds[(int) $payload['profile_id']] = true;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, bool>     $userIds
     */
    private function collectCoOwnerIds(array $payload, array &$userIds): void
    {
        if (!isset($payload['co_owners'])) {
            return;
        }
        $co = is_string($payload['co_owners'])
            ? json_decode($payload['co_owners'], true)
            : $payload['co_owners'];
        if (is_array($co)) {
            foreach ($co as $uid) {
                if (is_numeric($uid)) {
                    $userIds[(int) $uid] = true;
                }
            }
        }
    }

    /**
     * Collects referenced IDs from event changes list.
     *
     * @param list<array<string, mixed>> $changes
     * @param array<int, bool>           $userIds
     * @param array<int, bool>           $profileIds
     */
    private function collectChangeIds(array $changes, array &$userIds, array &$profileIds): void
    {
        foreach ($changes as $ch) {
            $fk = (string) ($ch['field_key'] ?? '');
            if (in_array($fk, ['created_by', 'owner', 'actor_id'], true)) {
                $this->addNumericIdIfPresent($userIds, $ch['old_value'] ?? null);
                $this->addNumericIdIfPresent($userIds, $ch['new_value'] ?? null);
            }
            if ($fk === 'profile_id') {
                $this->addNumericIdIfPresent($profileIds, $ch['old_value'] ?? null);
                $this->addNumericIdIfPresent($profileIds, $ch['new_value'] ?? null);
            }
        }
    }

    /**
     * @param array<int, bool> $idMap
     */
    private function addNumericIdIfPresent(array &$idMap, mixed $val): void
    {
        if (is_numeric($val)) {
            $idMap[(int) $val] = true;
        }
    }

    /**
     * Loads user display names for the specified user IDs.
     *
     * @param list<int> $ids
     * @param string    $pfx
     * @return array<int, string>
     */
    private function loadUserDisplayNames(array $ids, string $pfx): array
    {
        if ($ids === []) {
            return [];
        }

        $map = [];
        try {
            $map = $this->queryUserDisplayNames($ids, $pfx);
        } catch (Exception $e) {
            error_log('Failed to load user display names for timeline: ' . $e->getMessage());
        }

        return $map;
    }

    /**
     * @param list<int> $ids
     * @param string    $pfx
     * @return array<int, string>
     */
    private function queryUserDisplayNames(array $ids, string $pfx): array
    {
        try {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $sql = "SELECT `id`, `username`, `first_name`, `last_name` FROM `{$pfx}mod_users_records`"
                . " WHERE `id` IN ({$in})";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($ids);
            $map = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $first = trim((string) ($row['first_name'] ?? ''));
                $last = trim((string) ($row['last_name'] ?? ''));
                $full = trim($first . ' ' . $last);
                $map[(int) $row['id']] = $full !== '' ? $full : (string) ($row['username'] ?? $row['id']);
            }
            return $map;
        } catch (Exception) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $sql = "SELECT `id`, `username` FROM `{$pfx}mod_users_records` WHERE `id` IN ({$in})";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($ids);
            $map = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $map[(int) $row['id']] = (string) ($row['username'] ?? $row['id']);
            }
            return $map;
        }
    }

    /**
     * Loads profile names for the specified profile IDs.
     *
     * @param list<int> $ids
     * @param string    $pfx
     * @return array<int, string>
     */
    private function loadProfileDisplayNames(array $ids, string $pfx): array
    {
        if ($ids === []) {
            return [];
        }

        try {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $sql = "SELECT `id`, `name` FROM `{$pfx}mod_profiles_records` WHERE `id` IN ({$in})";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($ids);
            $map = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $map[(int) $row['id']] = (string) ($row['name'] ?? $row['id']);
            }
            return $map;
        } catch (Exception $e) {
            error_log('Failed to load profile display names for timeline: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Applies resolved names to a payload array.
     *
     * @param array<string, mixed> $payload
     * @param array<int, string>   $userMap
     * @param array<int, string>   $profileMap
     */
    private function applyEnrichmentToPayload(array &$payload, array $userMap, array $profileMap): void
    {
        foreach (['created_by', 'owner'] as $k) {
            if (isset($payload[$k]) && isset($userMap[(int) $payload[$k]])) {
                $payload[$k] = $userMap[(int) $payload[$k]];
            }
        }
        $this->enrichCoOwnersInPayload($payload, $userMap);
        if (isset($payload['profile_id']) && isset($profileMap[(int) $payload['profile_id']])) {
            $payload['profile_id'] = $profileMap[(int) $payload['profile_id']];
        }
        foreach (['special_access', 'record_status'] as $saKey) {
            if (isset($payload[$saKey])) {
                $payload[$saKey] = $this->formatStatusLabel($payload[$saKey]);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string>   $userMap
     */
    private function enrichCoOwnersInPayload(array &$payload, array $userMap): void
    {
        if (!isset($payload['co_owners'])) {
            return;
        }
        $co = is_string($payload['co_owners'])
            ? json_decode($payload['co_owners'], true)
            : $payload['co_owners'];
        if (is_array($co)) {
            $names = [];
            foreach ($co as $uid) {
                $names[] = $userMap[(int) $uid] ?? (string) $uid;
            }
            $payload['co_owners'] = implode(', ', $names);
        }
    }

    /**
     * Applies resolved names to changes array.
     *
     * @param list<array<string, mixed>> $changes
     * @param array<int, string>         $userMap
     * @param array<int, string>         $profileMap
     */
    private function applyEnrichmentToChanges(array &$changes, array $userMap, array $profileMap): void
    {
        foreach ($changes as &$ch) {
            $fk = (string) ($ch['field_key'] ?? '');
            if (in_array($fk, ['created_by', 'owner'], true)) {
                $this->replaceMappedValues($ch, $userMap);
            } elseif ($fk === 'profile_id') {
                $this->replaceMappedValues($ch, $profileMap);
            } elseif (in_array($fk, ['special_access', 'record_status'], true)) {
                $this->replaceStatusLabels($ch);
            }
        }
        unset($ch);
    }

    /**
     * @param array<string, mixed> $ch
     * @param array<int, string>   $map
     */
    private function replaceMappedValues(array &$ch, array $map): void
    {
        if (isset($ch['old_value']) && isset($map[(int) $ch['old_value']])) {
            $ch['old_value'] = $map[(int) $ch['old_value']];
        }
        if (isset($ch['new_value']) && isset($map[(int) $ch['new_value']])) {
            $ch['new_value'] = $map[(int) $ch['new_value']];
        }
    }

    /**
     * @param array<string, mixed> $ch
     */
    private function replaceStatusLabels(array &$ch): void
    {
        if (isset($ch['old_value'])) {
            $ch['old_value'] = $this->formatStatusLabel($ch['old_value']);
        }
        if (isset($ch['new_value'])) {
            $ch['new_value'] = $this->formatStatusLabel($ch['new_value']);
        }
    }

    private function formatStatusLabel(mixed $value): string
    {
        return match ((string) $value) {
            '0' => 'Hidden',
            '1' => 'Visible',
            '2' => 'Archived',
            '3' => 'Deleted',
            default => (string) $value,
        };
    }
}
