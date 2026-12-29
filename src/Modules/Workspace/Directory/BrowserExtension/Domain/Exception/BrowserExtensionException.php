<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DomainException;

/**
 * Domain exception raised when browser extension pairing, quota, or cryptographic verification fails.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Domain\Exception
 */
final class BrowserExtensionException extends DomainException
{
    public static function quotaExceeded(int $maxDevices): self
    {
        return new self(sprintf('Maximum limit of %d paired browser extensions has been reached.', $maxDevices));
    }

    public static function invalidPairingKey(): self
    {
        return new self('Invalid pairing key or identifier provided for key derivation.');
    }

    public static function invalidOrigin(): self
    {
        return new self('Untrusted or malformed CRM origin URL.');
    }
}
