<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Synchronization Direction Enum.
 *
 * Defines allowed replication pathways between Workspace and CMS tiers.
 *
 * @package App\Core\Sync\Domain\Model
 */
enum SyncDirection: string
{
    case WORKSPACE_TO_CMS = 'workspace_to_cms';
    case CMS_TO_WORKSPACE = 'cms_to_workspace';
    case BIDIRECTIONAL    = 'bidirectional';

    /**
     * Determines whether synchronization from Workspace to CMS is active.
     */
    public function allowsWorkspaceToCms(): bool
    {
        return $this === self::WORKSPACE_TO_CMS || $this === self::BIDIRECTIONAL;
    }

    /**
     * Determines whether synchronization from CMS to Workspace is active.
     */
    public function allowsCmsToWorkspace(): bool
    {
        return $this === self::CMS_TO_WORKSPACE || $this === self::BIDIRECTIONAL;
    }
}
