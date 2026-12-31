<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Csp;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;

/**
 * Standard In-Memory CSP Nonce & Per-Request Dynamic Origin Collector.
 *
 * Implements CspNonceManagerInterface producing cryptographically secure 128-bit
 * base64-encoded nonces per request in accordance with OWASP ASVS v5 V14.4.3, plus
 * CspDynamicPolicyInterface for validated per-response HTTPS CSP origin extensions.
 *
 * @package App\Core\Security\Csp
 */
final class CspNonceManager implements
    CspNonceManagerInterface,
    CspDynamicPolicyInterface,
    RequestMemoryResettableInterface
{
    private const int NONCE_BYTE_LENGTH = 16;
    private const string HTTPS_ORIGIN_REGEX = '#^https://[a-z0-9.-]+(?::\d+)?$#i';
    private const string POLICY_NAME_REGEX = '/^[a-zA-Z0-9_#-]{1,64}$/';

    private ?string $currentNonce = null;

    /** @var array<string, string> */
    private array $scriptOrigins = [];

    /** @var array<string, string> */
    private array $connectOrigins = [];

    /** @var array<string, string> */
    private array $frameOrigins = [];

    /** @var array<string, string> */
    private array $trustedTypesPolicies = [];

    /** {@inheritdoc} */
    public function getNonce(): string
    {
        if ($this->currentNonce === null || $this->currentNonce === '') {
            $this->currentNonce = $this->generateNonce();
        }

        return $this->currentNonce;
    }

    /** {@inheritdoc} */
    public function regenerateNonce(): string
    {
        $this->clearDynamicDirectives();
        $this->currentNonce = $this->generateNonce();

        return $this->currentNonce;
    }

    public function allowScriptOrigin(string $origin): void
    {
        $clean = $this->sanitizeHttpsOrigin($origin);
        if ($clean !== null) {
            $this->scriptOrigins[$clean] = $clean;
        }
    }

    public function allowWasmEvaluation(): void
    {
        $this->scriptOrigins["'wasm-unsafe-eval'"] = "'wasm-unsafe-eval'";
    }

    /** @return list<string> */
    public function getAllowedScriptOrigins(): array
    {
        return array_values($this->scriptOrigins);
    }

    public function allowConnectOrigin(string $origin): void
    {
        $clean = $this->sanitizeHttpsOrigin($origin);
        if ($clean !== null) {
            $this->connectOrigins[$clean] = $clean;
        }
    }

    /** @return list<string> */
    public function getAllowedConnectOrigins(): array
    {
        return array_values($this->connectOrigins);
    }

    public function allowFrameOrigin(string $origin): void
    {
        $clean = $this->sanitizeHttpsOrigin($origin);
        if ($clean !== null) {
            $this->frameOrigins[$clean] = $clean;
        }
    }

    /** @return list<string> */
    public function getAllowedFrameOrigins(): array
    {
        return array_values($this->frameOrigins);
    }

    public function allowTrustedTypesPolicy(string $policyName): void
    {
        $clean = trim($policyName);
        if (preg_match(self::POLICY_NAME_REGEX, $clean) === 1 && !str_starts_with(strtolower($clean), 'unsafe-')) {
            $this->trustedTypesPolicies[$clean] = $clean;
        }
    }

    /** @return list<string> */
    public function getAllowedTrustedTypesPolicies(): array
    {
        return array_values($this->trustedTypesPolicies);
    }

    /** {@inheritdoc} */
    public function resetRequestMemory(): void
    {
        $this->currentNonce = null;
        $this->clearDynamicDirectives();
    }

    private function clearDynamicDirectives(): void
    {
        $this->scriptOrigins = [];
        $this->connectOrigins = [];
        $this->frameOrigins = [];
        $this->trustedTypesPolicies = [];
    }

    private function sanitizeHttpsOrigin(string $rawOrigin): ?string
    {
        $trimmed = rtrim(trim($rawOrigin), '/');
        if ($trimmed === '' || preg_match(self::HTTPS_ORIGIN_REGEX, $trimmed) !== 1) {
            return null;
        }

        return strtolower($trimmed);
    }

    private function generateNonce(): string
    {
        return base64_encode(random_bytes(self::NONCE_BYTE_LENGTH));
    }
}
