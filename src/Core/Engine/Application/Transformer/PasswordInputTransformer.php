<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Password\PasswordTimingEqualizer;

/**
 * Enterprise Password & Secret Input UiType Transformer.
 *
 * - Read: Returns masked presentation (••••••••) to prevent credential leakage.
 * - Write: Hashes `*_hash` fields with a fresh cryptographic Argon2id salt on every call
 *   (zero plaintext memoization) and encrypts non-hash secret inputs via AES-256-GCM.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class PasswordInputTransformer implements UiTypeTransformerInterface, ResettableCacheInterface
{
    /** @var list<string> */
    private const array SUPPORTED = ['password_input', 'password'];
    private const string MASKED = '••••••••';
    private const string ARGON2ID_FORMAT =
        '/^\$argon2id\$v=\d+\$m=\d+,t=\d+,p=\d+\$[A-Za-z0-9+\/]{16,}\$[A-Za-z0-9+\/]{32,}$/D';

    private readonly EncryptionServiceInterface $encryption;

    public function __construct(?EncryptionServiceInterface $encryption = null)
    {
        $this->encryption = $encryption ?? new AesGcmEncryptionService();
    }

    public static function resetMemoryState(): void
    {
        // Intentionally stateless: password hashing never retains plaintext or reuses salts in memory.
    }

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

        return self::MASKED;
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        $stringVal = $inputValue === null ? '' : (string) $inputValue;
        if ($stringVal === '' || $stringVal === self::MASKED) {
            return null;
        }

        if ($field->fieldKey === 'password_hash' || str_ends_with($field->fieldKey, '_hash')) {
            return $this->hashPasswordIfRequired($stringVal);
        }

        return $this->encryption->isEncrypted($stringVal)
            ? $stringVal
            : $this->encryption->encrypt($stringVal);
    }

    private function hashPasswordIfRequired(string $stringVal): string
    {
        $algo = PasswordTimingEqualizer::defaultAlgorithm();
        if ($this->isCompliantPreHashedValue($stringVal, $algo)) {
            return $stringVal;
        }

        return PasswordTimingEqualizer::hash($stringVal);
    }

    private function isCompliantPreHashedValue(string $candidate, string|int $algo): bool
    {
        $info = password_get_info($candidate);
        if ($info['algo'] === null || password_needs_rehash($candidate, $algo)) {
            return false;
        }

        if (defined('PASSWORD_ARGON2ID') && $algo === PASSWORD_ARGON2ID) {
            return preg_match(self::ARGON2ID_FORMAT, $candidate) === 1;
        }

        return true;
    }
}
