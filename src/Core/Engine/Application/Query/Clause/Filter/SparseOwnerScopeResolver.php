<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sharing\Domain\Model\SharingFieldPolicy;
use PDO;
use PDOException;

/**
 * Pre-resolves sparse multi-vector record ownership into bounded primary-key `IN (...)` predicates on MariaDB.
 *
 * @phpstan-type ScopeState array{
 *     policy: SharingFieldPolicy, hasOwnerType: bool, hasCoOwners: bool,
 *     hasSharedEmails: bool, hasAllowRules: bool, tierId: int|null
 * }
 */
final readonly class SparseOwnerScopeResolver
{
    public const int CANDIDATE_CAP = 500;
    private const int VECTOR_FETCH_LIMIT = 501;
    private const int ALLOW_RULE_CAP = 100;

    public function __construct(private CoOwnerClauseBuilder $coOwnerBuilder)
    {
    }

    /**
     * @param ScopeState               $scopeState
     * @param array<string, mixed>     $params
     * @param-out array<string, mixed> $params
     */
    public function tryResolveCondition(
        ModuleMetadata $module,
        PermissionContext $context,
        OwnerScopeAliases $aliases,
        array $scopeState,
        array &$params,
    ): ?string {
        $pdo = $this->coOwnerBuilder->getPdo();
        $pkCol = $module->primaryKey !== '' ? $module->primaryKey : 'id';
        $eligible = $pdo !== null
            && !$this->coOwnerBuilder->isSqliteDriver()
            && $this->isTableEligible($pdo, $module->tableName, $pkCol, $aliases->accessCol)
            && $this->hasMultiVectorDisjunction($context, $scopeState);
        if (!$eligible) {
            return null;
        }

        $resolved = null;
        try {
            $resolved = $this->collectCandidateIds($pdo, $module, $context, $aliases->accessCol, $pkCol, $scopeState);
        } catch (PDOException $e) {
            error_log('[SparseOwnerScopeResolver] Pre-resolution fallback: ' . $e->getMessage());
        }

        return $resolved === null ? null : $this->formatResolvedClause(
            $module->tableAlias, $pkCol, $aliases->accessCol, $aliases->paramPrefix,
            $resolved['allStatusIds'], $resolved['availableOnlyIds'], $params
        );
    }

    private function isTableEligible(PDO $pdo, string $tableName, string $pkCol, string $accessCol): bool
    {
        return $tableName !== ''
            && SqlIdentifierValidator::isValid($tableName)
            && SqlIdentifierValidator::isValid($pkCol)
            && SqlIdentifierValidator::isValid($accessCol)
            && SqlTableSchemaHelper::tableExists($pdo, $tableName)
            && SqlTableSchemaHelper::hasColumn($pdo, $tableName, $accessCol)
            && SqlTableSchemaHelper::hasColumn($pdo, $tableName, 'owner');
    }

    /** @param ScopeState $scopeState */
    private function hasMultiVectorDisjunction(PermissionContext $context, array $scopeState): bool
    {
        if ($scopeState['hasAllowRules']) {
            return true;
        }
        $hasDirectStruct = $scopeState['policy']->enableOwner
            && $scopeState['hasOwnerType']
            && $context->actorStructureIds !== [];
        $vectors = ($scopeState['policy']->enableOwner ? 1 : 0)
            + ($hasDirectStruct ? 1 : 0)
            + ($scopeState['hasCoOwners'] ? 1 : 0)
            + ($scopeState['hasSharedEmails'] ? 1 : 0);

        return $vectors > 1;
    }

    /**
     * @param ScopeState $scopeState
     * @return array{allStatusIds: list<int>, availableOnlyIds: list<int>}|null
     */
    private function collectCandidateIds(
        PDO $pdo, ModuleMetadata $module, PermissionContext $context,
        string $accessCol, string $pkCol, array $scopeState,
    ): ?array {
        $allowOwners = $scopeState['hasAllowRules']
            ? $this->fetchAllowRuleTargets($pdo, $module, $context, $scopeState['tierId'], $scopeState['hasOwnerType'])
            : ['users' => [], 'structures' => []];
        $allStatusIds = $allowOwners !== null
            ? $this->collectAllStatusIds($pdo, $module, $context, $pkCol, $accessCol, $scopeState)
            : null;
        $availableOnlyIds = ($allowOwners !== null && $allStatusIds !== null)
            ? $this->collectAvailableOnlyIds($pdo, $module, $pkCol, $accessCol, $context, $scopeState, $allowOwners)
            : null;
        if ($allStatusIds === null || $availableOnlyIds === null) {
            return null;
        }

        $cleanAll = array_values(array_unique(array_filter($allStatusIds, static fn(int $id): bool => $id > 0)));
        $cleanAvail = array_values(array_diff(
            array_unique(array_filter($availableOnlyIds, static fn(int $id): bool => $id > 0)),
            $cleanAll
        ));

        return (count($cleanAll) + count($cleanAvail) > self::CANDIDATE_CAP)
            ? null
            : ['allStatusIds' => $cleanAll, 'availableOnlyIds' => $cleanAvail];
    }

    /**
     * @param ScopeState $scopeState
     * @return list<int>|null
     */
    private function collectAllStatusIds(
        PDO $pdo, ModuleMetadata $module, PermissionContext $context,
        string $pkCol, string $accessCol, array $scopeState,
    ): ?array {
        $userType = $scopeState['hasOwnerType'] ? 'user' : null;
        $directIds = $scopeState['policy']->enableOwner
            ? $this->fetchOwnerIds($pdo, $module->tableName, $pkCol, $accessCol, [
                'owners' => [$context->actorUserId], 'all_statuses' => true, 'owner_type' => $userType,
            ])
            : [];
        $coIds = ($directIds !== null && $scopeState['hasCoOwners'])
            ? $this->fetchCoOwnerRecordIds($pdo, $module, $context)
            : [];
        $sharedIds = ($directIds !== null && $coIds !== null && $scopeState['hasSharedEmails'])
            ? $this->fetchSharedEmailRecordIds($pdo, $module, (string) $context->actorEmail)
            : [];
        if ($directIds === null || $coIds === null || $sharedIds === null) {
            return null;
        }

        return [...$directIds, ...$coIds, ...$sharedIds];
    }

    /**
     * @param ScopeState                                     $scopeState
     * @param array{users: list<int>, structures: list<int>} $allowOwners
     * @return list<int>|null
     */
    private function collectAvailableOnlyIds(
        PDO $pdo,
        ModuleMetadata $module,
        string $pkCol,
        string $accessCol,
        PermissionContext $context,
        array $scopeState,
        array $allowOwners,
    ): ?array {
        $hasOwnerType = $scopeState['hasOwnerType'];
        $userType = $hasOwnerType ? 'user' : null;
        $allowUserIds = $allowOwners['users'] !== []
            ? $this->fetchOwnerIds($pdo, $module->tableName, $pkCol, $accessCol, [
                'owners' => $allowOwners['users'], 'all_statuses' => false, 'owner_type' => $userType,
            ])
            : [];
        $directStructs = ($scopeState['policy']->enableOwner && $hasOwnerType)
            ? array_values($context->actorStructureIds)
            : [];
        $structOwners = $hasOwnerType
            ? array_values(array_unique([...$directStructs, ...$allowOwners['structures']]))
            : [];
        $structIds = ($allowUserIds !== null && $structOwners !== [])
            ? $this->fetchOwnerIds($pdo, $module->tableName, $pkCol, $accessCol, [
                'owners' => $structOwners, 'all_statuses' => false, 'owner_type' => 'structure',
            ])
            : [];

        return ($allowUserIds === null || $structIds === null) ? null : [...$allowUserIds, ...$structIds];
    }

    /** @return array{users: list<int>, structures: list<int>}|null */
    private function fetchAllowRuleTargets(
        PDO $pdo, ModuleMetadata $module, PermissionContext $context, ?int $tierId, bool $hasOwnerType,
    ): ?array {
        $accTable = $this->coOwnerBuilder->resolveUserOwnersTable($module);
        if (!SqlIdentifierValidator::isValid($accTable) || !SqlTableSchemaHelper::tableExists($pdo, $accTable)) {
            return ['users' => [], 'structures' => []];
        }
        $qAcc = SqlIdentifierValidator::quote($accTable);
        $where = $tierId !== null ? '`tier_id` = ? AND ' : '';
        $binds = $tierId !== null
            ? [$tierId, $context->actorUserId, $module->name]
            : [$context->actorUserId, $module->name];
        $limit = self::ALLOW_RULE_CAP + 1;
        $stmt = $pdo->prepare(
            "SELECT `owner_type`, `owner_id` FROM {$qAcc} "
            . "WHERE {$where}`user_id` = ? AND `module_name` = ? AND `can_read` = 1 AND `is_deny` = 0 LIMIT {$limit}"
        );
        $stmt->execute($binds);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return count($rows) > self::ALLOW_RULE_CAP ? null : $this->partitionAllowRuleRows($rows, $hasOwnerType);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{users: list<int>, structures: list<int>}|null
     */
    private function partitionAllowRuleRows(array $rows, bool $hasOwnerType): ?array
    {
        $users = [];
        $structures = [];
        foreach ($rows as $row) {
            $type = (string) ($row['owner_type'] ?? '');
            if ($type === 'all') {
                return null;
            }
            $ownerId = (int) ($row['owner_id'] ?? 0);
            if ($type === 'user' && $ownerId > 0) {
                $users[] = $ownerId;
            } elseif ($type === 'structure' && $hasOwnerType && $ownerId > 0) {
                $structures[] = $ownerId;
            }
        }

        return ['users' => array_values(array_unique($users)), 'structures' => array_values(array_unique($structures))];
    }

    /**
     * @param array{owners: list<int>, all_statuses: bool, owner_type: ?string} $spec
     * @return list<int>|null
     */
    private function fetchOwnerIds(PDO $pdo, string $tableName, string $pkCol, string $accessCol, array $spec): ?array
    {
        $owners = array_values(array_unique($spec['owners']));
        if ($owners === []) {
            return [];
        }
        $qTable = SqlIdentifierValidator::quote($tableName);
        $qPk = SqlIdentifierValidator::quote($pkCol);
        $qAccess = SqlIdentifierValidator::quote($accessCol);
        $statusSql = $spec['all_statuses'] ? "{$qAccess} >= 1 AND {$qAccess} <= 3" : "{$qAccess} = 1";
        $typeSql = match ($spec['owner_type']) {
            'user'      => " AND (`owner_type` = 'user' OR `owner_type` IS NULL)",
            'structure' => " AND `owner_type` = 'structure'",
            default     => '',
        };
        $ph = implode(', ', array_fill(0, count($owners), '?'));
        $limit = self::VECTOR_FETCH_LIMIT;
        $stmt = $pdo->prepare(
            "SELECT {$qPk} FROM {$qTable} WHERE {$statusSql} AND `owner` IN ({$ph}){$typeSql} LIMIT {$limit}"
        );
        $stmt->execute($owners);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return count($ids) >= self::VECTOR_FETCH_LIMIT ? null : $ids;
    }

    /** @return list<int>|null */
    private function fetchCoOwnerRecordIds(PDO $pdo, ModuleMetadata $module, PermissionContext $context): ?array
    {
        $coTable = $this->coOwnerBuilder->resolveTable($module);
        if (!SqlIdentifierValidator::isValid($coTable) || !SqlTableSchemaHelper::tableExists($pdo, $coTable)) {
            return [];
        }
        $qCo = SqlIdentifierValidator::quote($coTable);
        $isCentral = str_ends_with($coTable, 'core_record_co_owners');
        $hasOwnerType = SqlTableSchemaHelper::hasColumn($pdo, $coTable, 'owner_type');
        $hasStructId = SqlTableSchemaHelper::hasColumn($pdo, $coTable, 'structure_id');
        $modSql = $isCentral ? '`module_name` = ? AND ' : '';
        $binds = $isCentral ? [$module->name] : [];

        if (!$hasOwnerType) {
            $where = "{$modSql}`user_id` = ?";
            $binds[] = $context->actorUserId;
        } elseif ($context->actorStructureIds !== [] && $hasStructId) {
            $sids = array_values($context->actorStructureIds);
            $ph = implode(', ', array_fill(0, count($sids), '?'));
            $where = "{$modSql}((`owner_type` = 'user' AND `user_id` = ?) "
                . "OR (`owner_type` = 'structure' AND `structure_id` IN ({$ph})))";
            $binds = [...$binds, $context->actorUserId, ...$sids];
        } else {
            $where = "{$modSql}(`owner_type` = 'user' OR `owner_type` IS NULL) AND `user_id` = ?";
            $binds[] = $context->actorUserId;
        }

        $limit = self::VECTOR_FETCH_LIMIT;
        $stmt = $pdo->prepare("SELECT `record_id` FROM {$qCo} WHERE {$where} LIMIT {$limit}");
        $stmt->execute($binds);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return count($ids) >= self::VECTOR_FETCH_LIMIT ? null : $ids;
    }

    /** @return list<int>|null */
    private function fetchSharedEmailRecordIds(PDO $pdo, ModuleMetadata $module, string $actorEmail): ?array
    {
        $sharedTable = $this->coOwnerBuilder->resolveSharedEmailsTable($module);
        $normEmail = strtolower(trim($actorEmail));
        if ($sharedTable === '' || $normEmail === '' || !SqlIdentifierValidator::isValid($sharedTable)) {
            return [];
        }
        $qShared = SqlIdentifierValidator::quote($sharedTable);
        $limit = self::VECTOR_FETCH_LIMIT;
        if (str_ends_with($sharedTable, '_shared')) {
            $stmt = $pdo->prepare("SELECT `record_id` FROM {$qShared} WHERE `email` = ? LIMIT {$limit}");
            $stmt->execute([$normEmail]);
        } else {
            $stmt = $pdo->prepare(
                "SELECT `record_id` FROM {$qShared} WHERE `email` = ? AND `module_name` = ? LIMIT {$limit}"
            );
            $stmt->execute([$normEmail, $module->name]);
        }
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return count($ids) >= self::VECTOR_FETCH_LIMIT ? null : $ids;
    }

    /**
     * @param list<int>                $allIds
     * @param list<int>                $availIds
     * @param array<string, mixed>     $params
     * @param-out array<string, mixed> $params
     */
    private function formatResolvedClause(
        string $alias, string $pkCol, string $accessCol, string $paramPrefix,
        array $allIds, array $availIds, array &$params,
    ): string {
        if ($allIds === [] && $availIds === []) {
            return '1 = 0';
        }
        $a = SqlIdentifierValidator::assertIdentifier($alias);
        $pk = SqlIdentifierValidator::assertIdentifier($pkCol);
        $sa = SqlIdentifierValidator::assertIdentifier($accessCol);

        if ($availIds === [] || $allIds === []) {
            $onlyAll = $availIds === [];
            $inSql = $this->bindIdPlaceholders(
                $onlyAll ? $allIds : $availIds,
                $onlyAll ? "{$paramPrefix}_sp_all" : "{$paramPrefix}_sp_av",
                $params
            );

            return $onlyAll
                ? sprintf(
                    '((`%s`.`%s` >= 1 AND `%s`.`%s` <= 3) AND `%s`.`%s` IN (%s))',
                    $a, $sa, $a, $sa, $a, $pk, $inSql
                )
                : sprintf('(`%s`.`%s` = 1 AND `%s`.`%s` IN (%s))', $a, $sa, $a, $pk, $inSql);
        }

        $unionIn = $this->bindIdPlaceholders([...$allIds, ...$availIds], "{$paramPrefix}_sp_u", $params);
        $allIn = $this->bindIdPlaceholders($allIds, "{$paramPrefix}_sp_all", $params);

        return sprintf(
            '(`%s`.`%s` IN (%s) AND (`%s`.`%s` = 1 OR (`%s`.`%s` >= 2 AND `%s`.`%s` <= 3 AND `%s`.`%s` IN (%s))))',
            $a, $pk, $unionIn, $a, $sa, $a, $sa, $a, $sa, $a, $pk, $allIn
        );
    }

    /**
     * @param list<int>                $ids
     * @param array<string, mixed>     $params
     * @param-out array<string, mixed> $params
     */
    private function bindIdPlaceholders(array $ids, string $prefix, array &$params): string
    {
        $names = [];
        foreach ($ids as $idx => $id) {
            $name = ":{$prefix}_{$idx}";
            $names[] = $name;
            $params[$name] = $id;
        }

        return implode(', ', $names);
    }
}
