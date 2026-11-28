<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Security\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use Yiisoft\Validator\Rule\InEnum;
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
        #[InEnum(
            class: AppTier::class,
            message: 'Tier must be panel, helpdesk, crm, or shop.',
            skipOnEmpty: true
        )]
        public ?string $tier = null,
    ) {
    }
}
