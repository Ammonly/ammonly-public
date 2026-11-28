<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for `POST /api/v1/security/sudo/verify`.
 */
final class SudoVerifyRequestDto
{
    #[Length(max: 256, skipOnEmpty: true)]
    public ?string $password = null;

    #[Data('mfa_code')]
    #[Length(max: 64, skipOnEmpty: true)]
    public ?string $mfaCode = null;

    #[Length(max: 64, skipOnEmpty: true)]
    public ?string $code = null;

    public function resolvedMfaCode(): ?string
    {
        if ($this->mfaCode !== null && trim($this->mfaCode) !== '') {
            return trim($this->mfaCode);
        }
        if ($this->code !== null && trim($this->code) !== '') {
            return trim($this->code);
        }

        return null;
    }
}
