<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Service\BulkActionService;
use App\Core\Engine\Application\Service\CardViewConfigResolver;
use App\Core\Engine\Application\Service\RecordModuleContextBuilder;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RecordNavigationResult;
use App\Core\Grid\AlphabetFilterProvider;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Grid\GridRequest;
use App\Core\Grid\Widget\Application\Service\GridTabsQueryServiceInterface;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGateway;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Core\Instance\Domain\Exception\RemoteInstanceApiException;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;

/**
 * Resolves module metadata, grid context, record snapshots, and navigation states.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class CentralEngineContextResolver
{
    private GridTabsQueryServiceInterface $gridTabsQueryService;

    public function __construct(
        private UniversalCrudService $crudService,
        private RecordModuleContextBuilder $moduleContextBuilder,
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        private ?RemoteInstanceEngineGatewayInterface $remoteGateway = null,
        private ?BulkActionService $bulkActionService = null,
        ?GridTabsQueryServiceInterface $gridTabsQueryService = null,
    ) {
        $this->gridTabsQueryService = $gridTabsQueryService
            ?? EnginePresentationWiringFactory::createGridTabsQueryServiceFromCrud($this->crudService);
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchModuleContext(
        string $moduleName,
        PermissionContext $context,
        bool $requireWritable = false,
        ?string $level = null
    ): array {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $safeLevel = Support\RemoteCrudAccessGuard::normalizeEffectiveModuleLevel(
            $moduleName,
            $level,
            CrossTierBoundaryGuard::assertAndResolveLevel($level, $context)
        );
        $contextData = $this->moduleContextBuilder->buildModuleContext(
            $moduleName,
            $context,
            $requireWritable,
            $safeLevel
        );
        $activeInstance = $this->resolveRemoteInstance($safeLevel);
        if ($activeInstance !== null) {
            $remoteUsers = $this->resolveGateway($context)->fetchRemoteUsers($activeInstance);
            if (!empty($remoteUsers)) {
                $contextData['user_options'] = $remoteUsers;
            }
        }
        $contextData['bulk_edit_limit'] = $this->bulkActionService?->getBulkEditLimit() ?? 100;

        $levelResolver = $this->crudService->getSystemLevelResolver();
        $moduleObj = $contextData['module'] ?? null;
        $isScoped = ($moduleObj instanceof \App\Core\Engine\Domain\Model\ModuleMetadata && $moduleObj->isPanelManaged())
            || $levelResolver->isLevelScopedModule($moduleName);
        if ($isScoped) {
            $contextData['system_levels'] = $levelResolver->getAvailableLevels();
            $defaultLevel = AppTier::tryFromPrefix($levelResolver->resolvePrefix(''))?->folderName()
                ?? SystemLevelResolver::DEFAULT_LEVEL;
            $contextData['current_level'] = $safeLevel ?? $defaultLevel;
        }

        return $contextData;
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchGridContext(
        string $moduleName,
        ?int $filterId,
        PermissionContext $context,
        ?string $level = null
    ): array {
        $safeLevel   = CrossTierBoundaryGuard::assertAndResolveLevel($level, $context);
        $contextData = $this->fetchModuleContext($moduleName, $context, false, $safeLevel);
        $meta        = $this->crudService->getMetadataRepository();
        $module      = $contextData['module'];
        $fields      = $contextData['fields'];

        $contextData['grid_tabs']      = $this->gridTabsQueryService->getGridTabs($moduleName, $context, 'grid');
        $contextData['grid_relations'] = array_values(array_filter(
            $meta->findGridRelationsByModule($module->id),
            static fn($rel): bool => $rel->isVisibleToActor($context->actorUserId, $context->actorStructureIds)
        ));

        $contextData['module_filters'] = $meta->findModuleFilters($module->id, $context);
        $contextData['filter']         = $meta->findFilter($module->id, $filterId, $context->actorUserId);
        $fieldList = is_array($fields) ? $fields : [];
        if ($module instanceof \App\Core\Engine\Domain\Model\ModuleMetadata && $module->supportsCards()) {
            $contextData['card_config'] = (new CardViewConfigResolver())
                ->resolve($module, $contextData['filter'], $fieldList)
                ->toArray();
            $contextData['has_custom_cards'] = $contextData['filter']->cardConfig !== null;
        }

        $alphabetProvider = new AlphabetFilterProvider();
        $contextData['letter_filter_field'] = $alphabetProvider->resolveActiveLetterField(
            $contextData['filter'],
            $fieldList
        );
        $contextData['alphabet_by_locale'] = [
            'pl' => $alphabetProvider->getAlphabetForLocale('pl'),
            'en' => $alphabetProvider->getAlphabetForLocale('en'),
        ];

        $skipSyncFacets = $module instanceof \App\Core\Engine\Domain\Model\ModuleMetadata
            && in_array($module->defaultView, ['calendar', 'kanban'], true);
        if ($skipSyncFacets || $this->resolveRemoteInstance($safeLevel) !== null) {
            $contextData['faceted_filter_options'] = [];
        } elseif ($module->tableName !== null && $module->tableName !== '') {
            $contextData['faceted_filter_options'] = $meta->findFacetedFilterOptions($module, $fields, $context);
        } else {
            $provider = $this->crudService->getDataProviderRegistry()?->findProvider($moduleName);
            $contextData['faceted_filter_options'] = $provider !== null
                ? $provider->fetchFacetedFilterOptions($module, $context)
                : [];
        }

        return $contextData;
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchRecord(
        string $moduleName,
        int $id,
        PermissionContext $context,
        ?string $level = null
    ): array {
        $safeLevel = Support\RemoteCrudAccessGuard::guardModuleAndLevel(
            $this->crudService, $moduleName, $level, $context
        );
        $activeInstance = $this->resolveRemoteInstance($safeLevel);
        if ($activeInstance !== null) {
            Support\RemoteCrudAccessGuard::authorizeOperation($this->crudService, $moduleName, $context, 'read');
            $remoteRes = $this->fetchRemoteRecord($activeInstance, $moduleName, $id, $context);
            $rawRecord = $remoteRes['data']['record'] ?? $remoteRes['record'] ?? $remoteRes['data'] ?? $remoteRes;

            return is_array($rawRecord)
                ? $this->adaptRemoteRecordForWeb($moduleName, $rawRecord)
                : [];
        }

        return $this->crudService->read($moduleName, $id, $context, $safeLevel);
    }

    /**
     * A target tier that answers 404 has no such record (or does not serve the module), which is a missing record
     * for the caller, not a server error.
     *
     * @return array<mixed>
     */
    private function fetchRemoteRecord(
        UserInstance $instance,
        string $moduleName,
        int $id,
        ?PermissionContext $context = null,
    ): array {
        try {
            return $this->resolveGateway($context)->fetchRecord($instance, $moduleName, $id);
        } catch (RemoteInstanceApiException $e) {
            throw $e->getCode() === 404 ? RecordNotFoundException::forId($moduleName, $id) : $e;
        }
    }

    private const array STRUCTURED_JSON_WEB_UITYPES = [
        'fields_selector', 'reminder_builder', 'tree_select', 'tree_categories', 'hierarchical_tree',
        'multi_select', 'event_attendees', 'shared_emails', 'json_display', 'json', 'multi_image',
        'images_gallery', '6003', '6007', '6009', '6015', '7006', '7009', '8002', '8003',
    ];

    /**
     * Adapts a canonical REST `/api/v1/*` remote record snapshot back to local `crudService->read()` shape.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function adaptRemoteRecordForWeb(string $moduleName, array $record): array
    {
        $fieldMap = [];
        $richKeys = [];
        try {
            $meta = $this->crudService->getMetadataRepository();
            $mod = $meta->findModule($moduleName);
            foreach ($meta->findFields($mod->id) as $field) {
                if ($field instanceof FieldMetadata) {
                    $fieldMap[$field->fieldKey] = $field;
                    if (in_array($field->uitypeName, ['editor_fullscreen', 'editor', 'rich_text'], true)) {
                        $richKeys[$field->fieldKey] = true;
                    }
                }
            }
        } catch (Exception) {
            $fieldMap = [];
            $richKeys = [];
        }

        foreach ($record as $key => $val) {
            $field = $fieldMap[$key] ?? null;
            $record[$key] = $this->adaptRemoteFieldValue($key, $val, $field, $record, $richKeys);
            if (
                $field !== null
                && ($field->hasRelation() || $field->uitypeName === 'relation_polymorphic')
                && !isset($record[$key . '_label'])
                && isset($record[$key . '_display'])
                && is_string($record[$key . '_display'])
            ) {
                $record[$key . '_label'] = $record[$key . '_display'];
            }
        }

        return $record;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, bool>  $richKeys
     */
    private function adaptRemoteFieldValue(
        string $key,
        mixed $val,
        ?FieldMetadata $field,
        array $record,
        array $richKeys,
    ): mixed {
        if (is_string($val) && $val !== '' && str_contains($val, '<') && (isset($richKeys[$key]) || $richKeys === [])) {
            return HtmlSanitizerService::sanitizeRichText($val);
        }
        if ($field === null) {
            return $val;
        }
        $type = strtolower(trim($field->uitypeName));
        $disp = $record[$key . '_display'] ?? null;

        return match (true) {
            is_array($val) && $key !== 'structures' && in_array($type, self::STRUCTURED_JSON_WEB_UITYPES, true)
                => json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
            is_bool($val) && in_array($type, ['boolean_toggle', 'boolean', 'toggle', '5001'], true)
                => $val ? '1' : '0',
            is_string($val) && in_array($type, ['datetime_picker', 'datetime', '4002'], true)
                => (preg_replace('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})Z$/', '$1 $2', $val) ?? $val),
            (is_int($val) || is_float($val)) && in_array($type, ['currency_amount', 'currency', '3001'], true)
                => (is_string($disp) && preg_match('/^-?\d+(?:\.\d+)?$/', $disp) === 1)
                    ? $disp
                    : number_format((float) $val, 2, '.', ''),
            default => $val,
        };
    }

    public function fetchNavigation(
        string $moduleName,
        int $id,
        GridRequest $request,
        PermissionContext $context,
        ?int $filterId = null,
    ): RecordNavigationResult {
        $safeLevel = Support\RemoteCrudAccessGuard::guardModuleAndLevel(
            $this->crudService, $moduleName, $request->level, $context
        );
        $activeInstance = $this->resolveRemoteInstance($safeLevel);
        if ($activeInstance !== null) {
            Support\RemoteCrudAccessGuard::authorizeOperation($this->crudService, $moduleName, $context, 'read');
            $remoteRes = $this->resolveGateway($context)->fetchNavigation(
                $activeInstance,
                $moduleName,
                $id,
                $request,
                $filterId
            );
            $data = $remoteRes['data'] ?? $remoteRes;
            if (is_array($data)) {
                return RecordNavigationResult::fromArray($data);
            }
        }

        return $this->crudService->getNavigation($moduleName, $id, $request, $context, $filterId);
    }

    private function resolveRemoteInstance(?string $level = null): ?UserInstance
    {
        if ($this->instanceContextManager?->isRemote()) {
            $active = $this->instanceContextManager->getActiveInstance();
            if ($active !== null) {
                return $active;
            }
        }

        return SystemLevelResolver::resolveCrossTierInstance($level);
    }

    private function resolveGateway(?PermissionContext $context = null): RemoteInstanceEngineGatewayInterface
    {
        return Support\RemoteCrudAccessGuard::resolveGateway($this->remoteGateway, $context);
    }
}
