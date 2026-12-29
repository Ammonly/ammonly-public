<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\UiTypeId;

/**
 * Central policy identifying secret, password, and encrypted UITypes (`UiTypeId::PasswordInput`,
 * `UiTypeId::EncryptedString`, `isEncrypted`) that must never participate in SQL filtering,
 * sorting, faceted aggregation, or Kanban grouping.
 */
final class SecretUiTypePolicy
{
    /** @var list<int> */
    public const array SECRET_UITYPE_IDS = [
        UiTypeId::PasswordInput->value,
        UiTypeId::EncryptedString->value,
    ];

    /** @var list<string> */
    public const array SECRET_UITYPE_NAMES = [
        'password',
        'password_input',
        'encrypted_string',
        'encrypted_text',
        'secret_input',
    ];

    public static function isSecretUiTypeId(?int $uitypeId): bool
    {
        return $uitypeId !== null && (UiTypeId::tryFrom($uitypeId)?->isSecret() ?? false);
    }

    public static function isSecretUiTypeName(?string $uitypeName): bool
    {
        if ($uitypeName === null || trim($uitypeName) === '') {
            return false;
        }
        $normalized = strtolower(trim($uitypeName));
        if (ctype_digit($normalized)) {
            return self::isSecretUiTypeId((int) $normalized);
        }

        return in_array($normalized, self::SECRET_UITYPE_NAMES, true);
    }

    public static function isSecretField(FieldMetadata $field): bool
    {
        return $field->isEncrypted || self::isSecretUiTypeName($field->uitypeName);
    }
}
