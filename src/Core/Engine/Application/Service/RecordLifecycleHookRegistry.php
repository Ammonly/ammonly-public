<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Compiler\ApiManifestInvalidationService;
use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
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
    /** @var list<RecordLifecycleHookInterface> */
    private array $hooks = [];

    public function __construct(
        private readonly BusinessRecordStateLockGuard $stateLockGuard = new BusinessRecordStateLockGuard(),
        private readonly ?ApiManifestInvalidationService $manifestInvalidator = null,
        private readonly ?MetadataRepositoryInterface $metadata = null,
        private readonly ?WorkflowEngineInterface $innerWorkflowEngine = null,
    ) {
    }

    public function register(RecordLifecycleHookInterface $hook): void
    {
        $this->hooks[] = $hook;
    }

    public function executeBeforeHook(
        string $moduleName,
        string $triggerType,
        array $data,
        ?array $snapshot,
        PermissionContext $context,
    ): array {
        $module = $this->resolveModuleMetadata($moduleName);
        $recordId = isset($snapshot['id']) ? (int) $snapshot['id'] : null;
        $updated = $this->dispatchBefore(new RecordLifecycleHookContext(
            $module,
            $triggerType,
            $recordId,
            $data,
            $snapshot,
            $context
        ));

        return $this->innerWorkflowEngine !== null
            ? $this->innerWorkflowEngine->executeBeforeHook($moduleName, $triggerType, $updated, $snapshot, $context)
            : $updated;
    }

    /**
     * Executes `before_create`, `before_update`, or `before_delete` hooks and ASVS V8.1.2 state locks.
     *
     * @return array<string, mixed>
     */
    public function dispatchBefore(RecordLifecycleHookContext $ctx): array
    {
        if (in_array($ctx->phase, ['before_update', 'before_delete'], true) && $ctx->snapshot !== null) {
            $op = $ctx->phase === 'before_delete' ? 'delete' : 'edit';
            $lockReason = $this->stateLockGuard->detectMutationBlockReason($ctx->module->name, $ctx->snapshot, $op);
            if ($lockReason !== null) {
                throw new ValidationException([
                    '_state_lock' => sprintf('Record cannot be modified (%s).', $lockReason),
                ]);
            }
        }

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
