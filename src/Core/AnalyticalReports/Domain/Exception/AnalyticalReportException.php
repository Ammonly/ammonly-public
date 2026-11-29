<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DomainException;

/**
 * Base domain exception for analytical report definition, parameter validation, or execution errors.
 *
 * @package App\Core\AnalyticalReports\Domain\Exception
 */
class AnalyticalReportException extends DomainException
{
}
