<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Count;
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
        #[Callback(method: 'validateTier', skipOnEmpty: true)]
        public ?string $tier = null,
    ) {
    }

    public function validateTier(mixed $value): Result
    {
        $result = new Result();
        if (!is_string($value) || AppTier::tryFrom($value) === null) {
            $result->addError('Tier must be one of: ' . implode(', ', TierRegistry::names()) . '.');
        }

        return $result;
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
