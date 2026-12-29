<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for programmatic record synchronization requests.
 *
 * Fully integrated with Yii3 Hydrator and Validator pipeline.
 *
 * @package App\Core\Sync\Presentation\Api\Dto
 */
final readonly class SyncRecordRequestDto
{
    public const string IDENTIFIER_PATTERN = '/^[a-z0-9_]{1,64}$/';

    /**
     * @param array<string, mixed>|null $snapshot Optional serialized row snapshot for standalone peer replication.
     */
    public function __construct(
        #[Required(message: 'Source tier is required.')]
        #[Regex(self::IDENTIFIER_PATTERN, message: 'Source tier contains invalid characters.')]
        #[Callback([self::class, 'validateSourceTier'])]
        public string $sourceTier = 'workspace',
        #[Required(message: 'Module name is required.')]
        #[Length(min: 2, max: 64)]
        #[Regex(
            self::IDENTIFIER_PATTERN,
            message: 'Module name may only contain lowercase letters, digits, and underscores.'
        )]
        public string $module = 'tickets',
        #[Required(message: 'Record ID is required.')]
        #[Integer(min: 1, lessThanMinMessage: 'Record ID must be a positive integer.')]
        public int $recordId = 0,
        #[Integer(min: 1, skipOnEmpty: true)]
        public ?int $profileId = null,
        #[Regex(self::IDENTIFIER_PATTERN, message: 'Operation contains invalid characters.')]
        #[In(values: ['create', 'update', 'delete'], message: 'Operation must be create, update, or delete.')]
        public string $operation = 'update',
        public ?array $snapshot = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            sourceTier: (string) ($data['source_tier'] ?? ($data['sourceTier'] ?? 'workspace')),
            module: (string) ($data['module'] ?? 'tickets'),
            recordId: (int) ($data['record_id'] ?? ($data['recordId'] ?? 0)),
            profileId: isset($data['profile_id']) ? (int) $data['profile_id'] : null,
            operation: (string) ($data['operation'] ?? 'update'),
            snapshot: is_array($data['snapshot'] ?? null) ? $data['snapshot'] : null,
        );
    }

    public static function validateSourceTier(mixed $value): Result
    {
        $result = new Result();
        $allowed = TierRegistry::names();
        if (!is_string($value) || !in_array(trim($value), $allowed, true)) {
            $result->addError('Source tier must be one of: ' . implode(', ', $allowed) . '.');
        }

        return $result;
    }
}
