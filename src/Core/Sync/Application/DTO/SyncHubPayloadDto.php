<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;
use Yiisoft\Validator\Rule\Uuid;

/**
 * Validated request payload for `POST /api/v1/system/sync/inbox`.
 *
 * @package App\Core\Sync\Application\DTO
 */
final readonly class SyncHubPayloadDto
{
    public const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';
    public const string MODULE_PATTERN = '/^[a-z][a-z0-9_]{1,63}$/';

    /** @var list<string> */
    public const array ALLOWED_OPERATIONS = ['create', 'update', 'upsert', 'delete'];

    /** @var list<string> */
    public const array ALLOWED_MODULES = [
        'assets', 'calendar', 'carts', 'categories', 'comments', 'companies', 'contacts', 'contracts',
        'documents', 'emails', 'inquiries', 'invoices', 'knowledge_base', 'leads', 'newsletter',
        'opportunities', 'orders', 'payments', 'product_attributes', 'products', 'projects', 'quotes',
        'shipments', 'shop_appointments', 'shop_cart', 'shop_carts', 'shop_companies', 'shop_complaint_comments',
        'shop_complaints', 'shop_contacts', 'shop_customers', 'shop_inquiries', 'shop_newsletter', 'shop_orders',
        'shop_quotes', 'shop_returns', 'shop_ticket_comments', 'shop_tickets', 'sold_items', 'tasks',
        'tickets', 'users', 'work_time',
    ];

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        #[Required(message: 'event_uuid is required.')]
        #[Uuid(message: 'event_uuid must be a valid RFC 4122 UUID.')]
        public string $eventUuid = '',
        #[Required(message: 'module_name is required.')]
        #[Length(min: 2, max: 64)]
        #[Regex(self::MODULE_PATTERN, message: 'module_name contains invalid characters.')]
        #[In(values: self::ALLOWED_MODULES, message: 'module_name is not an allowed synchronization module.')]
        public string $moduleName = '',
        #[Integer(
            min: 1,
            max: 4,
            lessThanMinMessage: 'source_tier_id must be 1..4.',
            greaterThanMaxMessage: 'source_tier_id must be 1..4.'
        )]
        public int $sourceTierId = 1,
        #[Integer(min: 0, lessThanMinMessage: 'source_record_id must be non-negative.')]
        public int $sourceRecordId = 0,
        #[Integer(min: 1, skipOnEmpty: true, lessThanMinMessage: 'target_record_id must be positive.')]
        public ?int $targetRecordId = null,
        #[In(values: self::ALLOWED_OPERATIONS, message: 'operation must be create, update, upsert, or delete.')]
        public string $operation = 'create',
        #[Count(max: 250, greaterThanMaxMessage: 'payload exceeds maximum field count.')]
        public array $payload = [],
    ) {
    }

    public static function isValidUuid(string $value): bool
    {
        return preg_match(self::UUID_PATTERN, trim($value)) === 1;
    }

    /** @return array<string, mixed> */
    public function toInboxArray(): array
    {
        $data = [
            'event_uuid'       => $this->eventUuid,
            'module_name'      => $this->moduleName,
            'source_tier_id'   => $this->sourceTierId,
            'source_record_id' => $this->sourceRecordId,
            'operation'        => $this->operation,
            'payload'          => $this->payload,
        ];
        if ($this->targetRecordId !== null) {
            $data['target_record_id'] = $this->targetRecordId;
        }

        return $data;
    }
}
