<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;

/**
 * Data Transfer Object for administrative single-record lockout unlocking.
 *
 * Hydrated and validated via RequestValidationService.
 */
final readonly class AdminAccountUnlockRequestDto
{
    public function __construct(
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
}
