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
        $moduleMeta = $this->findModuleMetadataForTier($clean, $targetTier);
        $metadataDecision = $moduleMeta !== null
            ? $this->resolveMetadataSupportDecision($moduleMeta, $clean, $targetTier)
            : null;
        if ($metadataDecision !== null) {
            return $metadataDecision;
        }

        $multiIds = BootstrapModuleCatalogConfig::resolveMultiTierIds($clean);
        if ($multiIds !== []) {
            return in_array($targetTier->tierId(), $multiIds, true);
        }

        return ($moduleMeta?->isPanelManaged() ?? false)
            || SqlModuleCatalogReader::isPanelManagedModule($clean, $this->pdo)
            || TierAccessPolicy::isModuleOperationalOnTier($targetTier, $clean, $this->pdo, AppTier::panel());
    }

    private function resolveMetadataSupportDecision(
        ModuleMetadata $moduleMeta,
        string $clean,
        AppTier $targetTier,
    ): ?bool {
        if ($moduleMeta->isControlPlaneOnly) {
            return false;
        }
        $isManaged = $moduleMeta->isPanelManaged() || SqlModuleCatalogReader::isPanelManagedModule($clean, $this->pdo);
        $hostIds = $this->extractNumericAllowedHosts($moduleMeta->allowedHosts);
        if ($hostIds !== [] && (!$isManaged || $this->hasWorkloadHostRestriction($hostIds))) {
            return in_array($targetTier->tierId(), $hostIds, true);
        }

        return $isManaged
            ? $this->resolveExplicitTierModulesDecision($moduleMeta, $targetTier)
            : ($moduleMeta->getTier() === $targetTier);
    }

    /**
     * @param list<int|string> $allowedHosts
     * @return list<int>
     */
    private function extractNumericAllowedHosts(array $allowedHosts): array
    {
        $ids = [];
        foreach ($allowedHosts as $host) {
            if (is_numeric($host)) {
                $ids[] = (int) $host;
            }
        }

        return $ids;
    }

    /**
     * @param list<int> $hostIds
     */
    private function hasWorkloadHostRestriction(array $hostIds): bool
    {
        return array_any(
            $hostIds,
            static fn(int $id): bool => !(AppTier::tryFromTierId($id)?->isControlPlane() ?? false)
        );
    }

    private function resolveExplicitTierModulesDecision(ModuleMetadata $moduleMeta, AppTier $targetTier): ?bool
    {
        $rawExplicit = $moduleMeta->assets['tier_modules'] ?? null;
        if (is_array($rawExplicit) && $rawExplicit !== []) {
            return array_key_exists($targetTier->value, $moduleMeta->tierModules);
        }

        return null;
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

    private function findModuleMetadataForTier(string $cleanName, AppTier $targetTier): ?ModuleMetadata
    {
        $scopedKey = SqlModuleCatalogReader::resolveScopedSystemKey($cleanName, $targetTier->value, $this->pdo);
        if ($scopedKey !== $cleanName) {
            $scopedMeta = $this->findModuleMetadata($scopedKey);
            if ($scopedMeta !== null) {
                return $scopedMeta;
            }
        }

        return $this->findModuleMetadata($cleanName);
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
