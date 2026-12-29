<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for initiating an OIDC or SAML 2.0 login flow via API.
 */
final class SsoInitiateRequestDto
{
    #[Length(max: 512)]
    public string $returnPath = '';

    public bool $stepUp = false;
}
