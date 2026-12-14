<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\Widget\Application\WidgetMapDataServiceInterface;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Discovers eligible widget data sources, system catalog widgets, and module field/filter schemas
 * across all 4 isolated tiers (`panel`, `helpdesk`, `crm`, `shop`).
 */
final readonly class WidgetCatalogDiscoveryService
{
    private const int DEFAULT_TILE_WIDTH = 4;
    private const int DEFAULT_TILE_HEIGHT = 4;
    private const array TIER_TELEMETRY_MODULES = ['logs_auth', 'logs_sessions', 'logs_audit_guest'];
    private const array USER_ONLY_WIDGETS = ['current_calendar_events', 'overdue_calendar_events'];

    /** @var list<string> */
    public const array USER_MODULES = WidgetCatalogDictionary::USER_MODULES;

    private WidgetModuleFieldInspector $fieldInspector;
    private string $tablePrefix;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        private PDO $pdo,
        private string $appProfile = 'admin',
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        private ?TranslatorInterface $translator = null,
        private ?WidgetMapDataServiceInterface $mapDataService = null,
        private ?PermissionGuard $guard = null,
        ?WidgetModuleFieldInspector $fieldInspector = null,
        ?string $tablePrefix = null,
        private string $locale = 'en',
    ) {
        $this->fieldInspector = $fieldInspector ?? new WidgetModuleFieldInspector();
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    public static function isUserModule(ModuleMetadata $module): bool
    {
        return WidgetCatalogDictionary::isUserModule($module);
    }

    public function resolveModuleLabel(ModuleMetadata $module, ?string $locale = null): string
    {
        $activeLocale = ($locale !== null && trim($locale) !== '') ? trim($locale) : $this->locale;

        return $this->translateModuleNameOrLabel($module, $activeLocale)
            ?? WidgetCatalogDictionary::resolveFallbackModuleLabel($module);
    }

    private function translateModuleNameOrLabel(ModuleMetadata $module, string $locale): ?string
    {
        if ($this->translator === null) {
            return null;
        }
        foreach ([$module->label, $module->name] as $text) {
            $trans = $this->translator->translate($text, [], 'menu', $locale);
            if ($trans !== $text && $trans !== '') {
                return $trans;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public function getAvailableSources(PermissionContext $context): array
    {
        if (!$context->isAuthenticated() || $this->guard === null) {
            return [];
        }

        $activeTier = $this->resolveEffectiveTier();
        $eligibleModules = [];
        $seenModuleIds = [];
        foreach ($this->metadataRepository->findAllActiveModules() as $module) {
            if (isset($seenModuleIds[$module->id])) {
                continue;
            }
            $seenModuleIds[$module->id] = true;
            if ($this->isModuleEligibleForWidgetSource($module, $context, $activeTier)) {
                $eligibleModules[] = $module;
            }
        }

        $filtersByModule = $this->fieldInspector->batchFormatModuleFilters(
            $this->pdo, $this->tablePrefix, $eligibleModules, $context, $this->metadataRepository, $this->guard
        );

        $sources = [];
        foreach ($eligibleModules as $module) {
            $sources[] = [
                'id' => $module->id, 'name' => $module->name, 'label' => $this->resolveModuleLabel($module),
                'icon' => $module->iconClass !== '' ? $module->iconClass : 'bi bi-boxes',
                'has_list' => $module->hasList, 'filters' => $filtersByModule[$module->id] ?? [],
            ];
        }
        $collator = class_exists(\Collator::class) ? new \Collator(\Locale::getDefault()) : null;
        usort($sources, static fn(array $a, array $b): int => $collator !== null
            ? ((int) $collator->compare($a['label'], $b['label']))
            : strcmp(mb_strtolower($a['label']), mb_strtolower($b['label'])));

        return $sources;
    }

    private function resolveEffectiveTier(): AppTier
    {
        if ($this->instanceContextManager !== null && $this->instanceContextManager->isRemote()) {
            return AppTier::from('crm');
        }

        return AppTier::tryFromProfile($this->appProfile)
            ?? AppTier::tryFromPrefix($this->tablePrefix)
            ?? AppTier::from('panel');
    }

    private function isModuleEligibleForWidgetSource(
        ModuleMetadata $module, PermissionContext $context, AppTier $activeTier
    ): bool {
        if (
            $module->name === 'dashboard'
            || $module->name === 'system_modules'
            || ($this->guard !== null && !$this->guard->canReadModule($module, $context))
        ) {
            return false;
        }
        if (in_array($module->name, self::TIER_TELEMETRY_MODULES, true)) {
            return true;
        }
        $isPanelSystemOnNonPanel = !$activeTier->isControlPlane() && (
            $module->isControlPlaneOnly
            || ($module->isPanelManaged && !str_starts_with($module->name, 'shop_'))
            || str_starts_with($module->name, 'system_')
            || str_starts_with($module->name, 'logs_')
        );
        $isUser = self::isUserModule($module);

        return $module->hasGrid && !$isPanelSystemOnNonPanel && match ($activeTier) {
            AppTier::from('panel')    => !$isUser && $module->isAvailableForHost(1),
            AppTier::from('crm')      => $isUser && ($module->isAvailableForHost(2) || $module->isAvailableForHost(3)),
            AppTier::from('helpdesk') => $module->isAvailableForHost(2),
            AppTier::from('shop')     => $module->isAvailableForHost(4),
            default             => $module->isAvailableForHost($activeTier->tierId())
                || ($isUser && $module->isAvailableForHost(3)),
        };
    }

    /** @return list<array<string, mixed>> */
    public function getCatalogWidgets(PermissionContext $context, ?string $targetModule = null): array
    {
        if (!$context->isAuthenticated() || $this->guard === null) {
            return [];
        }
        $activeTier = $this->resolveEffectiveTier();
        $widgetTable = $this->tablePrefix . 'core_widget_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $widgetTable);
        $extraCols = (isset($cols['target_tier']) ? ', `target_tier`' : '')
            . (isset($cols['allowed_modules']) ? ', `allowed_modules`' : '');
        $sql = "SELECT `id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`, "
            . "`min_w`, `max_w`, `min_h`, `max_h`, `description`, `default_params`{$extraCols} "
            . "FROM `{$widgetTable}` WHERE `is_active` = 1 AND `special_access` = 1 ORDER BY `id` ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $targetModuleWidgetIds = $this->resolveTargetModuleWidgetIds($targetModule);
        $catalog = [];
        foreach ($rows as $row) {
            $name = (string) $row['name'];
            $rowTargetTier = isset($row['target_tier']) ? (string) $row['target_tier'] : null;
            $defaultParams = $this->parseParamsArray($row['default_params'] ?? null);
            $allowedModules = $this->parseStringList($row['allowed_modules'] ?? null);
            if (
                $this->isCatalogWidgetExcluded($name, $activeTier, $rowTargetTier)
                || !$this->canReadSourceModuleForCatalogWidget($defaultParams, $context)
                || !$this->matchesTargetModule(
                    $targetModule, $defaultParams, $allowedModules, (int) $row['id'], $targetModuleWidgetIds
                )
            ) {
                continue;
            }
            $catalog[] = $this->buildCatalogWidgetItem($row, $name, $defaultParams, $allowedModules);
        }

        return $catalog;
    }

    /** @return list<int> */
    private function resolveTargetModuleWidgetIds(?string $targetModule): array
    {
        if ($targetModule === null || $targetModule === '' || $targetModule === 'dashboard') {
            return [];
        }
        try {
            $targetModObj = $this->metadataRepository->findModule($targetModule);
            $sql = "SELECT DISTINCT r.`widget_id` FROM `{$this->tablePrefix}core_relation_grid_records` r "
                . 'WHERE r.`module_id` = :mod_id';
            $relStmt = $this->pdo->prepare($sql);
            $relStmt->execute([':mod_id' => $targetModObj->id]);
            /** @var list<int|string> $relRows */
            $relRows = $relStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

            return array_map('intval', $relRows);
        } catch (Exception $e) {
            error_log('[GridWidgetManagement] findRelationRecords failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param array<string, mixed> $defaultParams
     * @param list<string> $allowedModules
     * @param list<int> $targetIds
     */
    private function matchesTargetModule(
        ?string $targetModule,
        array $defaultParams,
        array $allowedModules,
        int $widgetId,
        array $targetIds,
    ): bool {
        if (
            $targetModule === null
            || $targetModule === ''
            || $targetModule === 'dashboard'
            || in_array('*', $allowedModules, true)
            || in_array($targetModule, $allowedModules, true)
        ) {
            return true;
        }
        $srcModName = (string) ($defaultParams['source_module'] ?? $defaultParams['module'] ?? '');

        return ($srcModName === $targetModule) || in_array($widgetId, $targetIds, true);
    }

    private function isCatalogWidgetExcluded(string $name, AppTier $activeTier, ?string $targetTier = null): bool
    {
        $baseExcluded = [
            'custom_chart', 'custom_list', 'custom_map', 'custom_kpi',
            'virtual_table', 'physical_table', 'system_diagnostics', 'security_audit',
        ];
        $isCoreOrPrefixExcluded = str_starts_with($name, 'wdg_')
            || in_array($name, $baseExcluded, true)
            || (str_starts_with($name, 'admin_') && !$activeTier->isControlPlane())
            || (str_starts_with($name, 'lockout_') && !$activeTier->isControlPlane())
            || (str_starts_with($name, 'shop_') && !$activeTier->isStorefront())
            || (in_array($name, self::USER_ONLY_WIDGETS, true) && !$activeTier->hasCapability('crm'));
        if ($isCoreOrPrefixExcluded) {
            return true;
        }
        $parsedTarget = ($targetTier !== null && $targetTier !== '' && $targetTier !== 'all')
            ? AppTier::tryFromProfile($targetTier)
            : null;

        return $parsedTarget !== null && $parsedTarget !== $activeTier;
    }

    /** @param array<string, mixed> $defaultParams */
    private function canReadSourceModuleForCatalogWidget(array $defaultParams, PermissionContext $context): bool
    {
        $srcModName = (string) ($defaultParams['source_module'] ?? $defaultParams['module'] ?? '');
        if ($srcModName === '' || $this->guard === null) {
            return true;
        }
        try {
            return $this->guard->canReadModule($this->metadataRepository->findModule($srcModName), $context);
        } catch (Exception $e) {
            error_log('[GridWidgetManagement] canReadSourceModule check failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $defaultParams
     * @param list<string> $allowedModules
     * @return array<string, mixed>
     */
    private function buildCatalogWidgetItem(
        array $row,
        string $name,
        array $defaultParams,
        array $allowedModules,
    ): array {
        $srcMod = trim((string) ($defaultParams['source_module'] ?? $defaultParams['module'] ?? ''));
        $category = (string) $row['category'];
        $iconParam = trim((string) ($defaultParams['icon'] ?? ''));
        $icon = $iconParam !== '' ? $iconParam : WidgetCatalogDictionary::resolveCatalogWidgetIcon($name, $category);

        return [
            'id'                  => (int) $row['id'],
            'name'                => $name,
            'label'               => $this->translateAppText(
                $this->resolveCatalogWidgetLabel($name, (string) $row['label'])
            ),
            'category'            => $category,
            'source_module'       => $srcMod !== '' ? $srcMod : 'general',
            'source_module_label' => $this->resolveSourceGroupLabel($srcMod, $name),
            'allowed_modules'     => $allowedModules,
            'description'         => $this->translateAppText((string) ($row['description'] ?? '')),
            'icon'                => $icon,
            'default_w'           => (int) ($row['default_w'] ?? self::DEFAULT_TILE_WIDTH),
            'default_h'           => (int) ($row['default_h'] ?? self::DEFAULT_TILE_HEIGHT),
        ];
    }

    private function resolveSourceGroupLabel(string $srcMod, string $widgetName): string
    {
        if ($srcMod !== '') {
            try {
                return $this->resolveModuleLabel($this->metadataRepository->findModule($srcMod));
            } catch (Exception $e) {
                error_log('[WidgetCatalogDiscovery] Source label fallback: ' . $e->getMessage());
                return $this->translateAppText(WidgetCatalogDictionary::MODULE_TRANSLATIONS[$srcMod] ?? $srcMod);
            }
        }
        $fallback = match (true) {
            str_starts_with($widgetName, 'lockout_'), str_starts_with($widgetName, 'admin_auth')
                => 'Security & Authentication',
            str_starts_with($widgetName, 'shop_') => 'Storefront Analytics',
            default => 'General & Productivity',
        };

        return $this->translateAppText($fallback);
    }

    private function translateAppText(string $text): string
    {
        if ($text === '' || $this->translator === null) {
            return $text;
        }
        $translated = $this->translator->translate($text, [], 'app');

        return ($translated !== '' && $translated !== $text) ? $translated : $text;
    }

    /** @return array<string, mixed> */
    public function parseParamsArray(mixed $params): array
    {
        if (is_array($params)) {
            return $params;
        }
        $decoded = (is_string($params) && $params !== '') ? json_decode($params, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @return list<string> */
    private function parseStringList(mixed $raw): array
    {
        $decoded = $raw;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
        }
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', $decoded), static fn(string $v): bool => $v !== ''));
    }

    public function resolveCatalogWidgetLabel(string $name, string $fallback): string
    {
        return WidgetCatalogDictionary::resolveCatalogWidgetLabel($name, $fallback);
    }

    /**
     * @return array<string, mixed>
     * @throws PermissionDeniedException
     */
    public function getFieldsAndFilters(string $moduleName, PermissionContext $context): array
    {
        return $this->fieldInspector->getFieldsAndFilters(
            $moduleName, $context, $this->metadataRepository, $this->guard, $this->mapDataService
        );
    }
}
