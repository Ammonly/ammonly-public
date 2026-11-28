<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Synchronization Direction Enum.
 *
 * Defines allowed replication pathways between CRM and Helpdesk tiers.
 *
 * @package App\Core\Sync\Domain\Model
 */
enum SyncDirection: string
{
    case CRM_TO_HELPDESK = 'crm_to_helpdesk';
    case HELPDESK_TO_CRM = 'helpdesk_to_crm';
    case BIDIRECTIONAL   = 'bidirectional';

    /**
     * Determines whether synchronization from CRM to Helpdesk is active.
     */
    public function allowsCrmToHelpdesk(): bool
    {
        return $this === self::CRM_TO_HELPDESK || $this === self::BIDIRECTIONAL;
    }

    /**
     * Determines whether synchronization from Helpdesk to CRM is active.
     */
    public function allowsHelpdeskToCrm(): bool
    {
        return $this === self::HELPDESK_TO_CRM || $this === self::BIDIRECTIONAL;
    }
}
