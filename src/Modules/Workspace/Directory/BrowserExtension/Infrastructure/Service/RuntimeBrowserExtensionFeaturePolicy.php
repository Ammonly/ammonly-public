<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Infrastructure\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Contract\BrowserExtensionFeaturePolicyInterface;
use PDO;

/**
 * Resolves `browser_extension.contacts_capture_enabled` from `c_core_settings_records` (default fail-open `true`
 * when seeded, fail-close `false` when explicitly disabled `0`).
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Infrastructure\Service
 */
final readonly class RuntimeBrowserExtensionFeaturePolicy implements BrowserExtensionFeaturePolicyInterface
{
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        string $tablePrefix = AppTier::PREFIX_WORKSPACE,
    ) {
        $this->tablePrefix = $tablePrefix !== '' ? $tablePrefix : AppTier::PREFIX_WORKSPACE;
    }

    /** {@inheritdoc} */
    public function isFeatureEnabled(): bool
    {
        if ($this->pdo === null) {
            return true;
        }
        $raw = strtolower(trim(RuntimeSettingResolver::getString(
            self::SETTING_KEY,
            $this->pdo,
            $this->tablePrefix,
            '1'
        )));

        return !in_array($raw, ['0', 'false', 'off', 'no'], true);
    }
}
