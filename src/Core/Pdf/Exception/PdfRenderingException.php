<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Pdf\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;
use Throwable;

/**
 * Thrown when low-level PDF rendering, driver execution, or binary assembly fails.
 *
 * @package App\Core\Pdf\Exception
 */
final class PdfRenderingException extends RuntimeException
{
    public static function forDriverFailure(string $driverName, string $message, ?Throwable $previous = null): self
    {
        return new self(
            sprintf('PDF rendering driver "%s" execution failed: %s', $driverName, $message),
            0,
            $previous
        );
    }

    public static function forTimeout(string $driverName, int $timeoutSeconds): self
    {
        return new self(
            sprintf('PDF rendering driver "%s" timed out after %d seconds.', $driverName, $timeoutSeconds)
        );
    }
}
