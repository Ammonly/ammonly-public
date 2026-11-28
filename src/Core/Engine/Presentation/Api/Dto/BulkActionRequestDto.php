<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Utils\JsonArrayHelper;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\RulesProviderInterface;

/**
 * Validated request DTO for `POST /api/v1/engine/{module}/bulk-action`.
 *
 * @package App\Core\Engine\Presentation\Api\Dto
 */
final readonly class BulkActionRequestDto implements RulesProviderInterface
{
    public const array ALLOWED_ACTIONS = [
        'bulk_edit',
        'bulk_archive',
        'bulk_restore',
        'bulk_delete',
    ];

    /**
     * @param list<mixed>          $recordIds
     * @param list<mixed>          $ids
     * @param array<string, mixed> $updates
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $values
     */
    public function __construct(
        #[Trim]
        public string $action = '',
        #[Data('action_type')]
        #[Trim]
        public string $actionType = '',
        #[Data('record_ids')]
        public array $recordIds = [],
        public array $ids = [],
        public array $updates = [],
        public array $fields = [],
        public array $values = [],
    ) {
    }

    /**
     * @return array<string, list<object>>
     */
    public function getRules(): array
    {
        return [
            'action' => [
                new Callback(function (): Result {
                    $resolved = $this->resolveActionType();
                    if ($resolved === '' || !in_array($resolved, self::ALLOWED_ACTIONS, true)) {
                        return (new Result())->addError('Invalid or unsupported bulk action type.');
                    }

                    return new Result();
                }),
            ],
        ];
    }

    public function resolveActionType(): string
    {
        return $this->action !== '' ? $this->action : $this->actionType;
    }

    /**
     * Returns deduplicated positive integer record IDs preserving submission order.
     *
     * @return list<int>
     */
    public function resolvePositiveRecordIds(): array
    {
        $raw = $this->recordIds !== [] ? $this->recordIds : $this->ids;
        $ints = JsonArrayHelper::toIntList($raw);

        return array_values(array_unique(array_filter($ints, static fn(int $id): bool => $id > 0)));
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveUpdates(): array
    {
        if ($this->updates !== []) {
            return $this->updates;
        }

        return $this->fields !== [] ? $this->fields : $this->values;
    }
}
