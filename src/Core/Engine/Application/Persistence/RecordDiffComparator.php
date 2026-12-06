<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Persistence;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Context\AiExecutionAttributionContext;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Computes field diffs and semantic equality between database snapshots and incoming payloads.
 *
 * @package App\Core\Engine\Application\Persistence
 */
final readonly class RecordDiffComparator
{
    /**
     * Normalizes and sanitizes the insert payload fields.
     *
     * @param array<string, mixed> $data    Raw insert payload.
     * @param PermissionContext    $context Security context.
     * @return array<string, mixed> Normalized payload.
     */
    public function normalizeInsertPayload(array $data, PermissionContext $context): array
    {
        $aiCreatorId = AiExecutionAttributionContext::currentAiCreatorUserId();
        $data['created_by'] = ($aiCreatorId !== null && $aiCreatorId > 0)
            ? $aiCreatorId
            : $context->getAuditActorUserId();
        $owner = $data['owner'] ?? null;
        $data['owner'] = ($owner === null || $owner === '' || (int) $owner === 0)
            ? $context->actorUserId
            : (int) $owner;

        unset($data['is_favorite'], $data['structures']);

        return $this->normalizeHiddenViews($data);
    }

    /**
     * Normalizes and sanitizes the update payload fields.
     *
     * @param array<string, mixed> $data Raw update payload.
     * @return array<string, mixed> Normalized payload.
     */
    public function normalizeUpdatePayload(array $data): array
    {
        unset(
            $data['id'],
            $data['created_by'],
            $data['created_at'],
            $data['is_favorite'],
            $data['structures']
        );
        $data = $this->normalizeHiddenViews($data);
        if (isset($data['owner'])) {
            $data['owner'] = (int) $data['owner'];
        }

        return $data;
    }

    /**
     * Normalizes comma-separated hidden_views string or null from input array/string.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalizeHiddenViews(array $data): array
    {
        if (!isset($data['hidden_views'])) {
            return $data;
        }

        if (is_array($data['hidden_views'])) {
            $views = array_filter(array_map('trim', $data['hidden_views']));
            $data['hidden_views'] = !empty($views) ? implode(',', $views) : null;
        } elseif ($data['hidden_views'] === '') {
            $data['hidden_views'] = null;
        }

        return $data;
    }

    /**
     * Computes changed fields between snapshot and payload.
     *
     * @param array<string, mixed> $snapshot Existing snapshot.
     * @param array<string, mixed> $data Normalized new data.
     * @return array<string, array{old: mixed, new: mixed}> Field diff.
     */
    public function computeDiff(array $snapshot, array $data): array
    {
        $diff = [];
        foreach ($data as $key => $newValue) {
            $oldValue = $snapshot[$key] ?? null;
            if ($this->isValueChanged($oldValue, $newValue)) {
                $diff[$key] = [
                    'old' => $oldValue,
                    'new' => $newValue,
                ];
            }
        }

        return $diff;
    }

    /**
     * Determines whether two field values represent a genuine semantic change.
     *
     * @param mixed $oldValue Current value from database snapshot.
     * @param mixed $newValue Incoming mutated value after input transformation.
     * @return bool True if the value genuinely changed, false otherwise.
     */
    public function isValueChanged(mixed $oldValue, mixed $newValue): bool
    {
        if ($oldValue === $newValue) {
            return false;
        }

        $isOldEmpty = ($oldValue === null || $oldValue === '');
        $isNewEmpty = ($newValue === null || $newValue === '');
        if ($isOldEmpty && $isNewEmpty) {
            return false;
        }

        return !$this->isSemanticallyEqual($oldValue, $newValue);
    }

    private function isSemanticallyEqual(mixed $oldValue, mixed $newValue): bool
    {
        if (is_numeric($oldValue) && is_numeric($newValue)) {
            return (string) $oldValue === (string) $newValue;
        }
        if (is_bool($oldValue) || is_bool($newValue)) {
            return $this->toBoolean($oldValue) === $this->toBoolean($newValue);
        }

        $oldList = $this->toScalarList($oldValue);

        return $oldList !== null && $oldList === $this->toScalarList($newValue);
    }

    /**
     * Reads a multi-value field as an ordered list of strings, whether it arrives as an array or as the JSON
     * array text stored in the database, so `[5,7]`, `["5","7"]` and `[5, 7]` are the same value.
     *
     * @return list<string>|null Null when the value is not a list of scalars.
     */
    private function toScalarList(mixed $value): ?array
    {
        if (is_string($value) && str_starts_with(ltrim($value), '[')) {
            $value = json_decode($value, true);
        }
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        foreach ($value as $item) {
            if (!is_scalar($item)) {
                return null;
            }
        }

        return array_map(strval(...), $value);
    }

    private function toBoolean(mixed $val): bool
    {
        return is_bool($val) ? $val : in_array($val, [1, '1', 'true'], true);
    }
}
