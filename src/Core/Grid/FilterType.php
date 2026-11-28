<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Filter Type Enum for DataGrid Columns.
 *
 * Defines the UI control used in table column header filters.
 *
 * @package App\Core\Grid
 */
enum FilterType: string
{
    case TEXT = 'text';
    case SELECT = 'select';
    case AUTOCOMPLETE = 'autocomplete';
}
