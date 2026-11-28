<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain service for identifying sensitive setting keys and masking secret values.
 *
 * @package App\Core\Settings\Domain\Service
 */
final class SettingsSecretMasker
{
    public const string MASK_PLACEHOLDER = '••••••••';

    public const string SECRET_KEY_PATTERN =
        '/(?:secret|password|passwd|token|api_key|private_key|webhook_key|client_secret|smtp_pass)/i';

    /**
     * Determines whether a setting key or metadata row represents a sensitive secret.
     *
     * @param string               $key  Setting identifier key.
     * @param array<string, mixed> $meta Optional metadata row from catalog storage.
     */
    public static function isSecret(string $key, array $meta = []): bool
    {
        if (array_key_exists('is_secret', $meta) && (bool) $meta['is_secret'] === true) {
            return true;
        }

        $valueType = strtolower(trim((string) ($meta['value_type'] ?? '')));
        if ($valueType === 'secret' || $valueType === 'password') {
            return true;
        }

        return preg_match(self::SECRET_KEY_PATTERN, $key) === 1;
    }

    /**
     * Checks whether the submitted raw value matches the secret mask placeholder.
     */
    public static function isMaskPlaceholder(string $value): bool
    {
        return $value === self::MASK_PLACEHOLDER;
    }

    /**
     * Masks a raw setting value when the setting is classified as secret.
     *
     * @param string               $key      Setting identifier key.
     * @param string               $rawValue Stored raw setting value.
     * @param array<string, mixed> $meta     Optional metadata row.
     */
    public static function maskIfSecret(string $key, string $rawValue, array $meta = []): string
    {
        return self::isSecret($key, $meta) ? self::MASK_PLACEHOLDER : $rawValue;
    }
}
