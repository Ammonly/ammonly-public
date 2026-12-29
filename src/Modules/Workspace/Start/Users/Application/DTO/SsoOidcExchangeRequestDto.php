<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for exchanging an OIDC authorization code and `state` parameter.
 */
final class SsoOidcExchangeRequestDto
{
    #[Required(message: 'Authorization code is required.')]
    #[Length(min: 4, max: 4096)]
    public string $code = '';

    #[Required(message: 'OIDC state is required.')]
    #[Length(min: 16, max: 512)]
    public string $state = '';
}
