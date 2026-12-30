<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Identity\ActorExternalScopeResolver;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Security\Tier\Policy\VisibilityAccessEvaluator;
use App\Core\Security\Tier\Policy\VisibilitySqlFilterBuilder;
use App\Core\Sync\Vault\Infrastructure\Repository\OnDemandLeaseSqlClauseBuilder;
use PDO;

/**
 * Declarative, zero-module-switch Central Engine query filter enforcing:
 * 1. Multi-tier `view_access` (`guest`, `guest_only`, `authenticated`, `b2b_only`, `private` + profile/access scopes)
 *    whenever a module declares a `view_access` column and the caller is not a module editor.
 * 2. Automatic `OnDemandLeaseSqlClauseBuilder` ephemeral record isolation on ANY tier with `residency_mode = on_demand`
 *    whenever a module declares an `is_ephemeral` column and the caller is not a superuser.
 */
final readonly class TierVisibilityAndLeaseFilterPolicy
{
    public function __construct(
        private ?PDO $pdo = null,
        private ?PermissionGuard $guard = null,
    ) {
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string>        $conditions
     * @param array<string, mixed>      $params
     */
    public function appendSqlConditions(
        ModuleMetadata $module,
        array $fields,
        PermissionContext $context,
        array &$conditions,
        array &$params,
        string $paramPrefix = '_tvl',
    ): void {
        if (PermissionGuard::hasSuperuserCapability($context)) {
            return;
        }
        $this->appendViewAccessCondition($module, $fields, $context, $conditions, $params, $paramPrefix);
        $this->appendOnDemandLeaseCondition($module, $fields, $context, $conditions);
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string>        $conditions
     * @param array<string, mixed>      $params
     */
    private function appendViewAccessCondition(
        ModuleMetadata $module,
        array $fields,
        PermissionContext $context,
        array &$conditions,
        array &$params,
        string $paramPrefix,
    ): void {
        $hasViewAccess = array_any($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === 'view_access');
        if (!$hasViewAccess || $this->canEditModule($context, $module->name)) {
            return;
        }

        $tier = $module->getTier();
        $scopeCtx = $this->pdo !== null
            ? (new ActorExternalScopeResolver($this->pdo, $tier))->resolveForPermissionContext($context)
                ->toVisitorContextArray()
            : [];
        $visCtx = (new VisibilityAccessEvaluator(new TierVisibilityAccessPolicy(), $this->guard))
            ->enrichContext($scopeCtx, $context);
        $hasProfileScope = array_any(
            $fields,
            static fn(FieldMetadata $f): bool =>
                $f->fieldKey === 'allowed_profile_ids' || $f->fieldKey === 'allowed_access_ids'
        );
        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $conditions[] = (new VisibilitySqlFilterBuilder(new TierVisibilityAccessPolicy()))->buildWherePredicate(
            $visCtx,
            $params,
            $safeAlias,
            $hasProfileScope,
            $paramPrefix . '_vis'
        );
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string>        $conditions
     */
    private function appendOnDemandLeaseCondition(
        ModuleMetadata $module,
        array $fields,
        PermissionContext $context,
        array &$conditions,
    ): void {
        $hasEphemeral = array_any($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === 'is_ephemeral');
        if (!$hasEphemeral || $this->pdo === null) {
            return;
        }

        $tier = $module->getTier();
        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $safePk = SqlIdentifierValidator::assertIdentifier($module->primaryKey ?: 'id');
        $companyIds = ($context->isAuthenticated() && $context->actorCompanyId !== null)
            ? [$context->actorCompanyId]
            : [];
        if ($context->isAuthenticated()) {
            $resolvedIds = (new ActorExternalScopeResolver($this->pdo, $tier))
                ->fetchVerifiedCompanyIds($context->actorUserId);
            $companyIds = array_values(array_unique([...$companyIds, ...$resolvedIds]));
        }

        $clause = OnDemandLeaseSqlClauseBuilder::buildClause(
            $this->pdo,
            $tier,
            $module->name,
            "`{$safeAlias}`.`{$safePk}`",
            "`{$safeAlias}`.`is_ephemeral`",
            $context->actorUserId > 0 ? $context->actorUserId : null,
            $companyIds
        );
        $trimmed = preg_replace('/^\s*AND\s+/i', '', trim($clause));
        if (is_string($trimmed) && $trimmed !== '') {
            $conditions[] = $trimmed;
        }
    }

    private function canEditModule(PermissionContext $context, string $moduleName): bool
    {
        $isOperatorContext = $context->isAuthenticated() && $context->actorStructureIds !== [];

        return $isOperatorContext
            && $this->guard !== null
            && $this->guard->canAction($context, 'edit', $moduleName);
    }
}
