<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Compiler\ApiManifestInvalidationService;
use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Service\WorkflowEngineInterface;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Dispatches typed `RecordLifecycleHookInterface` hooks and built-in ASVS 5.0 state-lock
 * & live API manifest invalidation listeners around Universal CRUD persistence.
 *
 * Implements `WorkflowEngineInterface` so `UniversalCrudService` executes `before_create`,
 * `before_update`, and `before_delete` hooks transparently before forwarding to an inner workflow engine.
 *
 * @package App\Core\Engine\Application\Service
 */
final class RecordLifecycleHookRegistry implements WorkflowEngineInterface
{
    /** @var array<string, RecordLifecycleHookInterface> */
    private array $hooks = [];

    /** @param iterable<mixed> $initialHooks */
    public function __construct(
        private readonly BusinessRecordStateLockGuard $stateLockGuard = new BusinessRecordStateLockGuard(),
        private readonly ?ApiManifestInvalidationService $manifestInvalidator = null,
        private readonly ?MetadataRepositoryInterface $metadata = null,
        private readonly ?WorkflowEngineInterface $innerWorkflowEngine = null,
        private readonly ?PermissionGuard $permissionGuard = null,
        iterable $initialHooks = [],
    ) {
        foreach ($initialHooks as $hook) {
            if ($hook instanceof RecordLifecycleHookInterface) {
                $this->register($hook);
            }
        }
    }

    public function register(RecordLifecycleHookInterface $hook): void
    {
        $cls = $hook::class;
        $key = str_contains($cls, '@anonymous') ? ('anon:' . spl_object_id($hook)) : $cls;
        $this->hooks[$key] = $hook;
    }

    public function executeBeforeHook(
        string $moduleName,
        string $triggerType,
        array $data,
        ?array $snapshot,
        PermissionContext $context,
    ): array {
        $updated = $this->executeDomainBeforeOnly($moduleName, $triggerType, $data, $snapshot, $context);

        return $this->executeInnerWorkflowBeforeOnly($moduleName, $triggerType, $updated, $snapshot, $context);
    }

    /**
     * Executes only compiled PHP `RecordLifecycleHookInterface` before-hooks and state-lock checks.
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     * @return array<string, mixed>
     */
    public function executeDomainBeforeOnly(
        string $moduleName,
        string $triggerType,
        array $data,
        ?array $snapshot,
        PermissionContext $context,
    ): array {
        $module = $this->resolveModuleMetadata($moduleName);
        $recordId = isset($snapshot['id']) ? (int) $snapshot['id'] : null;

        return $this->dispatchBefore(new RecordLifecycleHookContext(
            $module,
            $triggerType,
            $recordId,
            $data,
            $snapshot,
            $context
        ));
    }

    /**
     * Executes only the inner user-authored `#65 Workflows` engine before-hooks.
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     * @return array<string, mixed>
     */
    public function executeInnerWorkflowBeforeOnly(
        string $moduleName,
        string $triggerType,
        array $data,
        ?array $snapshot,
        PermissionContext $context,
    ): array {
        return $this->innerWorkflowEngine !== null
            ? $this->innerWorkflowEngine->executeBeforeHook($moduleName, $triggerType, $data, $snapshot, $context)
            : $data;
    }

    /**
     * Executes `before_create`, `before_update`, or `before_delete` hooks and ASVS V8.1.2 state locks.
     *
     * @return array<string, mixed>
     */
    public function dispatchBefore(RecordLifecycleHookContext $ctx): array
    {
        $this->assertStateLockAndTransitionAllowed($ctx);

        $payload = $ctx->payload;
        foreach ($this->hooks as $hook) {
            if ($hook->supportsModule($ctx->module->name, $ctx->phase)) {
                $payload = $hook->handle(new RecordLifecycleHookContext(
                    $ctx->module,
                    $ctx->phase,
                    $ctx->recordId,
                    $payload,
                    $ctx->snapshot,
                    $ctx->actorContext
                ));
            }
        }

        return $payload;
    }

    /**
     * Executes `after_create`, `after_update`, or `after_delete` hooks and live API manifest invalidation.
     */
    public function dispatchAfter(RecordLifecycleHookContext $ctx): void
    {
        foreach ($this->hooks as $hook) {
            if ($hook->supportsModule($ctx->module->name, $ctx->phase)) {
                $hook->handle($ctx);
            }
        }

        if ($this->manifestInvalidator !== null) {
            $tier = AppTier::tryFromTierId($ctx->actorContext->actorTierId) ?? $ctx->module->getTier();
            $this->manifestInvalidator->handleModuleMutation($ctx->module->name, $tier);
        }
    }

    private function assertStateLockAndTransitionAllowed(RecordLifecycleHookContext $ctx): void
    {
        if (!in_array($ctx->phase, ['before_create', 'before_update', 'before_delete'], true)) {
            return;
        }
        if ($ctx->phase !== 'before_create' && $ctx->snapshot === null) {
            return;
        }
        $op = match ($ctx->phase) {
            'before_create' => 'create',
            'before_delete' => 'delete',
            default => 'edit',
        };
        $fields = ($this->metadata !== null && $ctx->module->id > 0)
            ? $this->metadata->findFields($ctx->module->id)
            : [];
        $proposed = $ctx->phase === 'before_delete' ? [] : $ctx->payload;
        $lockReason = $this->stateLockGuard->detectMutationBlockReason(
            $ctx->module->name,
            $ctx->snapshot ?? [],
            $op,
            $proposed,
            $fields,
            $ctx->actorContext,
            $this->permissionGuard
        );
        if ($lockReason === null) {
            return;
        }
        if (
            str_starts_with($lockReason, 'STATUS_TRANSITION_PERMISSION_DENIED:')
            || str_starts_with($lockReason, 'STATUS_UNLOCK_PERMISSION_DENIED:')
        ) {
            throw new PermissionDeniedException(sprintf('Status transition denied (%s).', $lockReason));
        }
        throw new ValidationException([
            '_state_lock' => sprintf('Record cannot be modified (%s).', $lockReason),
        ]);
    }

    private function resolveModuleMetadata(string $moduleName): ModuleMetadata
    {
        if ($this->metadata !== null) {
            try {
                return $this->metadata->findModule($moduleName);
            } catch (ModuleNotFoundException) {
                return new ModuleMetadata(0, 'crud', $moduleName, '', '', '', '', '1.0', true, '', '', '', 'id');
            }
        }

        return new ModuleMetadata(0, 'crud', $moduleName, '', '', '', '', '1.0', true, '', '', '', 'id');
    }
}
