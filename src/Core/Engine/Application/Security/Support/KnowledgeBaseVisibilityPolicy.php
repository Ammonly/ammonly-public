<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierCapability;

/**
 * Centralizes `knowledge_base` record-level audience (`visibility_scope`) and lifecycle (`article_status`)
 * enforcement across both SQL query clauses and single-record reads.
 */
final readonly class KnowledgeBaseVisibilityPolicy
{
    public const string MODULE_NAME = 'knowledge_base';
    private const string COL_STATUS = 'article_status';
    private const string COL_SCOPE = 'visibility_scope';
    private const string STATUS_PUBLISHED = 'published';
    private const array PORTAL_SCOPES = ['public_helpdesk', 'customer_portal'];

    public function __construct(
        private ?PermissionGuard $guard,
        private SecurityFilterClauseBuilder $securityBuilder,
    ) {
    }

    /**
     * Appends SQL predicates enforcing `article_status` and `visibility_scope` on `knowledge_base` queries.
     *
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
        string $paramPrefix = '_kb',
    ): void {
        $hasStatus = $module->name === self::MODULE_NAME
            && array_any($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === self::COL_STATUS);
        $hasScope = $module->name === self::MODULE_NAME
            && array_any($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === self::COL_SCOPE);
        if (!$hasStatus && !$hasScope) {
            return;
        }

        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $isExternalTier = self::isExternalPortalOrCmsTier($context->actorTierId);
        if ($isExternalTier && $hasScope) {
            $pPub = ":{$paramPrefix}_scope_pub";
            $pPor = ":{$paramPrefix}_scope_portal";
            $conditions[] = sprintf('`%s`.`%s` IN (%s, %s)', $safeAlias, self::COL_SCOPE, $pPub, $pPor);
            $params[$pPub] = self::PORTAL_SCOPES[0];
            $params[$pPor] = self::PORTAL_SCOPES[1];
        }

        $canEditArticles = !$isExternalTier
            && $this->guard !== null
            && $this->guard->canAction($context, 'edit', self::MODULE_NAME);
        if (!$hasStatus || $canEditArticles) {
            return;
        }

        $pStatus = ":{$paramPrefix}_status_pub";
        $params[$pStatus] = self::STATUS_PUBLISHED;
        $publishedSql = sprintf('`%s`.`%s` = %s', $safeAlias, self::COL_STATUS, $pStatus);
        $hasOwner = array_any($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === 'owner');
        $conditions[] = ($isExternalTier || !$hasOwner)
            ? $publishedSql
            : sprintf('(%s OR %s)', $publishedSql, $this->securityBuilder->buildDirectOwnerOnlyCondition(
                $module,
                $context,
                $params
            ));
    }

    /**
     * Asserts that `$snapshot` in `knowledge_base` is readable by `$context` according to status and audience scope.
     *
     * @param array<string, mixed> $snapshot
     * @throws PermissionDeniedException
     */
    public static function assertReadableSnapshot(
        ModuleMetadata $module,
        PermissionContext $context,
        PermissionGuard $guard,
        array $snapshot,
        bool $isOwnerOrCoOwner,
    ): void {
        if ($module->name !== self::MODULE_NAME) {
            return;
        }
        $isExternalTier = self::isExternalPortalOrCmsTier($context->actorTierId);
        if ($isExternalTier && array_key_exists(self::COL_SCOPE, $snapshot)) {
            $scope = strtolower(trim((string) ($snapshot[self::COL_SCOPE] ?? '')));
            if (!in_array($scope, self::PORTAL_SCOPES, true)) {
                throw new PermissionDeniedException(sprintf(
                    'Knowledge base article #%d has internal visibility scope and is not accessible.',
                    (int) ($snapshot['id'] ?? 0)
                ));
            }
        }
        if (!array_key_exists(self::COL_STATUS, $snapshot)) {
            return;
        }
        $status = strtolower(trim((string) ($snapshot[self::COL_STATUS] ?? '')));
        $canViewUnpublished = !$isExternalTier
            && ($isOwnerOrCoOwner || $guard->canAction($context, 'edit', self::MODULE_NAME));
        if ($status !== self::STATUS_PUBLISHED && !$canViewUnpublished) {
            throw new PermissionDeniedException(sprintf(
                'Knowledge base article #%d is not published and is not accessible.',
                (int) ($snapshot['id'] ?? 0)
            ));
        }
    }

    private static function isExternalPortalOrCmsTier(int $actorTierId): bool
    {
        $tier = $actorTierId > 0 ? AppTier::tryFromTierId($actorTierId) : null;

        return $tier !== null && (
            $tier->hasCapability(TierCapability::SelfServicePortal->value)
            || $tier->hasCapability(TierCapability::GuestAccess->value)
            || $tier->hasCapability(TierCapability::CompanyIsolation->value)
        );
    }
}
