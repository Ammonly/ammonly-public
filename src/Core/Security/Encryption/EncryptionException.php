<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Encryption;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Enterprise Encryption and Decryption Failure Exception.
 *
 * Thrown when symmetric encryption, payload unpacking, or authenticated decryption fails.
 *
 * @package App\Core\Security\Encryption
 */
final class EncryptionException extends RuntimeException
{
    /**
     * Creates an exception for encryption failure.
     *
     * @param string $reason Failure explanation.
     * @return self New exception instance.
     */
    public static function forEncryptionFailure(string $reason = 'Encryption operation failed.'): self
    {
        return new self($reason);
    }

    /**
     * Creates an exception for decryption authentication mismatch or corruption.
     *
     * @param string $reason Failure explanation.
     * @return self New exception instance.
     */
    public static function forDecryptionFailure(
        string $reason = 'Decryption failed: integrity authentication tag mismatch or corrupted key.'
    ): self {
        return new self($reason);
    }
}
