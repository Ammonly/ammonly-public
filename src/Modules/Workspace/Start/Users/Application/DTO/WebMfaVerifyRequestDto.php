<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for browser-based MFA verification form submissions (TOTP, recovery, or WebAuthn).
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final readonly class WebMfaVerifyRequestDto
{
    public function __construct(
        #[MapField('mfa_ticket', 'mfaTicket', 'ticket')]
        #[Length(max: 1024)]
        public string $mfaTicket = '',
        #[Length(max: 64)]
        public string $code = '',
        #[MapField('credential_id', 'credentialId')]
        #[Length(max: 512)]
        public string $credentialId = '',
        #[MapField('client_data_json', 'clientDataJson', 'clientDataJSON')]
        #[Length(max: 8192)]
        public string $clientDataJson = '',
        #[MapField('authenticator_data', 'authenticatorData')]
        #[Length(max: 4096)]
        public string $authenticatorData = '',
        #[Length(max: 2048)]
        public string $signature = '',
    ) {
    }

    /**
     * Converts validated fields into normalized API payload array with effective MFA ticket.
     *
     * @return array<string, string>
     */
    public function toApiPayload(string $effectiveTicket): array
    {
        $payload = [
            'mfa_ticket' => $effectiveTicket,
            'code'       => trim($this->code),
        ];
        if ($this->credentialId !== '') {
            $payload['credential_id'] = trim($this->credentialId);
            $payload['client_data_json'] = trim($this->clientDataJson);
            $payload['authenticator_data'] = trim($this->authenticatorData);
            $payload['signature'] = trim($this->signature);
        }

        return $payload;
    }
}
