<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Policy contract evaluating whether the browser extension contact capture subsystem is enabled.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Domain\Contract
 */
interface BrowserExtensionFeaturePolicyInterface
{
    public const string SETTING_KEY = 'browser_extension.contacts_capture_enabled';
    public const string ACTION_CAPTURE = 'browser_extension_capture';
    public const string MODULE_CONTACTS = 'contacts';

    /**
     * Returns true only when the CRM tier setting `browser_extension.contacts_capture_enabled` is enabled.
     */
    public function isFeatureEnabled(): bool;
}
