<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;

/**
 * Data Transfer Object for regenerating emergency MFA recovery codes with step-up verification.
 */
final class MfaRecoveryRegenerateRequestDto
{
    #[Length(max: 256)]
    public string $password = '';

    #[Length(max: 32)]
    public string $mfaCode = '';

    public function __construct(string $password = '', string $mfaCode = '')
    {
        $this->password = $password;
        $this->mfaCode = trim($mfaCode);
    }
}
