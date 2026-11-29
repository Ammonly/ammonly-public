<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Thrown when a requested analytical report key is not registered or not available in the active tier.
 *
 * @package App\Core\AnalyticalReports\Domain\Exception
 */
final class AnalyticalReportNotFoundException extends AnalyticalReportException
{
    public static function forKey(string $reportKey): self
    {
        return new self(sprintf('Analytical report "%s" was not found.', $reportKey));
    }
}
