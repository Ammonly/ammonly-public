<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Security\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\InEnum;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for administrative bulk lockout unlocking.
 *
 * Hydrated and validated via RequestValidationService.
 */
final readonly class BulkAccountUnlockRequestDto
{
    /**
     * @param list<int|string> $ids Target lockout record IDs.
     */
    public function __construct(
        #[Required(message: 'At least one lockout ID is required.')]
        #[Count(min: 1, max: 200, lessThanMinMessage: 'Select at least one lockout record.')]
        public array $ids = [],
        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $note = null,
        #[InEnum(
            class: AppTier::class,
            message: 'Tier must be panel, helpdesk, crm, or shop.',
            skipOnEmpty: true
        )]
        public ?string $tier = null,
    ) {
    }

    /**
     * Extracts unique positive integer record IDs capped at 200 items.
     *
     * @return list<int>
     */
    public function getNormalizedIds(): array
    {
        $normalized = [];
        foreach ($this->ids as $rawId) {
            if (is_int($rawId) || (is_string($rawId) && ctype_digit(trim($rawId)))) {
                $id = (int) $rawId;
                if ($id > 0) {
                    $normalized[$id] = $id;
                }
            }
        }

        return array_slice(array_values($normalized), 0, 200);
    }
}
