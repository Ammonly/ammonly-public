<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Cryptographically verified federated user claims normalized across OIDC ID Tokens and SAML 2.0 Assertions.
 */
final readonly class FederatedIdentityClaims
{
    /** @var list<string> OIDC `amr` values recognized as multi-factor authentication. */
    private const array STRONG_OIDC_AMR = ['mfa', 'otp', 'hwk', 'swk', 'fido', 'pop', 'sc', 'sms'];

    /** @var list<string> SAML 2.0 AuthnContextClassRef substrings indicating strong MFA. */
    private const array STRONG_SAML_CONTEXT_TOKENS = [
        'timesynctoken',
        'smartcard',
        'multipleauthn',
        'mfa',
        'fido',
        'webauthn',
        'totp',
    ];

    /**
     * @param list<string> $groups
     * @param list<string> $amr
     */
    public function __construct(
        public string $subject,
        public ?string $email = null,
        public bool $emailVerified = false,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $preferredUsername = null,
        public array $groups = [],
        public array $amr = [],
        public ?string $authnContextClassRef = null,
        public ?string $sessionIndex = null,
        public ?string $returnPath = null,
        public ?int $stepUpUserId = null
    ) {
        if (trim($this->subject) === '') {
            throw new InvalidArgumentException('Federated subject identifier cannot be empty.');
        }
    }

    /**
     * Determines whether the Identity Provider cryptographically asserted multi-factor authentication.
     */
    public function hasIdpMfaAssertion(): bool
    {
        foreach ($this->amr as $method) {
            if (in_array(strtolower(trim($method)), self::STRONG_OIDC_AMR, true)) {
                return true;
            }
        }

        if ($this->authnContextClassRef !== null && $this->authnContextClassRef !== '') {
            $ctx = strtolower($this->authnContextClassRef);
            foreach (self::STRONG_SAML_CONTEXT_TOKENS as $token) {
                if (str_contains($ctx, $token)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function emailDomain(): ?string
    {
        if ($this->email === null || !str_contains($this->email, '@')) {
            return null;
        }

        $parts = explode('@', strtolower(trim($this->email)), 2);

        return isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null;
    }
}
