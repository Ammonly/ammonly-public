<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Application\DTO\RecordViewResolveQuery;
use App\Core\RecordView\Application\Provider\EmbeddedCalendarRecordViewProvider;
use App\Core\RecordView\Application\Provider\EmbeddedKanbanRecordViewProvider;
use App\Core\RecordView\Application\Provider\Record360WorkspaceViewProvider;
use App\Core\RecordView\Domain\Contract\RecordViewProviderInterface;
use App\Core\RecordView\Domain\Model\RecordViewDefinition;
use App\Core\RecordView\Domain\Model\ResolvedRecordViewState;
use App\Core\RecordView\Domain\Repository\RecordViewRepositoryInterface;
use App\Core\RecordWidget\Domain\Model\RecordModuleLayoutConfig;
use App\Core\Sync\Application\Service\SyncConditionEvaluator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Panel\Automation\Workflows\Application\RecordView\WorkflowConfigurationRecordViewProvider;
use App\Modules\Panel\Identity\Access\Application\RecordView\AccessConfigurationRecordViewProvider;
use PDO;

/**
 * Orchestrates single-record view resolution, CBAC & visibility filtering, preset layout overrides,
 * and custom workspace provider hydration with strict `@views/` DB template path validation.
 *
 * @package App\Core\RecordView\Application\Service
 */
final readonly class RecordViewOrchestrator
{
    private const string SAFE_DB_TEMPLATE_PATTERN = '/^@views\/(?:[\w-]+\/)*[\w-]+\.twig$/';

    /**
     * Dedicated Panel (`p_`) builder/studio modules that retain specialized 8/12 configuration studios.
     */
    private const array PANEL_DEDICATED_STUDIO_MODULES = [
        'access', 'categories', 'layout_widgets', 'mail_templates', 'menu', 'modules', 'pages', 'pdf_templates',
        'picklists', 'profiles', 'cms_categories', 'cms_pages', 'structure', 'sync_profiles', 'system_access',
        'system_languages', 'system_menu', 'system_modules', 'system_picklists', 'system_profiles',
        'system_structure', 'system_tags', 'system_users', 'system_widgets', 'system_widgets_layout', 'tags',
        'users', 'widgets',
    ];

    /** @var array<string, RecordViewProviderInterface> */
    private array $providers;
    private SyncConditionEvaluator $conditionEvaluator;

    /**
     * @param iterable<RecordViewProviderInterface>|null $customProviders
     */
    public function __construct(
        private RecordViewRepositoryInterface $repository,
        private RecordViewPreferenceService $preferenceService,
        private PermissionGuard $guard,
        ?SyncConditionEvaluator $conditionEvaluator = null,
        ?iterable $customProviders = null,
        ?PDO $pdo = null,
        private ?string $defaultPrefix = null,
    ) {
        $this->conditionEvaluator = $conditionEvaluator ?? new SyncConditionEvaluator();

        $providerMap = [];
        $registered = $customProviders ?? [
            new WorkflowConfigurationRecordViewProvider(),
            new AccessConfigurationRecordViewProvider(),
            new EmbeddedKanbanRecordViewProvider(),
            new EmbeddedCalendarRecordViewProvider(),
            new Record360WorkspaceViewProvider($pdo, $this->guard, $defaultPrefix),
        ];
        foreach ($registered as $provider) {
            $providerMap[$provider->getProviderKey()] = $provider;
        }
        $this->providers = $providerMap;
    }

    /**
     * Resolves the active record view and adapts sections, widget layout, or custom workspace state.
     */
    public function resolve(RecordViewResolveQuery $query): ResolvedRecordViewState
    {
        $authorizedViews = $this->resolveAuthorizedViews(
            $query->moduleName,
            $query->record,
            $query->context,
            $query->tablePrefix,
            $query->level
        );
        $activeView = $this->preferenceService->resolveActiveView(
            $query->requestedViewSlug,
            $query->context->actorUserId,
            $query->moduleName,
            $authorizedViews,
            $query->tablePrefix
        );

        if ($activeView->isCustomWorkspace() && isset($this->providers[(string) $activeView->providerKey])) {
            $provider = $this->providers[(string) $activeView->providerKey];
            $tpl = $this->resolveSafeTemplatePath($activeView->templatePath, $provider);

            return new ResolvedRecordViewState(
                activeView: $activeView,
                availableViews: $authorizedViews,
                filteredSections: $query->sections,
                widgetsConfig: $query->baseWidgetsConfig,
                customTemplate: $tpl,
                customContext: $provider->buildViewContext(
                    $query->moduleName,
                    $query->recordId,
                    array_merge($query->record, [
                        '_record_view_config' => $activeView->config,
                        '_record_view_slug'   => $activeView->slug,
                    ]),
                    $query->context,
                    $query->level
                ),
                stylesheets: $provider->getStylesheets(),
                scripts: $provider->getScripts(),
            );
        }

        return new ResolvedRecordViewState(
            activeView: $activeView,
            availableViews: $authorizedViews,
            filteredSections: $this->filterSectionsForPreset($query->sections, $activeView),
            widgetsConfig: $this->applyPresetToWidgetsConfig($query->baseWidgetsConfig, $activeView),
        );
    }

    /**
     * Validates a DB-stored template override strictly against the `@views/*.twig` allowlist without `..`.
     */
    public static function isSafeDbTemplatePath(string $templatePath): bool
    {
        return !str_contains($templatePath, '..')
            && !str_contains($templatePath, "\0")
            && preg_match(self::SAFE_DB_TEMPLATE_PATTERN, $templatePath) === 1;
    }

    private function resolveSafeTemplatePath(?string $dbTemplatePath, RecordViewProviderInterface $provider): string
    {
        if ($dbTemplatePath !== null && self::isSafeDbTemplatePath($dbTemplatePath)) {
            return $dbTemplatePath;
        }

        return $provider->getTemplatePath();
    }

    /**
     * @param array<string, mixed> $record
     * @return list<RecordViewDefinition>
     */
    private function resolveAuthorizedViews(
        string $moduleName,
        array $record,
        PermissionContext $context,
        ?string $tablePrefix,
        ?string $level = null,
    ): array {
        if (!$context->isAuthenticated()) {
            return [RecordViewDefinition::createDefaultFallback($moduleName)];
        }

        $definitions = $this->repository->findActiveForModule($moduleName, $tablePrefix);
        $authorized = [];

        foreach ($definitions as $def) {
            if ($this->isDefinitionAuthorized($def, $moduleName, $record, $context)) {
                $authorized[] = $def;
            }
        }
        if ($authorized !== []) {
            return $authorized;
        }
        $hasRejectedOrDisabledRows = $definitions !== []
            || $this->repository->hasAnyDefinitionsForModule($moduleName, $tablePrefix);

        return [
            $hasRejectedOrDisabledRows
                ? RecordViewDefinition::createDefaultFallback($moduleName)
                : $this->resolveImplicitDefaultView($moduleName, $context, $tablePrefix, $level),
        ];
    }

    private function resolveImplicitDefaultView(
        string $moduleName,
        PermissionContext $context,
        ?string $tablePrefix,
        ?string $level,
    ): RecordViewDefinition {
        $prefix = $this->resolveEffectivePrefix($context, $tablePrefix, $level);
        $tier = AppTier::tryFromPrefix($prefix);
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        $isControlPlane = ($tier !== null && $tier->isControlPlane())
            || ($actorTier !== null && $actorTier->isControlPlane());
        $cleanMod = strtolower(trim($moduleName));
        if (
            $isControlPlane
            && in_array($cleanMod, ['system_access', 'access'], true)
            && isset($this->providers[AccessConfigurationRecordViewProvider::PROVIDER_KEY])
        ) {
            return new RecordViewDefinition(
                id: 0,
                viewCode: 'ACC_CONFIGURATION',
                targetModule: $moduleName,
                slug: 'configuration',
                label: 'Access Rules View',
                iconClass: 'bi bi-shield-lock-fill',
                viewKind: RecordViewDefinition::KIND_CUSTOM,
                providerKey: AccessConfigurationRecordViewProvider::PROVIDER_KEY,
                isDefault: true,
            );
        }
        $isPanelStudio = $isControlPlane && in_array($cleanMod, self::PANEL_DEDICATED_STUDIO_MODULES, true);
        $useFallback = !isset($this->providers[Record360WorkspaceViewProvider::PROVIDER_KEY])
            || ($tier !== null && $tier->hasCapability('cms'))
            || $isPanelStudio;

        return $useFallback
            ? RecordViewDefinition::createDefaultFallback($moduleName)
            : RecordViewDefinition::createDefault360Workspace($moduleName);
    }

    private function resolveEffectivePrefix(
        PermissionContext $context,
        ?string $tablePrefix,
        ?string $level,
    ): string {
        $levelTier = AppTier::tryFromProfile(strtolower(trim((string) $level)));
        if ($levelTier !== null) {
            return $levelTier->prefix();
        }
        $trimmedPfx = trim((string) $tablePrefix);
        if (TierRegistry::isValidPrefix($trimmedPfx)) {
            return $trimmedPfx;
        }
        $actorPrefix = AppTier::tryFromTierId($context->actorTierId)?->prefix();
        $defPfx = trim((string) $this->defaultPrefix);

        return $actorPrefix ?? (TierRegistry::isValidPrefix($defPfx) ? $defPfx : AppTier::panel()->prefix());
    }

    /**
     * @param array<string, mixed> $record
     */
    private function isDefinitionAuthorized(
        RecordViewDefinition $def,
        string $moduleName,
        array $record,
        PermissionContext $context,
    ): bool {
        if ($def->requiredAction !== null && !$this->guard->canAction($context, $def->requiredAction, $moduleName)) {
            return false;
        }
        if ($def->templatePath !== null && !self::isSafeDbTemplatePath($def->templatePath)) {
            return false;
        }
        $visAllowed = (new \App\Core\Security\Tier\Policy\VisibilityAccessEvaluator(null, $this->guard))
            ->canViewEntity([
                'view_access'         => $def->viewAccess,
                'allowed_profile_ids' => $def->allowedProfileIds,
                'allowed_access_ids'  => $def->allowedAccessIds,
            ], [], $context);

        return $visAllowed
            && $this->conditionEvaluator->evaluate($record, $def->visibilityConditions)
            && (!$def->isCustomWorkspace() || isset($this->providers[(string) $def->providerKey]));
    }

    /**
     * @param array<int, mixed> $sections
     * @return array<int, mixed>
     */
    private function filterSectionsForPreset(array $sections, RecordViewDefinition $view): array
    {
        $allowed = $view->getVisibleSections();
        if ($allowed === null || $sections === []) {
            return $sections;
        }

        $filtered = [];
        foreach ($sections as $sec) {
            $key = $this->extractSectionKey($sec);
            $id = $this->extractSectionId($sec);
            if (($key !== '' && in_array($key, $allowed, true)) || ($id !== '' && in_array($id, $allowed, true))) {
                $filtered[] = $sec;
            }
        }

        return $filtered !== [] ? $filtered : $sections;
    }

    private function applyPresetToWidgetsConfig(
        RecordModuleLayoutConfig $base,
        RecordViewDefinition $view,
    ): RecordModuleLayoutConfig {
        $hidden = array_values(array_unique(array_merge($base->hiddenWidgets, $view->getHiddenWidgets())));
        $overrides = $view->getLayoutOverrides();
        if ($overrides !== []) {
            $hidden = array_values(array_diff($hidden, array_keys($overrides)));
        }
        $layout = array_merge($base->layout, $overrides);
        $hideTabs = $view->getHideTabHeadersOverride() ?? $base->hideTabHeaders;

        return new RecordModuleLayoutConfig(
            moduleName: $base->moduleName,
            hiddenWidgets: $hidden,
            layout: $layout,
            hideTabHeaders: $hideTabs,
        );
    }

    private function extractSectionKey(mixed $sec): string
    {
        if (is_array($sec)) {
            return strtolower(trim((string) ($sec['name'] ?? $sec['key'] ?? '')));
        }
        if (is_object($sec) && isset($sec->name)) {
            return strtolower(trim((string) $sec->name));
        }

        return '';
    }

    private function extractSectionId(mixed $sec): string
    {
        if (is_array($sec) && isset($sec['id'])) {
            return (string) $sec['id'];
        }
        if (is_object($sec) && isset($sec->id)) {
            return (string) $sec->id;
        }

        return '';
    }
}
