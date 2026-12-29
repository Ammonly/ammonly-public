<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for SAML 2.0 HTTP-POST Assertion Consumer Service (`ACS`) payloads.
 */
final class SsoSamlAcsRequestDto
{
    #[Required(message: 'SAMLResponse payload is required.')]
    #[Length(min: 32, max: 524288)]
    public string $samlResponse = '';

    #[Length(max: 1024)]
    public string $relayState = '';

    public function __construct(
        string $samlResponse = '',
        string $SAMLResponse = '',
        string $relayState = '',
        string $RelayState = ''
    ) {
        $this->samlResponse = $samlResponse !== '' ? $samlResponse : $SAMLResponse;
        $this->relayState = $relayState !== '' ? $relayState : $RelayState;
    }
}
