<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for SAML 2.0 Single Logout (HTTP-POST and HTTP-Redirect bindings).
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final readonly class SamlSloRequestDto
{
    public function __construct(
        #[MapField('SAMLRequest', 'saml_request', 'samlRequest')]
        #[Required(message: 'Missing SAMLRequest logout payload.')]
        #[Length(min: 1, max: 524288)]
        public string $samlRequest = '',
        #[MapField('RelayState', 'relay_state', 'relayState')]
        #[Length(max: 1024)]
        public string $relayState = '',
        #[MapField('SigAlg', 'sig_alg', 'sigAlg')]
        #[Length(max: 256)]
        public string $sigAlg = '',
        #[MapField('Signature', 'signature')]
        #[Length(max: 4096)]
        public string $signature = '',
    ) {
    }
}
