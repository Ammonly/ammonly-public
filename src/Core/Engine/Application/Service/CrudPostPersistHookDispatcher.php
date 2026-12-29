<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Engine\Infrastructure\Repository\SqlWorkflowPresenceInspector;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Event\SystemEventDispatcher;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Declarative CRUD post-persist hook bridge (zero `App\Modules\*` imports in Core Engine).
 *
 * Yields to `#65 Workflows` (`{prefix}mod_workflows_records` via `SystemEventDispatcher`) when
 * workflow definitions exist in the database, and otherwise dispatches registered handlers from
 * `PostPersistActionRegistry` using `config/automation/domain_hooks.php` action bindings.
 */
final readonly class CrudPostPersistHookDispatcher
{
    /** @var array<string, string> */
    private array $postPersistActions;
    private PostPersistActionRegistry $actionRegistry;

    /**
     * @param array<string, string>|null $postPersistActions
     */
    public function __construct(
        private ?PDO $pdo = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        ?array $postPersistActions = null,
        private ?RecordLifecycleHookRegistry $lifecycleHookRegistry = null,
        ?PostPersistActionRegistry $actionRegistry = null,
    ) {
        $this->postPersistActions = $postPersistActions ?? self::loadPostPersistActions();
        $this->actionRegistry = $actionRegistry ?? self::createDefaultActionRegistry($this->pdo);
    }

    private static function createDefaultActionRegistry(?PDO $pdo): PostPersistActionRegistry
    {
        $handlers = ModuleDiKeyAggregator::resolveMapFromBasePath(
            dirname(__DIR__, 5),
            null,
            ModuleDiKeyAggregator::POST_PERSIST_ACTIONS_KEY,
            [PDO::class => $pdo]
        );

        return new PostPersistActionRegistry($handlers);
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     */
    public function dispatch(
        ModuleMetadata $module,
        int $recordId,
        array $data,
        ?array $snapshot = null,
        ?int $actorUserId = null,
    ): void {
        $workspacePrefix = AppTier::workspace()->prefix();
        $merged = $snapshot !== null ? array_merge($snapshot, $data) : $data;
        $this->syncDuplicateFingerprints($module, $recordId, $merged);
        if ($this->lifecycleHookRegistry !== null && $recordId > 0) {
            $phase = $snapshot === null ? 'after_create' : 'after_update';
            $actorCtx = new PermissionContext(
                actorUserId: $actorUserId ?? 0,
                actorIp: '127.0.0.1',
                isSuperuser: false,
                ownerScopeEnabled: false,
                actorTierId: $module->getTier()->tierId()
            );
            $this->lifecycleHookRegistry->dispatchAfter(
                new RecordLifecycleHookContext($module, $phase, $recordId, $data, $snapshot, $actorCtx)
            );
        }

        $actionType = $this->postPersistActions[$module->name] ?? null;
        if ($actionType === null || $this->pdo === null || $recordId <= 0) {
            return;
        }

        $prefix = TierRegistry::extractTablePrefix(strtolower((string) $module->tableName)) ?? $workspacePrefix;
        if (
            $this->eventDispatcher instanceof SystemEventDispatcher
            && SqlWorkflowPresenceInspector::hasConfiguredWorkflowForModule($this->pdo, $module->name, $prefix)
        ) {
            return;
        }

        $this->actionRegistry->dispatch(
            $actionType,
            $this->pdo,
            $prefix,
            $module,
            $recordId,
            ['data' => $data, 'snapshot' => $snapshot, 'actor_user_id' => $actorUserId]
        );
    }

    /**
     * Dispatches `after_delete` lifecycle hooks and API manifest invalidation.
     *
     * @param array<string, mixed> $snapshot
     */
    public function dispatchDelete(
        ModuleMetadata $module,
        int $recordId,
        array $snapshot,
        PermissionContext $context,
    ): void {
        $this->syncDuplicateFingerprints($module, $recordId, ['special_access' => 3]);
        if ($this->lifecycleHookRegistry === null || $recordId <= 0) {
            return;
        }
        $this->lifecycleHookRegistry->dispatchAfter(
            new RecordLifecycleHookContext($module, 'after_delete', $recordId, [], $snapshot, $context)
        );
    }

    /** @param array<string, mixed> $recordData */
    private function syncDuplicateFingerprints(ModuleMetadata $module, int $recordId, array $recordData): void
    {
        if ($this->pdo === null || $recordId <= 0 || $module->id <= 0) {
            return;
        }
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if (!in_array($driver, ['mysql', 'sqlite'], true)) {
            return;
        }
        $prefix = TierRegistry::extractTablePrefix(strtolower($module->tableName)) ?? AppTier::panel()->prefix();
        $hasFp = SqlTableSchemaHelper::getTableColumns($this->pdo, $prefix . 'core_duplicate_fingerprints') !== [];
        $hasFields = $hasFp && SqlTableSchemaHelper::getTableColumns($this->pdo, $prefix . 'core_field_records') !== [];
        if (!$hasFields) {
            return;
        }
        $fields = (new SqlMetadataRepository($this->pdo))->findFields($module->id);
        $dupService = new LiveDuplicateCheckService($this->pdo);
        $dupService->syncRecordFingerprints($module, $fields, $recordId, $recordData);
        $this->backfillTargetModuleIfFieldMechanismChanged($module, $recordData, $dupService);
    }

    /** @param array<string, mixed> $recordData */
    private function backfillTargetModuleIfFieldMechanismChanged(
        ModuleMetadata $module,
        array $recordData,
        LiveDuplicateCheckService $dupService,
    ): void {
        if ($this->pdo === null || !str_ends_with(strtolower($module->tableName), 'core_field_records')) {
            return;
        }
        $targetModuleId = (int) ($recordData['module_id'] ?? 0);
        $dupMode = strtolower(trim((string) ($recordData['duplicate_mode'] ?? 'none')));
        if ($targetModuleId <= 0 || $dupMode === '' || $dupMode === 'none') {
            return;
        }
        $underscorePos = strpos($module->tableName, '_');
        $prefix = $underscorePos !== false ? substr($module->tableName, 0, $underscorePos + 1) : null;
        $metaRepo = new SqlMetadataRepository($this->pdo, tablePrefix: $prefix);
        try {
            $targetModule = $metaRepo->findModuleById($targetModuleId);
            $dupService->backfillModuleFingerprints($targetModule, $metaRepo->findFields($targetModule->id), 2000);
        } catch (ModuleNotFoundException) {
            return;
        }
    }

    /** @return array<string, string> */
    public static function loadPostPersistActions(): array
    {
        $file = dirname(__DIR__, 5) . '/config/automation/domain_hooks.php';
        $loaded = is_file($file) ? require $file : [];
        $actions = is_array($loaded['post_persist_actions'] ?? null) ? $loaded['post_persist_actions'] : [];
        $normalized = [];
        foreach ($actions as $mod => $act) {
            if (is_string($mod) && is_string($act) && $mod !== '' && $act !== '') {
                $normalized[$mod] = $act;
            }
        }

        return $normalized;
    }

    /** @return array<string, mixed> */
    public static function getCreateFieldDefaults(string $moduleName): array
    {
        $file = dirname(__DIR__, 5) . '/config/automation/domain_hooks.php';
        $loaded = is_file($file) ? require $file : [];
        $defaults = $loaded['create_field_defaults'][$moduleName] ?? [];

        return is_array($defaults) ? $defaults : [];
    }
}
