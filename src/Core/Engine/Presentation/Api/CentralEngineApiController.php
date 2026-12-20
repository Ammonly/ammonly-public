<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Action\Application\Service\ActionRegistryService;
use App\Core\Api\Application\Service\EngineModuleTierGuard;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Service\BulkActionService;
use App\Core\Engine\Application\Service\Contract\EngineCrudApiInterface;
use App\Core\Engine\Application\Service\HierarchyService;
use App\Core\Engine\Application\Service\HtmxEngineExtendedActionGateway;
use App\Core\Engine\Application\Service\RecordEmailLinkService;
use App\Core\Engine\Application\Service\RecordFavoriteService;
use App\Core\Engine\Application\Service\RecordModuleContextBuilder;
use App\Core\Engine\Application\Service\RecordPinService;
use App\Core\Engine\Application\Service\RelationMmManager;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RecordNavigationResult;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Grid\GridRequest;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Core\RecordView\Application\DTO\RecordViewResolveQuery;
use App\Core\RecordView\Domain\Model\ResolvedRecordViewState;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Central Engine API Controller.
 *
 * Single REST API controller serving all module data operations without direct DB/SQL imports.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class CentralEngineApiController implements EngineCrudApiInterface
{
    use CentralEngineEmailLinkDelegateTrait;

    private ?InstanceContextManagerInterface $instanceContextManager;
    private ?RemoteInstanceEngineGatewayInterface $remoteGateway;
    private ?HierarchyService $hierarchyService;
    private ?BulkActionService $bulkActionService;
    private ?ActionRegistryService $actionRegistryService;
    private ?object $connection;
    private ?RelationMmManager $relationMmManager;
    private ?RecordFavoriteService $favoriteService;
    private ?RecordPinService $pinService;
    private RecordEmailLinkService $emailLinkService;
    private RecordCalendarApiController $calendarApiController;
    private RecordBulkActionsApiController $bulkApiController;
    private RecordRelationsApiController $relationsApiController;
    private CentralEngineContextResolver $contextResolver;
    private CentralEngineCrudApiController $crudApiController;
    private ?HtmxEngineExtendedActionGateway $extendedActionGateway;
    private string $tablePrefix;

    public function __construct(
        private UniversalCrudService $crudService,
        private Psr17Factory $psr17,
        mixed ...$extraServices
    ) {
        $extra = static fn(string $name, int $index): mixed => $extraServices[$name] ?? $extraServices[$index] ?? null;
        $this->instanceContextManager = $extra('instanceContextManager', 0);
        $this->remoteGateway = $extra('remoteGateway', 1);
        $this->hierarchyService = $extra('hierarchyService', 2);
        $this->bulkActionService = $extra('bulkActionService', 3);
        $this->actionRegistryService = $extra('actionRegistryService', 4);
        $rawConn = $extra('pdo', 5);
        $this->connection = is_object($rawConn) ? $rawConn : null;
        $this->relationMmManager = $extra('relationMmManager', 7);
        $this->favoriteService = $extra('favoriteService', 8);
        $this->pinService = $extra('pinService', 9);

        $tablePrefix = $extra('tablePrefix', 6);
        $this->tablePrefix = is_string($tablePrefix) && $tablePrefix !== ''
            ? $tablePrefix
            : (new TierPrefixResolver())->resolvePrefix();

        $this->emailLinkService = $extra('emailLinkService', 10)
            ?? EnginePresentationWiringFactory::createRecordEmailLinkService(
                $this->connection,
                $this->tablePrefix,
                $this->crudService->getPermissionGuard()
            );

        $this->calendarApiController = $extra('calendarApiController', 11)
            ?? new RecordCalendarApiController($this->crudService, $this->psr17);

        $this->bulkApiController = $extra('bulkApiController', 12) ?? new RecordBulkActionsApiController(
            $this->crudService,
            $this->psr17,
            $this->bulkActionService,
            $this->actionRegistryService
        );

        $this->relationsApiController = $extra('relationsApiController', 13) ?? new RecordRelationsApiController(
            $this->crudService,
            $this->psr17,
            $this->hierarchyService,
            $this->connection,
            $this->favoriteService,
            $this->pinService
        );

        $chkRepo = EnginePresentationWiringFactory::createChecklistRepository($this->connection, $this->tablePrefix);
        $contextBuilder = $extra('moduleContextBuilder', 14) ?? new RecordModuleContextBuilder(
            $this->crudService->getMetadataRepository(),
            $this->crudService->getProfileRepository(),
            $this->crudService->getPermissionGuard(),
            $chkRepo
        );

        $this->contextResolver = $extra('contextResolver', 15) ?? new CentralEngineContextResolver(
            $this->crudService,
            $contextBuilder,
            $this->instanceContextManager,
            $this->remoteGateway,
            $this->bulkActionService
        );

        $this->crudApiController = $extra('crudApiController', 16) ?? new CentralEngineCrudApiController(
            $this->crudService,
            $this->psr17,
            $this->instanceContextManager,
            $this->remoteGateway,
            $this->relationMmManager
        );
        $rawGateway = $extra('extendedActionGateway', 17);
        $this->extendedActionGateway = $rawGateway instanceof HtmxEngineExtendedActionGateway ? $rawGateway : null;
    }

    public function getCrudService(): UniversalCrudService
    {
        return $this->crudService;
    }

    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    /** @internal Legacy bridge for external API factories; Presentation/Web must not call this. */
    public function getPdo(): mixed
    {
        return $this->connection;
    }

    public function getRemoteGateway(): ?RemoteInstanceEngineGatewayInterface
    {
        return $this->remoteGateway;
    }

    public function getInstanceContextManager(): ?InstanceContextManagerInterface
    {
        return $this->instanceContextManager;
    }

    public function getExtendedActionGateway(): HtmxEngineExtendedActionGateway
    {
        return $this->extendedActionGateway
            ?? EnginePresentationWiringFactory::createExtendedActionGateway(
                $this->connection,
                $this->crudService,
                $this->tablePrefix
            );
    }

    public function getModuleTierGuard(): EngineModuleTierGuard
    {
        return EnginePresentationWiringFactory::createModuleTierGuard($this->connection, $this->crudService);
    }

    public function getTagValuesApiController(?PermissionContextFactory $contextFactory = null): ?TagValuesApiController
    {
        $service = EnginePresentationWiringFactory::createTagCatalogServiceFromConnection(
            $this->connection,
            $this->tablePrefix
        );
        if ($service === null) {
            return null;
        }

        return new TagValuesApiController(
            $service,
            $this->psr17,
            $this->tablePrefix,
            null,
            $this->crudService->getPermissionGuard(),
            $contextFactory,
            $this->crudService->getMetadataRepository()
        );
    }

    public function syncCrmEmailToHelpdesk(int $emailId): void
    {
        EnginePresentationWiringFactory::createTicketEmailSyncBridge($this->connection, $this->crudService)
            ?->syncCrmEmailToHelpdesk($emailId);
    }

    public function fetchModuleContext(
        string $module, PermissionContext $ctx, bool $writable = false, ?string $level = null
    ): array {
        return $this->contextResolver->fetchModuleContext($module, $ctx, $writable, $level);
    }

    /** @return array<string, mixed> */
    public function fetchTemplateExtras(
        ?object $moduleObj, string $moduleName, ?PermissionContext $context = null, ?string $level = null,
    ): array {
        $modId = $moduleObj instanceof \App\Core\Engine\Domain\Model\ModuleMetadata ? $moduleObj->id : 0;

        return \App\Core\Engine\Application\Service\Support\FieldDependencyEvaluator::buildModuleTemplateExtras(
            $this->connection, $this->tablePrefix, $modId, $moduleName, $context, $level
        );
    }

    public function fetchGridContext(string $mod, ?int $fid, PermissionContext $ctx, ?string $level = null): array
    {
        return $this->contextResolver->fetchGridContext($mod, $fid, $ctx, $level);
    }

    public function fetchRecord(string $moduleName, int $id, PermissionContext $ctx, ?string $level = null): array
    {
        return $this->contextResolver->fetchRecord($moduleName, $id, $ctx, $level);
    }

    public function fetchNavigation(
        string $module, int $id, GridRequest $req, PermissionContext $ctx, ?int $filterId = null
    ): RecordNavigationResult {
        return $this->contextResolver->fetchNavigation($module, $id, $req, $ctx, $filterId);
    }

    public function actionList(ServerRequestInterface $req, string $mod, PermissionContext $ctx): ResponseInterface
    {
        return $this->crudApiController->actionList($req, $mod, $ctx);
    }

    public function actionCalendarEvents(
        ServerRequestInterface $request, string $module, PermissionContext $context
    ): ResponseInterface {
        return $this->calendarApiController->actionCalendarEvents($request, $module, $context);
    }

    public function actionCalendarUsers(
        ServerRequestInterface $request, string $module, PermissionContext $context
    ): ResponseInterface {
        return $this->calendarApiController->actionCalendarUsers($request, $module, $context);
    }

    public function actionRelatedCalendarEvents(
        ServerRequestInterface $request, string $module, int $id, PermissionContext $context
    ): ResponseInterface {
        return $this->calendarApiController->actionRelatedCalendarEvents($request, $module, $id, $context);
    }

    public function actionRelatedWorkTime(
        ServerRequestInterface $request, string $module, int $id, PermissionContext $context
    ): ResponseInterface {
        return $this->calendarApiController->actionRelatedWorkTime($request, $module, $id, $context);
    }

    public function actionSchema(
        string $module, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        return $this->crudApiController->actionSchema($module, $context, $request);
    }

    public function actionRead(
        string $module, int $id, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        return $this->crudApiController->actionRead($module, $id, $context, $request);
    }

    public function actionNavigation(
        ServerRequestInterface $req, string $mod, int $id, PermissionContext $ctx
    ): ResponseInterface {
        return $this->crudApiController->actionNavigation($req, $mod, $id, $ctx);
    }

    public function actionCreate(ServerRequestInterface $req, string $mod, PermissionContext $ctx): ResponseInterface
    {
        return $this->crudApiController->actionCreate($req, $mod, $ctx);
    }

    public function actionUpdate(
        ServerRequestInterface $request, string $module, int $id, PermissionContext $context
    ): ResponseInterface {
        return $this->crudApiController->actionUpdate($request, $module, $id, $context);
    }

    public function actionDelete(
        string $module, int $id, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        return $this->crudApiController->actionDelete($module, $id, $context, $request);
    }

    public function actionStatus(
        string $module, int $id, int $status, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        return $this->crudApiController->actionStatus($module, $id, $status, $context, $request);
    }

    public function actionTimeline(
        string $module, int $id, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        return $this->crudApiController->actionTimeline($module, $id, $context, $request);
    }

    public function actionFields(
        string $moduleNameOrId, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        return $this->crudApiController->actionFields($moduleNameOrId, $context, $request);
    }

    public function fetchHierarchy(
        string $moduleName, int $id, PermissionContext $context, ?string $level = null
    ): array {
        return $this->relationsApiController->fetchHierarchy($moduleName, $id, $context, $level);
    }

    public function actionHierarchy(
        string $module, int $id, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        return $this->relationsApiController->actionHierarchy($module, $id, $context, $request);
    }

    public function actionToggleFavorite(string $module, int $id, PermissionContext $context): ResponseInterface
    {
        return $this->relationsApiController->actionToggleFavorite($module, $id, $context);
    }

    public function actionTogglePin(string $module, int $id, PermissionContext $context): ResponseInterface
    {
        return $this->relationsApiController->actionTogglePin($module, $id, $context);
    }

    public function actionRelationOptions(
        ServerRequestInterface $request, string $module, PermissionContext $context
    ): ResponseInterface {
        return $this->relationsApiController->actionRelationOptions($request, $module, $context);
    }

    public function actionBulkActionsList(string $moduleName, PermissionContext $context): ResponseInterface
    {
        return $this->bulkApiController->actionBulkActionsList($moduleName, $context);
    }

    public function actionBulkEditableFields(string $moduleName, PermissionContext $context): ResponseInterface
    {
        return $this->bulkApiController->actionBulkEditableFields($moduleName, $context);
    }

    public function actionBulkAction(
        ServerRequestInterface $request, string $moduleName, PermissionContext $context
    ): ResponseInterface {
        return $this->bulkApiController->actionBulkAction($request, $moduleName, $context);
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $record
     * @return array<string, mixed>|null
     */
    public function fetchChecklistDetailState(
        string $mod, int $recId, array $record, array $fields, PermissionContext $ctx, ?string $lvl = null
    ): ?array {
        return EnginePresentationWiringFactory::createChecklistDetailViewResolver(
            $this->connection,
            $this->crudService->getPermissionGuard()
        )->resolve($mod, $recId, $record, $fields, $ctx, $lvl);
    }

    public function resolveRecordViewState(
        RecordViewResolveQuery $query,
        ?SessionInterface $session = null
    ): ResolvedRecordViewState {
        return EnginePresentationWiringFactory::createRecordViewDetailStateResolver(
            $this->connection,
            $this->crudService->getPermissionGuard(),
            $session
        )->resolve($query, $this->tablePrefix);
    }
}
