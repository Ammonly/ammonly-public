<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Access level enum for REST API methods.
 *
 * @package App\Core\Api\Domain\Model
 */
enum ApiAccessLevel: string
{
    case Public = 'public';
    case Authenticated = 'authenticated';
    case PanelOnly = 'panel_only';

    /**
     * Checks if access level requires authenticated identity.
     */
    public function requiresAuthentication(): bool
    {
        return $this !== self::Public;
    }

    /**
     * Checks if access level is strictly restricted to administrative tier.
     */
    public function isPanelOnly(): bool
    {
        return $this === self::PanelOnly;
    }
}
