<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Exception thrown when no active SMTP server configuration is available for mail delivery.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Exception
 */
final class SmtpConfigurationNotFoundException extends RuntimeException
{
    /**
     * Creates a new instance for missing active SMTP configuration.
     *
     * @param int|null $smtpId Optional SMTP server ID.
     * @return self New exception instance.
     */
    public static function forMissingConfiguration(?int $smtpId = null): self
    {
        if ($smtpId !== null && $smtpId > 0) {
            return new self(sprintf('SMTP server configuration with ID %d not found or inactive.', $smtpId));
        }

        return new self('No active default SMTP server configuration available.');
    }
}
