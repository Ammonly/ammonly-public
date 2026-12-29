<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\SsoProviders\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Validator\TierInputValidator;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for deleting an SSO Identity Provider with step-up credentials.
 */
final class SsoProviderDeleteRequestDto
{
    #[Callback(callback: [TierInputValidator::class, 'validateTierId'])]
    public int $tierId = 1;

    #[Length(max: 256)]
    public string $currentPassword = '';

    #[Length(max: 32)]
    public string $mfaCode = '';
}
