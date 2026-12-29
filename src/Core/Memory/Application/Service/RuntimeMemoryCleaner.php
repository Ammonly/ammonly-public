<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Memory\Application\Service;

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Deterministic runtime memory cleaner releasing static caches, transient buffers,
 * cyclic object graphs, and unused Zend Memory Manager slabs without autoloading unloaded classes.
 */
final class RuntimeMemoryCleaner
{
    /**
     * Canonical FQCN catalog of core classes holding static state.
     * Checked strictly via class_exists($fqcn, false) so unloaded classes are never autoloaded.
     *
     * @var list<string>
     */
    private const array KNOWN_STATIC_HOLDERS = [
        'App\\Core\\Api\\ApiClient',
        'App\\Core\\Api\\Application\\Service\\EngineModuleTierGuard',
        'App\\Core\\Asset\\YiiAssetManager',
        'App\\Core\\Bootstrap\\Configurator\\CoreEnvironmentInitializer',
        'App\\Core\\Bootstrap\\Configurator\\ModuleDiRegistry',
        'App\\Core\\Bootstrap\\Configurator\\SecurityAndTemplateConfigurator',
        'App\\Core\\Bootstrap\\Dispatcher\\DomainDispatcherRegistry',
        'App\\Core\\Database\\FallbackPdoResolver',
        'App\\Core\\Diagnostics\\RequestTimingCollector',
        'App\\Core\\Engine\\Application\\Persistence\\CoOwnerSnapshotColumn',
        'App\\Core\\Engine\\Application\\Persistence\\RecordSnapshotResolver',
        'App\\Core\\Engine\\Application\\Query\\Clause\\Filter\\CoOwnerClauseBuilder',
        'App\\Core\\Engine\\Application\\Query\\RelationResolver',
        'App\\Core\\Engine\\Application\\Security\\PermissionContextFactory',
        'App\\Core\\Engine\\Application\\Service\\BulkActionSqlExecutor',
        'App\\Core\\Engine\\Application\\Service\\HtmxEngineExtendedActionGateway',
        'App\\Core\\Engine\\Application\\Service\\NestedSetBatchDeferralContext',
        'App\\Core\\Engine\\Application\\Service\\PolymorphicRelationLabelResolver',
        'App\\Core\\Engine\\Application\\Service\\PostPersistActionRegistry',
        'App\\Core\\Engine\\Application\\Service\\Relation\\RelationMmLinkHookRegistry',
        'App\\Core\\Engine\\Application\\Service\\UniversalCrudService',
        'App\\Core\\Engine\\Application\\Service\\UniversalRecordEnricher',
        'App\\Core\\Event\\RecordEventListenerRegistry',
        'App\\Core\\Engine\\Application\\Transformer\\PasswordInputTransformer',
        'App\\Core\\Engine\\Domain\\Model\\ModuleMetadata',
        'App\\Core\\Engine\\Domain\\Model\\Support\\FieldUiConfiguration',
        'App\\Core\\Engine\\Infrastructure\\Cache\\CachedMetadataRepository',
        'App\\Core\\Engine\\Infrastructure\\Metadata\\BootstrapModuleCatalogConfig',
        'App\\Core\\Engine\\Infrastructure\\Metadata\\SqlModuleCatalogReader',
        'App\\Core\\Engine\\Infrastructure\\Metadata\\SqlModuleTierInspector',
        'App\\Core\\Engine\\Infrastructure\\Metadata\\SqlNumberingPrefixRepository',
        'App\\Core\\Engine\\Infrastructure\\Metadata\\SqlPicklistSemanticsRepository',
        'App\\Core\\Engine\\Infrastructure\\Metadata\\SqlRelationCatalogReader',
        'App\\Core\\Engine\\Infrastructure\\Repository\\CoOwnerTableResolver',
        'App\\Core\\Engine\\Infrastructure\\Repository\\SqlConversionMappingRepository',
        'App\\Core\\Engine\\Infrastructure\\Repository\\SqlAuditRepository',
        'App\\Core\\Engine\\Infrastructure\\Repository\\SqlAuditTimelineReader',
        'App\\Core\\Engine\\Infrastructure\\Repository\\SqlFacetedOptionsResolver',
        'App\\Core\\Engine\\Infrastructure\\Repository\\SqlLineItemRecordRepository',
        'App\\Core\\Engine\\Infrastructure\\Repository\\SqlPicklistValueRepository',
        'App\\Core\\Engine\\Infrastructure\\Schema\\SqlTableSchemaHelper',
        'App\\Core\\Engine\\Presentation\\Api\\CentralEngineCrudApiController',
        'App\\Core\\Engine\\Presentation\\Api\\Support\\TimelineFieldLabelResolver',
        'App\\Core\\Grid\\Widget\\Application\\Service\\WidgetAggregationQueryBuilder',
        'App\\Core\\Installer\\Service\\InitialUserProvisioner',
        'App\\Core\\Installer\\Service\\InitialUserTableWriter',
        'App\\Core\\Installer\\Service\\SqlDatasetImporter',
        'App\\Core\\Installer\\Service\\TierCatalogTableSyncHelper',
        'App\\Core\\Installer\\Service\\TierInstallCatalog',
        'App\\Core\\Installer\\Service\\TierPhysicalTableSynchronizer',
        'App\\Core\\Mail\\Infrastructure\\Repository\\SqlSystemMailTemplateRepository',
        'App\\Core\\Module\\Application\\Service\\ExtensionPackageCatalogLoader',
        'App\\Core\\Module\\Application\\Service\\ModuleManifestLoader',
        'App\\Core\\ModuleBuilder\\Domain\\Service\\UiTypeMetadataCatalog',
        'App\\Core\\ModuleBuilder\\Infrastructure\\Repository\\SqlUiTypeCatalogLoader',
        'App\\Core\\Process\\Infrastructure\\Repository\\SqlProcessMetadataRepository',
        'App\\Core\\RecordView\\Infrastructure\\Repository\\SqlRecordViewRepository',
        'App\\Core\\Router\\AppRouterFactory',
        'App\\Core\\Security\\Http\\WebRouteRateLimiter',
        'App\\Core\\Security\\Mfa\\MfaTicketService',
        'App\\Core\\Security\\Sanitizer\\HtmlSanitizerService',
        'App\\Core\\Settings\\Infrastructure\\Service\\RuntimeSettingResolver',
        'App\\Core\\Sync\\Application\\Service\\SyncExecutionContext',
        'App\\Core\\Sync\\Infrastructure\\Repository\\SqlDeclarativeSyncProfileReader',
        'App\\Core\\Sync\\Infrastructure\\Repository\\SyncTierTableResolver',
        'App\\Core\\Template\\Application\\Service\\Enricher\\TemplateLineItemsEnricher',
        'App\\Core\\Theme\\Domain\\Contract\\UiPreferencesContract',
        'App\\Core\\Tier\\Application\\Service\\ClusterPeerKeyStore',
        'App\\Core\\Time\\Infrastructure\\Service\\NtpTimeSyncService',
        'App\\Core\\Translation\\Application\\Service\\JsTranslationCatalogBuilder',
        'App\\Core\\Translation\\Infrastructure\\Repository\\SqlLanguageRepository',
        'App\\Core\\Translation\\Infrastructure\\Storage\\SafeTranslationFileStorage',
        'App\\Modules\\Panel\\Identity\\Administrator\\Infrastructure\\Repository\\SqlAdministratorRepository',
        'App\\Modules\\Panel\\Automation\\Queue\\Application\\Handler\\BulkActionJobHandler',
        'App\\Modules\\Panel\\Automation\\Integrations\\Infrastructure\\Provider\\DnsSpfDkimProvider',
        'App\\Modules\\Panel\\System\\Menu\\Infrastructure\\Repository\\SqlMenuRepository',
        'App\\Modules\\Panel\\Finance\\Currencies\\Infrastructure\\Repository\\SqlCurrencyRepository',
        'App\\Modules\\Panel\\System\\Pdf\\Infrastructure\\Repository\\SqlPdfMetadataLookupRepository',
        'App\\Modules\\Panel\\Finance\\Taxes\\Infrastructure\\Repository\\SqlTaxGroupRepository',
        'App\\Modules\\Panel\\Finance\\Taxes\\Infrastructure\\Repository\\SqlTaxRateRepository',
        'App\\Modules\\Panel\\Identity\\Profiles\\Application\\Service\\ProfileMatrixCompiler',
        'App\\Modules\\Panel\\Identity\\Profiles\\Infrastructure\\Repository\\SqlProfileActionPermissionRepository',
        'App\\Modules\\Panel\\Identity\\Profiles\\Infrastructure\\Repository\\SqlProfilePermissionRepository',
        'App\\Modules\\Cms\\Start\\Settings\\Presentation\\Dispatcher\\CmsApiRouteDispatcher',
        'App\\Modules\\Workspace\\Start\\LineItems\\Application\\Service\\LineItemCatalogProvider',
        'App\\Modules\\Workspace\\Desk\\Emails\\Application\\Service\\WebmailCircuitBreakerService',
        'App\\Modules\\Panel\\Identity\\Structure\\Application\\Service\\OrganizationDomainService',
        'App\\Modules\\Panel\\Identity\\Structure\\Infrastructure\\Repository\\SqlStructureMembershipRepository',
        'App\\Modules\\Panel\\Identity\\Structure\\Infrastructure\\Repository\\SqlStructureRepository',
        'App\\Modules\\Workspace\\Start\\Users\\Application\\Service\\UserImpersonationService',
        'App\\Modules\\Workspace\\Start\\Users\\Infrastructure\\Repository\\SqlUserColumnCapabilityInspector',
        'App\\Modules\\Workspace\\Start\\Users\\Infrastructure\\Repository\\SqlUserRepository',
        'App\\Shared\\Infrastructure\\Config\\ApiAuthConfigLoader',
        'App\\Shared\\Infrastructure\\Config\\InstallerConfigLoader',
        'App\\Shared\\Infrastructure\\Config\\InstanceConfigPaths',
    ];

    /**
     * Releases all registered and loaded static caches, runs cycle GC, and reclaims Zend MM caches.
     *
     * @param bool $resetPeakUsage Whether to reset PHP peak memory watermark after cleanup.
     * @return array{reset_classes: int, callbacks_run: int, collected_cycles: int, reclaimed_bytes: int}
     */
    public static function collectAndReset(bool $resetPeakUsage = false): array
    {
        $resetCount = self::resetStaticHolders();
        $callbacksRun = self::runRegisteredCallbacks();

        $collectedCycles = gc_enabled() ? gc_collect_cycles() : 0;
        $reclaimedBytes = gc_mem_caches();

        if ($resetPeakUsage) {
            memory_reset_peak_usage();
        }

        return [
            'reset_classes'    => $resetCount,
            'callbacks_run'    => $callbacksRun,
            'collected_cycles' => $collectedCycles,
            'reclaimed_bytes'  => $reclaimedBytes,
        ];
    }

    /**
     * Runs only garbage collection and Zend slab reclamation without wiping static caches.
     *
     * @return array{collected_cycles: int, reclaimed_bytes: int}
     */
    public static function reclaimUnusedHeap(): array
    {
        $collectedCycles = gc_enabled() ? gc_collect_cycles() : 0;
        $reclaimedBytes = gc_mem_caches();

        return [
            'collected_cycles' => $collectedCycles,
            'reclaimed_bytes'  => $reclaimedBytes,
        ];
    }

    private static function resetStaticHolders(): int
    {
        $candidates = [];
        foreach (RuntimeMemoryRegistry::drainClasses() as $dirtyClass) {
            $candidates[$dirtyClass] = true;
        }
        foreach (self::KNOWN_STATIC_HOLDERS as $knownClass) {
            if (class_exists($knownClass, false)) {
                $candidates[$knownClass] = true;
            }
        }

        $resetCount = 0;
        foreach (array_keys($candidates) as $className) {
            if (!class_exists($className, false)) {
                continue;
            }
            if (is_subclass_of($className, ResettableCacheInterface::class)) {
                $className::resetMemoryState();
                $resetCount++;
            } elseif (self::invokeStaticFallbackReset($className)) {
                $resetCount++;
            }
        }

        return $resetCount;
    }

    /**
     * Invokes a zero-argument public static reset/clearCache fallback on loaded static holders.
     */
    private static function invokeStaticFallbackReset(string $className): bool
    {
        $fallbackMethods = [
            'resetMemoryState',
            'reset',
            'resetCache',
            'clearCache',
            'clearMemoryCache',
            'clearRuntimeCache',
        ];
        foreach ($fallbackMethods as $methodName) {
            if (!method_exists($className, $methodName)) {
                continue;
            }
            $ref = new \ReflectionMethod($className, $methodName);
            if ($ref->isPublic() && $ref->isStatic() && $ref->getNumberOfRequiredParameters() === 0) {
                $ref->invoke(null);
                return true;
            }
        }

        return false;
    }

    private static function runRegisteredCallbacks(): int
    {
        $callbacks = RuntimeMemoryRegistry::drainCallbacks();
        $executed = 0;
        foreach ($callbacks as $callback) {
            $callback();
            $executed++;
        }

        return $executed;
    }
}
