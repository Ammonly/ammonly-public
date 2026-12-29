<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for OIDC Back-Channel Logout (`logout_token`) payloads.
 */
final class SsoLogoutTokenRequestDto
{
    #[Required(message: 'logout_token is required.')]
    #[Length(min: 32, max: 16384)]
    public string $logoutToken = '';
}
