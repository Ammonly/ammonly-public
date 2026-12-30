<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated System-Plane DTO for `PUT /api/v1/system/sync/commerce`.
 *
 * Supports cross-host Panel S2S replication of `orders`, `inquiries`, `carts`, and `catalog` SKU/party lookups.
 */
final class CommerceSystemSyncDto
{
    public const array ALLOWED_ENTITIES = ['orders', 'inquiries', 'carts', 'catalog'];
    public const array ALLOWED_OPERATIONS = [
        'upsert',
        'delete',
        'resolve_party',
        'resolve_skus',
        'promote_abandoned',
    ];

    #[Required]
    #[In(self::ALLOWED_ENTITIES)]
    public string $entity = 'orders';

    #[Required]
    #[In(self::ALLOWED_OPERATIONS)]
    public string $operation = 'upsert';

    public ?int $recordId = null;

    /** @var array<string, mixed> */
    public array $record = [];

    /** @var list<array<string, mixed>> */
    public array $items = [];

    /** @var list<array<string, mixed>> */
    public array $messages = [];

    /**
     * @param array<string, mixed>       $record
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $messages
     */
    public function __construct(
        string $entity = 'orders',
        string $operation = 'upsert',
        ?int $recordId = null,
        array $record = [],
        array $items = [],
        array $messages = [],
    ) {
        $this->entity = strtolower(trim($entity));
        $this->operation = strtolower(trim($operation));
        $this->recordId = $recordId !== null && $recordId > 0 ? $recordId : null;
        $this->record = $record;
        $this->items = array_values(array_filter($items, 'is_array'));
        $this->messages = array_values(array_filter($messages, 'is_array'));
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'entity' => $this->entity = is_scalar($value) ? strtolower(trim((string) $value)) : '',
            'operation' => $this->operation = is_scalar($value) ? strtolower(trim((string) $value)) : '',
            'record_id', 'recordId' => $this->recordId = is_numeric($value) && (int) $value > 0 ? (int) $value : null,
            'record' => $this->record = is_array($value) ? $value : [],
            'items' => $this->items = is_array($value) ? array_values(array_filter($value, 'is_array')) : [],
            'messages' => $this->messages = is_array($value) ? array_values(array_filter($value, 'is_array')) : [],
            'idle_minutes', 'idleMinutes' => $this->record['idle_minutes'] = is_numeric($value) ? (int) $value : 45,
            'limit' => $this->record['limit'] = is_numeric($value) ? (int) $value : 100,
            default => null,
        };
    }

    public function idleMinutes(): int
    {
        $raw = $this->record['idle_minutes'] ?? 45;

        return is_numeric($raw) ? max(1, min(10080, (int) $raw)) : 45;
    }

    public function limit(): int
    {
        $raw = $this->record['limit'] ?? 100;

        return is_numeric($raw) ? max(1, min(500, (int) $raw)) : 100;
    }

    public function hasValidPayload(): bool
    {
        return match ($this->operation) {
            'delete'            => $this->recordId !== null && $this->recordId > 0,
            'promote_abandoned' => $this->entity === 'carts',
            'resolve_party'     => $this->record !== [],
            'resolve_skus'      => $this->items !== [],
            'upsert'            => $this->record !== []
                || ($this->recordId !== null && ($this->items !== [] || $this->messages !== [])),
            default             => false,
        };
    }
}
