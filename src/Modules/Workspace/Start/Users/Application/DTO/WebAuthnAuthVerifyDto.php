<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * DTO for verifying WebAuthn assertion response during login MFA or step-up elevation.
 */
final class WebAuthnAuthVerifyDto
{
    #[Required(message: 'credentialId is required.')]
    #[Length(min: 4, max: 512)]
    public string $credentialId = '';

    #[Required(message: 'clientDataJSON is required.')]
    #[Length(min: 16, max: 8192)]
    public string $clientDataJson = '';

    #[Required(message: 'authenticatorData is required.')]
    #[Length(min: 16, max: 4096)]
    public string $authenticatorData = '';

    #[Required(message: 'signature is required.')]
    #[Length(min: 16, max: 2048)]
    public string $signature = '';

    #[Length(max: 1024)]
    public string $mfaTicket = '';

    public function __construct(
        string $credentialId = '',
        string $clientDataJson = '',
        string $authenticatorData = '',
        string $signature = '',
        string $mfaTicket = ''
    ) {
        $this->credentialId = trim($credentialId);
        $this->clientDataJson = trim($clientDataJson);
        $this->authenticatorData = trim($authenticatorData);
        $this->signature = trim($signature);
        $this->mfaTicket = trim($mfaTicket);
    }
}
