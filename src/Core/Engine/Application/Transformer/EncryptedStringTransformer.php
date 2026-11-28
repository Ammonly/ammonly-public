<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Security\Encryption\FieldEncryptionService;

/**
 * Enterprise Field-Level Encrypted String UiType Transformer.
 *
 * Handles UiType: encrypted_string (1030).
 * - Read: Returns masked presentation (••••••••1234) for safe DataGrid/Detail rendering.
 * - Write: Transparently encrypts plaintext input using authenticated AES-256-GCM before DB write.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final readonly class EncryptedStringTransformer implements UiTypeTransformerInterface
{
    private const array SUPPORTED = ['encrypted_string', 'encrypted', '1030'];

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED, true);
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        $stringVal = (string) $rawValue;

        return FieldEncryptionService::mask($stringVal, 4);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        $stringVal = trim((string) $inputValue);
        if (str_starts_with($stringVal, '••••')) {
            // Unchanged masked value submitted in form
            return null;
        }

        return FieldEncryptionService::encrypt($stringVal);
    }
}
