<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Cryptography;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Exception\SystemConfigurationException;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;

/**
 * Centralized Application Secret Key & HKDF-SHA256 Domain Key Resolver.
 *
 * Consistently resolves application secrets from environment variables (`$_ENV`, `$_SERVER`, `getenv()`)
 * or persistent `config/settings/security.php` and derives cryptographically isolated domain subkeys
 * using NIST SP 800-56C HKDF-SHA256 (`hash_hkdf`).
 *
 * @package App\Core\Security\Cryptography
 */
final readonly class AppSecretKeyResolver
{
    /** @var list<string> Standard master application secret environment variable names. */
    private const array MASTER_ENV_KEYS = [
        'APP_KEY',
        'AMMONLY_APP_KEY',
        'AMMONLY_APP_SECRET',
    ];

    /**
     * Resolves an environment variable across `$_ENV`, `$_SERVER`, and `getenv()`.
     *
     * @param string $name Environment variable name.
     * @return string Trimmed value or empty string if unset.
     */
    public static function resolveEnvValue(string $name): string
    {
        foreach ([$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)] as $candidate) {
            if ($candidate !== false && is_scalar($candidate)) {
                $val = trim((string) $candidate);
                if ($val !== '') {
                    return $val;
                }
            }
        }

        return '';
    }

    /**
     * Resolves the master application key from environment variables or `config/settings/security.php`.
     *
     * @param list<string> $additionalEnvKeys Optional fallback master environment variable names.
     * @return string|null Master secret string or null when not configured.
     */
    public static function resolveMasterKey(array $additionalEnvKeys = []): ?string
    {
        $candidates = array_values(array_unique([...$additionalEnvKeys, ...self::MASTER_ENV_KEYS]));
        foreach ($candidates as $envKey) {
            $value = self::resolveEnvValue($envKey);
            if ($value !== '') {
                return $value;
            }
        }

        $securityCfg = self::loadSecurityConfig();
        if (isset($securityCfg['app_key']) && is_string($securityCfg['app_key'])) {
            $content = trim($securityCfg['app_key']);
            if ($content !== '') {
                return $content;
            }
        }

        return null;
    }

    /**
     * Resolves retired master keys for AES-256-GCM rotation from `APP_PREVIOUS_KEYS` or `security.php`.
     *
     * @return list<string>
     */
    public static function resolvePreviousKeys(): array
    {
        $envPrev = self::resolveEnvValue('APP_PREVIOUS_KEYS');
        if ($envPrev !== '') {
            return array_values(array_filter(array_map('trim', explode(',', $envPrev))));
        }

        $securityCfg = self::loadSecurityConfig();
        if (!is_array($securityCfg['previous_keys'] ?? null)) {
            return [];
        }

        $resolved = [];
        foreach ($securityCfg['previous_keys'] as $item) {
            if (is_string($item) && trim($item) !== '') {
                $resolved[] = trim($item);
            }
        }

        return $resolved;
    }

    /**
     * Resolves an explicit per-tier HMAC signing secret from `AMMONLY_TIER_KEYS_JSON` or `security.php`.
     */
    public static function resolveConfiguredTierKey(string $tierName): ?string
    {
        $normalized = strtolower(trim($tierName));
        if ($normalized === '') {
            return null;
        }

        $resolved = self::resolveTierKeyFromJsonEnv($normalized);
        if ($resolved === null) {
            $tierKeys = self::loadSecurityConfig()['tier_keys'] ?? null;
            $candidate = is_array($tierKeys) && isset($tierKeys[$normalized]) && is_string($tierKeys[$normalized])
                ? trim($tierKeys[$normalized])
                : '';
            $resolved = $candidate !== '' ? $candidate : null;
        }

        return $resolved;
    }

    private static function resolveTierKeyFromJsonEnv(string $normalizedTier): ?string
    {
        $jsonMap = self::resolveEnvValue('AMMONLY_TIER_KEYS_JSON');
        $decoded = $jsonMap !== '' ? json_decode($jsonMap, true) : null;
        $raw = is_array($decoded) && isset($decoded[$normalizedTier]) && is_string($decoded[$normalizedTier])
            ? trim($decoded[$normalizedTier])
            : '';

        return $raw !== '' ? $raw : null;
    }

    /**
     * Resolves a domain-separated HMAC signing key using HKDF-SHA256 when derived from the master secret.
     *
     * @param string       $domainInfo          HKDF context/domain separation string.
     * @param list<string> $dedicatedEnvKeys    Service-specific environment variable names checked first.
     * @param string|null  $explicitKey         Optional explicitly injected key.
     * @param string       $missingErrorMessage Exception message thrown when no key source is available.
     * @param list<string> $fallbackMasterKeys  Additional fallback master environment variable names.
     * @return string Resolved or HKDF-derived signing key.
     * @throws SystemConfigurationException When no key is configured and `config/settings/security.php` is missing.
     */
    public static function resolveDomainSigningKey(
        string $domainInfo,
        array $dedicatedEnvKeys = [],
        ?string $explicitKey = null,
        string $missingErrorMessage =
            'Application secret key is not configured and config/settings/security.php is missing.',
        array $fallbackMasterKeys = []
    ): string {
        if ($explicitKey !== null && trim($explicitKey) !== '') {
            return trim($explicitKey);
        }

        foreach ($dedicatedEnvKeys as $envKey) {
            $val = self::resolveEnvValue($envKey);
            if ($val !== '') {
                return $val;
            }
        }

        $masterKey = self::resolveMasterKey($fallbackMasterKeys);
        if ($masterKey === null) {
            throw new SystemConfigurationException($missingErrorMessage);
        }

        return bin2hex(hash_hkdf('sha256', $masterKey, 32, $domainInfo));
    }

    /**
     * Resolves a 32-byte binary encryption key using HKDF-SHA256 domain separation.
     *
     * @param string       $domainInfo          HKDF context/domain separation string.
     * @param list<string> $dedicatedEnvKeys    Service-specific environment variable names checked first.
     * @param string|null  $explicitKey         Optional explicitly injected key.
     * @param string       $missingErrorMessage Exception message thrown when no key source is available.
     * @return string 32-byte binary key suitable for AES-256-GCM.
     * @throws SystemConfigurationException When no key is configured and `config/settings/security.php` is missing.
     */
    public static function resolveDomainBinaryKey(
        string $domainInfo,
        array $dedicatedEnvKeys = [],
        ?string $explicitKey = null,
        string $missingErrorMessage =
            'Field encryption key is not configured and config/settings/security.php is missing.'
    ): string {
        if ($explicitKey !== null && trim($explicitKey) !== '') {
            return hash_hkdf('sha256', trim($explicitKey), 32, $domainInfo);
        }

        foreach ($dedicatedEnvKeys as $envKey) {
            $val = self::resolveEnvValue($envKey);
            if ($val !== '') {
                return hash_hkdf('sha256', $val, 32, $domainInfo);
            }
        }

        $masterKey = self::resolveMasterKey();
        if ($masterKey === null) {
            throw new SystemConfigurationException($missingErrorMessage);
        }

        return hash_hkdf('sha256', $masterKey, 32, $domainInfo);
    }

    /**
     * Returns the canonical path to `config/settings/security.php`.
     */
    public static function resolveSecurityConfigPath(): string
    {
        return InstanceConfigPaths::securityFile();
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadSecurityConfig(): array
    {
        $securityFile = self::resolveSecurityConfigPath();
        if (!is_file($securityFile)) {
            return [];
        }

        $loaded = (static fn(string $path): mixed => require $path)($securityFile);

        return is_array($loaded) ? $loaded : [];
    }
}
