<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request payload for `PUT /api/v1/system/mail-servers/sync`.
 *
 * @package App\Core\Sync\Application\DTO
 */
final readonly class MailServerSystemSyncDto
{
    /** @var list<string> */
    public const array ALLOWED_OPERATIONS = ['upsert', 'delete'];

    /**
     * @param array<string, mixed> $record
     */
    public function __construct(
        #[Required(message: 'operation is required.')]
        #[In(values: self::ALLOWED_OPERATIONS, message: 'operation must be upsert or delete.')]
        public string $operation = 'upsert',
        #[Required(message: 'record_id is required.')]
        #[Integer(min: 1, lessThanMinMessage: 'record_id must be a positive integer.')]
        public int $recordId = 0,
        #[Count(max: 50, greaterThanMaxMessage: 'record exceeds maximum field count.')]
        public array $record = [],
    ) {
    }

    public function hasValidUpsertFields(): bool
    {
        if ($this->operation !== 'upsert') {
            return true;
        }

        foreach (['name', 'code', 'imap_host', 'smtp_host'] as $requiredField) {
            $value = $this->record[$requiredField] ?? null;
            if (!is_string($value) || trim($value) === '') {
                return false;
            }
        }

        return true;
    }
}
