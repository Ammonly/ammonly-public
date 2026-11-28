<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Exception\SystemConfigurationException;
use App\Core\Security\Cryptography\AppSecretKeyResolver;

/**
 * Issues and verifies timing-safe HMAC-SHA256 preview tokens (`pv_token`) for unpublished/draft
 * storefront templates and live Theme Studio Customizer overrides using HKDF domain separation.
 *
 * @package App\Core\Template\Application\Service
 */
final readonly class StorefrontPreviewTokenService
{
    private const string DOMAIN_INFO = 'ammonly-storefront-preview-hmac-v1';
    private ?string $secretKey;

    public function __construct(?string $secretKey = null)
    {
        try {
            $this->secretKey = AppSecretKeyResolver::resolveDomainSigningKey(
                self::DOMAIN_INFO,
                ['AMMONLY_PREVIEW_SIGNING_KEY'],
                $secretKey,
                fallbackMasterKeys: ['APP_SECRET']
            );
        } catch (SystemConfigurationException) {
            $this->secretKey = null;
        }
    }

    /**
     * Generates a time-bounded `<expiresAt>.<hmac>` preview token, or `''` if application key is unconfigured.
     */
    public function sign(int $templateId, string $code = '', int $ttlSeconds = 7200, ?int $now = null): string
    {
        if ($this->secretKey === null) {
            return '';
        }
        $timestamp = $now ?? time();
        $expiresAt = $timestamp + max(60, $ttlSeconds);

        return $expiresAt . '.' . $this->computeHmac($this->secretKey, $templateId, $code, $expiresAt);
    }

    /**
     * Verifies a `<expiresAt>.<hmac>` preview token using timing-safe `hash_equals()` (fails closed when unconfigured).
     */
    public function verify(?string $token, int $templateId, string $code = '', ?int $now = null): bool
    {
        $parsed = $this->parseUnexpiredToken($token, $now ?? time());
        if ($this->secretKey === null || $parsed === null) {
            return false;
        }

        [$expiresAt, $sigLower] = $parsed;
        $exactMatch = hash_equals(
            $this->computeHmac($this->secretKey, $templateId, $code, $expiresAt),
            $sigLower
        );

        return $exactMatch || (
            $templateId > 0
            && hash_equals($this->computeHmac($this->secretKey, 0, '*', $expiresAt), $sigLower)
        );
    }

    /** @return array{0: int, 1: string}|null */
    private function parseUnexpiredToken(?string $token, int $currentTime): ?array
    {
        $clean = trim((string) $token);
        if ($clean === '' || !str_contains($clean, '.')) {
            return null;
        }
        [$expPart, $sigPart] = explode('.', $clean, 2);
        $isValidFormat = ctype_digit($expPart) && strlen($sigPart) === 64 && ctype_xdigit($sigPart);
        if (!$isValidFormat || ((int) $expPart) < $currentTime) {
            return null;
        }

        return [(int) $expPart, strtolower($sigPart)];
    }

    private function computeHmac(string $secretKey, int $templateId, string $code, int $expiresAt): string
    {
        $payload = 'sf_preview:v1:' . max(0, $templateId) . ':' . strtolower(trim($code)) . ':' . $expiresAt;

        return hash_hmac('sha256', $payload, $secretKey);
    }
}
