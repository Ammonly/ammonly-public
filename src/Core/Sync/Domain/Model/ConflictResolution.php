<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Synchronization Conflict Resolution Strategy Enum.
 *
 * Defines precedence policy when concurrent mutations occur across tiers.
 *
 * @package App\Core\Sync\Domain\Model
 */
enum ConflictResolution: string
{
    case WORKSPACE_WINS  = 'workspace_wins';
    case CMS_WINS        = 'cms_wins';
    case CRM_WINS        = 'crm_wins';
    case LAST_WRITE_WINS = 'last_write_wins';
}
