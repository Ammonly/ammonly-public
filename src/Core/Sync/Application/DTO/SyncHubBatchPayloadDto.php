<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated batched request payload (`events`) for `POST /api/v1/system/sync/inbox`.
 */
final readonly class SyncHubBatchPayloadDto
{
    public const string BATCH_KEY_PREFIX = 'sync-batch-';
    public const int MAX_BATCH_EVENTS = 100;

    /**
     * @param list<array<string, mixed>> $events
     */
    public function __construct(
        #[Required(message: 'events array is required for batched inbox sync.')]
        #[Count(
            min: 1,
            max: self::MAX_BATCH_EVENTS,
            lessThanMinMessage: 'events must contain at least 1 sync event.',
            greaterThanMaxMessage: 'events exceeds maximum batch size of 100.'
        )]
        public array $events = [],
    ) {}

    /**
     * @param list<string> $eventUuids
     */
    public static function computeBatchIdempotencyKey(array $eventUuids): string
    {
        $normalized = array_map(static fn(string $u): string => strtolower(trim($u)), $eventUuids);

        return self::BATCH_KEY_PREFIX . substr(hash('sha256', implode(',', $normalized)), 0, 32);
    }

    /**
     * Validates each event entry and returns normalized `SyncHubPayloadDto` instances, or `null` on invalid entry.
     *
     * @return list<SyncHubPayloadDto>|null
     */
    public function validatedEventDtos(): ?array
    {
        if ($this->events === [] || count($this->events) > self::MAX_BATCH_EVENTS) {
            return null;
        }
        $out = [];
        foreach ($this->events as $raw) {
            $dto = is_array($raw) ? self::tryHydrateSingleEvent($raw) : null;
            if ($dto === null) {
                return null;
            }
            $out[] = $dto;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $raw
     */
    private static function tryHydrateSingleEvent(array $raw): ?SyncHubPayloadDto
    {
        $uuid = trim((string) ($raw['event_uuid'] ?? ''));
        $module = trim((string) ($raw['module_name'] ?? ''));
        $sourceTierId = (int) ($raw['source_tier_id'] ?? 1);
        $sourceRecordId = (int) ($raw['source_record_id'] ?? 0);
        $targetRecordId = isset($raw['target_record_id']) && $raw['target_record_id'] !== ''
            ? (int) $raw['target_record_id']
            : null;
        $operation = strtolower(trim((string) ($raw['operation'] ?? 'create')));
        $conflict = trim((string) ($raw['conflict_resolution'] ?? 'workspace_wins'));
        $resolvedConflict = $conflict !== '' ? $conflict : 'workspace_wins';
        $payload = $raw['payload'] ?? [];

        $valid = SyncHubPayloadDto::isValidUuid($uuid)
            && preg_match(SyncHubPayloadDto::MODULE_PATTERN, $module) === 1
            && $sourceTierId >= 1
            && $sourceRecordId >= 0
            && ($targetRecordId === null || $targetRecordId >= 1)
            && in_array($operation, SyncHubPayloadDto::ALLOWED_OPERATIONS, true)
            && in_array($resolvedConflict, SyncHubPayloadDto::ALLOWED_CONFLICT_POLICIES, true)
            && is_array($payload)
            && count($payload) <= 250;
        if (!$valid) {
            return null;
        }

        return new SyncHubPayloadDto(
            eventUuid: $uuid,
            moduleName: $module,
            sourceTierId: $sourceTierId,
            sourceRecordId: $sourceRecordId,
            targetRecordId: $targetRecordId,
            operation: $operation,
            payload: $payload,
            conflictResolution: $resolvedConflict,
        );
    }
}
