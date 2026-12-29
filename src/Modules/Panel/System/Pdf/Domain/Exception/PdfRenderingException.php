<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;
use Throwable;

/**
 * Exception thrown when PDF document rendering fails.
 *
 * @package App\Modules\Panel\System\Pdf\Domain\Exception
 */
final class PdfRenderingException extends RuntimeException
{
    public static function chromiumNotAvailable(string $reason = ''): self
    {
        $suffix = $reason !== '' ? ' Reason: ' . $reason : '';
        return new self('Chromium binary is not available or executable.' . $suffix);
    }

    public static function renderingFailed(string $message, ?Throwable $previous = null): self
    {
        return new self('Failed to render PDF document: ' . $message, 0, $previous);
    }
}
