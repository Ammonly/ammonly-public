<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Supported parameter input types for declarative analytical reports.
 *
 * @package App\Core\AnalyticalReports\Domain\Model
 */
enum ReportParameterType: string
{
    case Date = 'date';
    case DateRange = 'date_range';
    case Entity = 'entity';
    case Location = 'location';
    case Status = 'status';
    case Picklist = 'picklist';
    case MultiPicklist = 'multi_picklist';
    case Text = 'text';
    case Number = 'number';
    case Boolean = 'boolean';
}
