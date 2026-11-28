<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Presentation\Api\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for retrying a failed synchronization audit entry.
 *
 * @package App\Core\Sync\Presentation\Api\Dto
 */
final readonly class SyncRetryRequestDto
{
    public function __construct(
        #[Required(message: 'Audit entry ID is required.')]
        #[Integer(min: 1, lessThanMinMessage: 'Audit ID must be a positive integer.')]
        public int $auditId = 0,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            auditId: (int) ($data['audit_id'] ?? ($data['auditId'] ?? ($data['id'] ?? 0))),
        );
    }
}
