<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Security\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for deleting an SSO Identity Provider with step-up credentials.
 */
final class SsoProviderDeleteRequestDto
{
    #[In([1, 2, 3, 4], strict: false, message: 'tier_id must be between 1 and 4.')]
    public int $tierId = 1;

    #[Length(max: 256)]
    public string $currentPassword = '';

    #[Length(max: 32)]
    public string $mfaCode = '';
}
