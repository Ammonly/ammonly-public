<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Panel\Automation\Workflows\Application\Security\WorkflowGraphDefinitionGuard;
use App\Modules\Panel\Automation\Workflows\Application\Security\WorkflowOwnerContextResolver;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRepositoryInterface;
use InvalidArgumentException;
use PDO;

/**
 * Enforces `#65 Workflows` Panel control-plane governance, AST DAG node authorization,
 * and active `owner` validation on Universal CRUD mutations (`/api/v1/engine/workflows`).
 */
final readonly class WorkflowCrudLifecycleHook implements RecordLifecycleHookInterface
{
    private WorkflowGraphDefinitionGuard $graphGuard;

    public function __construct(
        private ?PDO $pdo = null,
        private ?PermissionGuard $guard = null,
        ?WorkflowRepositoryInterface $workflowRepo = null,
        ?WorkflowGraphDefinitionGuard $graphGuard = null,
    ) {
        $this->graphGuard = $graphGuard ?? new WorkflowGraphDefinitionGuard($this->guard, $workflowRepo);
    }

    public function supportsModule(string $moduleName, string $phase): bool
    {
        return $moduleName === WorkflowGraphDefinitionGuard::WORKFLOWS_MODULE
            && in_array($phase, ['before_create', 'before_update'], true);
    }

    public function handle(RecordLifecycleHookContext $context): array
    {
        $tier = $this->resolveTargetTier($context);
        $issuerTier = AppTier::tryFromTierId($context->actorContext->actorTierId);
        $isAllowed = TierAccessPolicy::isModuleOperationalOnTier(
            $tier,
            WorkflowGraphDefinitionGuard::WORKFLOWS_MODULE,
            $this->pdo,
            $issuerTier
        );
        if (!$isAllowed) {
            throw new PermissionDeniedException(
                'Workflows configuration is restricted to authorized control-plane tiers.'
            );
        }

        $payload = $context->payload;
        $snapshot = $context->snapshot ?? [];
        $actor = $context->actorContext;

        $targetModule = trim((string) ($payload['target_module'] ?? ($snapshot['target_module'] ?? '')));
        if ($targetModule !== '') {
            $this->assertTargetModuleWritable($targetModule, $actor);
        }

        $this->validateAssignedOwner($payload, $snapshot, $actor, $tier);
        $this->normalizeAndAuthorizeGraphColumns($payload, $targetModule, $actor);

        return $payload;
    }

    private function assertTargetModuleWritable(string $targetModule, PermissionContext $actor): void
    {
        if ($this->guard === null) {
            return;
        }
        $allowed = $this->guard->canView($actor, 'module', $targetModule)
            && $this->guard->canAction($actor, 'edit', $targetModule);
        if (!$allowed) {
            throw new PermissionDeniedException(sprintf(
                'Permission denied for workflow target module "%s".',
                $targetModule
            ));
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $snapshot
     */
    private function validateAssignedOwner(
        array $payload,
        array $snapshot,
        PermissionContext $actor,
        AppTier $tier,
    ): void {
        if (!array_key_exists('owner', $payload)) {
            return;
        }
        $ownerId = (int) $payload['owner'];
        if ($ownerId <= 0) {
            throw new ValidationException(['owner' => 'Workflow owner must be a valid active user ID.']);
        }
        $prevOwner = isset($snapshot['owner']) ? (int) $snapshot['owner'] : $actor->actorUserId;
        if (
            $ownerId !== $prevOwner
            && $this->guard !== null
            && !$this->guard->canField($actor, WorkflowGraphDefinitionGuard::WORKFLOWS_MODULE, 'owner', 'write')
        ) {
            throw new PermissionDeniedException('Permission denied to reassign workflow owner.');
        }
        if ($ownerId > 1 && $this->pdo !== null) {
            $probe = new Workflow(id: 0, name: 'probe', targetModule: 'tickets', owner: $ownerId);
            $resolver = new WorkflowOwnerContextResolver($this->pdo, $tier->prefix(), $this->guard);
            if ($resolver->resolveOwnerContext($probe) === null) {
                throw new ValidationException(['owner' => 'Assigned workflow owner is missing or inactive.']);
            }
        }
    }

    /** @param array<string, mixed> $payload */
    private function normalizeAndAuthorizeGraphColumns(
        array &$payload,
        string $targetModule,
        PermissionContext $actor,
    ): void {
        foreach (['graph_data', 'compiled_flow'] as $col) {
            if (!isset($payload[$col]) || $payload[$col] === '') {
                continue;
            }
            try {
                $payload[$col] = $this->graphGuard->validateAndNormalize($payload[$col], $actor, $targetModule);
            } catch (InvalidArgumentException $e) {
                throw new ValidationException([$col => $e->getMessage()]);
            }
        }
    }

    private function resolveTargetTier(RecordLifecycleHookContext $context): AppTier
    {
        $prefix = TierRegistry::extractTablePrefix($context->module->tableName);
        if ($prefix !== null) {
            return AppTier::requireFromPrefix($prefix);
        }

        return AppTier::tryFromTierId($context->actorContext->actorTierId) ?? AppTier::panel();
    }
}
