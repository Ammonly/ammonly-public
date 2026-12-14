<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Resolves the effective managed tier for a Panel module view or mutation.
 *
 * When the active session tier is unsupported by the target module (e.g. a single-tier Panel module
 * or a module whose `allowed_hosts` excludes the session tier), automatically switches the Panel
 * session tier back to `panel` and queues a standard bottom-right toast notification.
 *
 * @package App\Core\Tier\Application\Service
 */
final readonly class EffectiveModuleTierResolver
{
    public const string TOAST_KEY_SWITCHED = 'tier_switched_toast';
    public const string TOAST_KEY_FALLBACK_PANEL = 'tier_fallback_panel_toast';

    public function __construct(
        private AdminTierContextServiceInterface $tierContext,
        private ?MetadataRepositoryInterface $metadataRepository = null,
        private ?PDO $pdo = null,
    ) {
    }

    /**
     * Checks whether `$moduleName` supports management in `$targetTier` from Panel.
     */
    public function supportsManagedTier(string $moduleName, AppTier $targetTier): bool
    {
        if ($targetTier->isControlPlane()) {
            return true;
        }
        $clean = $this->normalizeModuleSlug($moduleName);
        if ($clean === '' || SqlModuleCatalogReader::isControlPlaneOnlyModule($clean, $this->pdo)) {
            return false;
        }

        return $this->evaluateCatalogTierSupport($clean, $targetTier);
    }

    private function evaluateCatalogTierSupport(string $clean, AppTier $targetTier): bool
    {
        $metadataDecision = $this->resolveMetadataSupportDecision($clean, $targetTier);
        if ($metadataDecision !== null) {
            return $metadataDecision;
        }

        $multiIds = BootstrapModuleCatalogConfig::resolveMultiTierIds($clean);
        if ($multiIds !== []) {
            return in_array($targetTier->tierId(), $multiIds, true);
        }

        return SqlModuleCatalogReader::isPanelManagedModule($clean, $this->pdo)
            || TierAccessPolicy::isModuleOperationalOnTier($targetTier, $clean, $this->pdo, AppTier::panel());
    }

    private function resolveMetadataSupportDecision(string $clean, AppTier $targetTier): ?bool
    {
        $moduleMeta = $this->findModuleMetadata($clean);
        if ($moduleMeta === null) {
            return null;
        }
        if ($moduleMeta->allowedHosts !== []) {
            return in_array($targetTier->tierId(), $moduleMeta->allowedHosts, true);
        }
        $isManaged = $moduleMeta->isPanelManaged() || SqlModuleCatalogReader::isPanelManagedModule($clean, $this->pdo);

        return $isManaged ? null : ($moduleMeta->getTier() === $targetTier);
    }

    /**
     * Enforces module-tier compatibility on the Panel session, resetting to `panel` with a toast when unsupported.
     */
    public function enforceForPanelModule(string $moduleName, ?string $explicitOverride = null): AppTier
    {
        if ($explicitOverride !== null && trim($explicitOverride) !== '') {
            $explicit = AppTier::tryFromProfile(trim($explicitOverride));
            if ($explicit !== null && $this->supportsManagedTier($moduleName, $explicit)) {
                $this->tierContext->setActiveTier($explicit);

                return $explicit;
            }
        }

        $current = $this->tierContext->getActiveTier();
        if ($current->isControlPlane() || $this->supportsManagedTier($moduleName, $current)) {
            return $current;
        }

        $panel = AppTier::panel();
        $this->tierContext->setActiveTier($panel);
        $this->tierContext->queueTierToast(
            self::TOAST_KEY_FALLBACK_PANEL,
            'info',
            ['tier' => $panel->displayName(), 'previous_tier' => $current->displayName()]
        );

        return $panel;
    }

    private function findModuleMetadata(string $cleanName): ?ModuleMetadata
    {
        if ($this->metadataRepository === null) {
            return null;
        }
        try {
            return $this->metadataRepository->findModule($cleanName);
        } catch (\App\Core\Engine\Domain\Exception\ModuleNotFoundException | \RuntimeException $e) {
            unset($e);

            return null;
        }
    }

    private function normalizeModuleSlug(string $moduleName): string
    {
        $clean = strtolower(trim($moduleName));
        if (str_contains($clean, '.')) {
            $clean = substr($clean, (int) strpos($clean, '.') + 1);
        }

        return $clean;
    }
}
