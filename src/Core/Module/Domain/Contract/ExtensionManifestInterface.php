<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Universal contract for installable extensions (CRUD/dynamic/log modules and template/language record packages).
 */
interface ExtensionManifestInterface
{
    /**
     * Unique machine identifier of the extension or record package.
     */
    public function getName(): string;

    /**
     * Extension type: 'crud', 'dynamic', 'log', 'template', or 'language'.
     */
    public function getType(): string;

    /**
     * Human-readable label for UI display.
     */
    public function getLabel(): string;

    /**
     * Semantic version string (e.g. '1.0.0').
     */
    public function getVersion(): string;

    /**
     * List of extension names this extension depends on.
     *
     * @return list<string>
     */
    public function getDependencies(): array;

    /**
     * List of profiles allowed to install this extension ('panel', 'helpdesk', 'crm', 'shop', or empty for all).
     *
     * @return list<string>
     */
    public function getAllowedProfiles(): array;
}
