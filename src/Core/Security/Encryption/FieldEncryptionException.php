<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Encryption;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Dedicated exception thrown when cryptographic field encryption or decryption operations fail.
 *
 * @package App\Core\Security\Encryption
 */
final class FieldEncryptionException extends RuntimeException
{
}
