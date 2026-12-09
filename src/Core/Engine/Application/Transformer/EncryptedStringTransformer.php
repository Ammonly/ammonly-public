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

        $aad = FieldEncryptionService::buildFieldAad($field->moduleId, $field->fieldKey);

        return FieldEncryptionService::mask((string) $rawValue, 4, null, $aad);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        $stringVal = trim((string) $inputValue);
        if (str_starts_with($stringVal, '••••')) {
            return null;
        }
        if (FieldEncryptionService::isEncrypted($stringVal) || str_starts_with(strtolower($stringVal), 'enc:v')) {
            throw new \InvalidArgumentException('Raw ciphertext envelopes are forbidden in user input.');
        }

        $aad = FieldEncryptionService::buildFieldAad($field->moduleId, $field->fieldKey);

        return FieldEncryptionService::encryptPlaintext($stringVal, null, $aad);
    }
}
