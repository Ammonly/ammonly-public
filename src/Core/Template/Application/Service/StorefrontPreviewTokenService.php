<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Exception\SystemConfigurationException;
use App\Core\Security\Cryptography\AppSecretKeyResolver;

/**
 * Issues and verifies per-template, user-bound, purpose-bound, short-lived HMAC-SHA256 preview
 * tokens (`pv_token`) for unpublished/draft storefront templates and Theme Studio overrides.
 *
 * Wildcard (`templateId = 0` / `code = '*'`) and unbound tokens are strictly rejected.
 */
final readonly class StorefrontPreviewTokenService
{
    public const int DEFAULT_TTL_SECONDS = 900;
    public const int MAX_TTL_SECONDS = 3600;
    public const string DEFAULT_PURPOSE = 'theme_preview';
    private const string DOMAIN_INFO = 'ammonly-storefront-preview-hmac-v2';
    private const string PURPOSE_RX = '/^[a-z0-9_-]{3,32}$/';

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
     * Generates `<expiresAt>.<actorUserId>.<purpose>.<hmac>` bound to an exact positive `$templateId`.
     */
    public function sign(
        int $templateId,
        string $code = '',
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        ?int $now = null,
        int $actorUserId = 1,
        string $purpose = self::DEFAULT_PURPOSE,
    ): string {
        $normPurpose = strtolower(trim($purpose));
        if (
            $this->secretKey === null
            || $templateId <= 0
            || $actorUserId <= 0
            || $code === '*'
            || preg_match(self::PURPOSE_RX, $normPurpose) !== 1
        ) {
            return '';
        }

        $boundedTtl = max(60, min(self::MAX_TTL_SECONDS, $ttlSeconds));
        $expiresAt = ($now ?? time()) + $boundedTtl;
        $hmac = $this->computeHmac($this->secretKey, $templateId, $code, $actorUserId, $normPurpose, $expiresAt);

        return sprintf('%d.%d.%s.%s', $expiresAt, $actorUserId, $normPurpose, $hmac);
    }

    /**
     * Verifies `<expiresAt>.<actorUserId>.<purpose>.<hmac>` using timing-safe `hash_equals()` (zero wildcards).
     */
    public function verify(
        ?string $token,
        int $templateId,
        string $code = '',
        ?int $now = null,
        ?string $expectedPurpose = null,
        ?int $expectedActorUserId = null,
    ): bool {
        $parsed = $this->parseUnexpiredToken($token, $now ?? time());
        if ($this->secretKey === null || $templateId <= 0 || $code === '*' || $parsed === null) {
            return false;
        }

        [$expiresAt, $actorId, $purpose, $sigLower] = $parsed;
        $purposeMismatch = $expectedPurpose !== null && $purpose !== strtolower(trim($expectedPurpose));
        $actorMismatch = $expectedActorUserId !== null && $actorId !== $expectedActorUserId;
        if ($purposeMismatch || $actorMismatch) {
            return false;
        }

        $expectedHmac = $this->computeHmac($this->secretKey, $templateId, $code, $actorId, $purpose, $expiresAt);

        return hash_equals($expectedHmac, $sigLower);
    }

    /**
     * Attaches a short-lived actor-bound `_preview_token` onto `storefront_theme` records during read enrichment.
     *
     * @param array<string, mixed> $targetRow
     * @param array<string, mixed> $rawRow
     */
    public static function enrichViewTemplateRow(
        array &$targetRow,
        array $rawRow,
        ?\PDO $pdo,
        ?\App\Core\Engine\Domain\Model\PermissionContext $context,
    ): void {
        $tplId = (int) ($rawRow['id'] ?? $targetRow['id'] ?? 0);
        $isStorefrontTheme = ($rawRow['view_type'] ?? null) === 'storefront_theme';
        if ($tplId <= 0 || !$isStorefrontTheme || $context === null || $context->actorUserId <= 0) {
            return;
        }
        $ttl = \App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver::getInt(
            'storefront.preview_token_ttl_seconds',
            $pdo
        );
        $token = (new self())->sign(
            $tplId,
            (string) ($rawRow['code'] ?? ''),
            $ttl,
            null,
            $context->actorUserId,
            'theme_studio'
        );
        if ($token !== '') {
            $targetRow['_preview_token'] = $token;
        }
    }

    /** @return array{0: int, 1: int, 2: string, 3: string}|null */
    private function parseUnexpiredToken(?string $token, int $currentTime): ?array
    {
        $parts = explode('.', trim((string) $token));
        if (count($parts) !== 4) {
            return null;
        }
        [$expPart, $actorPart, $purposePart, $sigPart] = $parts;
        $normPurpose = strtolower($purposePart);
        $isValidFormat = ctype_digit($expPart)
            && ctype_digit($actorPart)
            && (int) $actorPart > 0
            && preg_match(self::PURPOSE_RX, $normPurpose) === 1
            && strlen($sigPart) === 64
            && ctype_xdigit($sigPart);
        if (!$isValidFormat || ((int) $expPart) < $currentTime) {
            return null;
        }

        return [(int) $expPart, (int) $actorPart, $normPurpose, strtolower($sigPart)];
    }

    private function computeHmac(
        string $secretKey,
        int $templateId,
        string $code,
        int $actorUserId,
        string $purpose,
        int $expiresAt,
    ): string {
        $payload = sprintf(
            'sf_preview:v2:%s:%d:%s:%d:%d',
            $purpose,
            $templateId,
            strtolower(trim($code)),
            $actorUserId,
            $expiresAt
        );

        return hash_hmac('sha256', $payload, $secretKey);
    }
}
