<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;

/**
 * DTO for requesting WebAuthn authentication options during MFA challenge or passwordless login.
 */
final class WebAuthnAuthOptionsDto
{
    #[Length(max: 1024)]
    public string $mfaTicket = '';

    #[Length(max: 191)]
    public string $email = '';

    public function __construct(string $mfaTicket = '', string $email = '')
    {
        $this->mfaTicket = trim($mfaTicket);
        $this->email = trim($email);
    }
}
