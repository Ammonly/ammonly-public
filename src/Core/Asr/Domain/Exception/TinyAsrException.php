<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asr\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Domain and application exception for TinyASR local speech-to-text pack management and distribution.
 *
 * @package App\Core\Asr\Domain\Exception
 */
final class TinyAsrException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'TINYASR_ERROR',
        public readonly int $httpStatus = 400,
    ) {
        parent::__construct($message);
    }
}
