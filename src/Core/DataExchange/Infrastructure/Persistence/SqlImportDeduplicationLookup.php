<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Persistence;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;

use App\Core\DataExchange\Domain\Model\ImportMappingConfig;
use App\Core\Engine\Application\Query\Clause\Filter\CoOwnerClauseBuilder;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\CompanyIsolationKeyPolicy;
use App\Core\Engine\Application\Service\LiveDuplicateCheckService;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlRecordDuplicateRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use PDO;

/**
 * Chunked SQL deduplication lookup resolver for tabular imports with fail-closed tenant/owner scope enforcement.
 *
 * @package App\Core\DataExchange\Infrastructure\Persistence
 */
final readonly class SqlImportDeduplicationLookup
{
    private const string SQL_DENY = ' AND 1 = 0';

    private string $tablePrefix;
    private SecurityFilterClauseBuilder $securityBuilder;

    public function __construct(
        private PDO $pdo,
        string $tablePrefix,
        private PermissionGuard $guard,
        ?SecurityFilterClauseBuilder $securityBuilder = null
    ) {
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
        $this->securityBuilder = $securityBuilder ?? new SecurityFilterClauseBuilder(null, null, $this->pdo);
    }

    /**
     * Resolves existing record IDs matching the normalized unique keys of the current batch.
     *
     * @param list<string> $normalizedUniqueKeys Lowercased, trimmed non-empty lookup keys.
     * @return array<string, int> Normalized key => primary key ID.
     * @throws PermissionDeniedException When security context is missing.
     */
    public function findExistingIdsForChunk(
        string $tableName,
        ImportMappingConfig $config,
        array $normalizedUniqueKeys,
        ?PermissionContext $context = null,
        ?ModuleMetadata $module = null
    ): array {
        if ($context === null) {
            throw new PermissionDeniedException('Authenticated security context is required for deduplication lookup.');
        }

        $targets = $context->isAuthenticated()
            ? $this->resolveValidatedChunkTargets($tableName, $config, $normalizedUniqueKeys)
            : null;
        if ($targets === null) {
            return [];
        }

        [$fullTable, $field, $uniqueValues] = $targets;
        [$inSql, $params] = $this->buildUniqueKeyPlaceholders($uniqueValues);
        $sql = $this->buildDeduplicationSql($fullTable, $field, $inSql, $context, $module, $params);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $lookup = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $key = strtolower(trim((string) ($row[$field] ?? '')));
            if ($key !== '') {
                $lookup[$key] = (int) $row['id'];
            }
        }
        $stmt->closeCursor();

        return $lookup + $this->findFingerprintIdsForUnmatchedKeys(
            $fullTable,
            $field,
            $uniqueValues,
            $lookup,
            $context,
            $module
        );
    }

    /**
     * @param list<string>       $uniqueValues
     * @param array<string, int> $alreadyMatched
     * @return array<string, int>
     */
    private function findFingerprintIdsForUnmatchedKeys(
        string $fullTable,
        string $field,
        array $uniqueValues,
        array $alreadyMatched,
        PermissionContext $context,
        ?ModuleMetadata $module,
    ): array {
        $fpTable = $this->tablePrefix . 'core_duplicate_fingerprints';
        $fieldMeta = (
            $module !== null
            && $module->id > 0
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $fpTable) !== []
        )
            ? (new SqlRecordDuplicateRepository($this->pdo, $this->tablePrefix))
                ->loadFieldMetadata($this->tablePrefix, $module->id, $field)
            : null;
        if ($module === null || $fieldMeta === null) {
            return [];
        }

        $live = new LiveDuplicateCheckService($this->pdo, $this->guard, $this->tablePrefix);
        $hashToKey = [];
        foreach ($uniqueValues as $uk) {
            if (!isset($alreadyMatched[$uk])) {
                [, $hashes] = $live->computeValueAndTokenHashes($fieldMeta, $uk, [], true);
                foreach ($hashes as $h) {
                    $hashToKey[$h][] = $uk;
                }
            }
        }
        if ($hashToKey === []) {
            return [];
        }

        [$inHashes, $params] = $this->buildUniqueKeyPlaceholders(array_keys($hashToKey));
        $params[':_fp_mid'] = $module->id;
        $params[':_fp_fk'] = $field;
        $quotedFp = SqlIdentifierValidator::quote($fpTable);
        $quotedTbl = SqlIdentifierValidator::quote($fullTable);
        $secClause = $this->buildSecurityScopeSql($fullTable, '`t`', $context, $module, $params);
        $sql = "SELECT `fp`.`token_hash`, `t`.`id` FROM {$quotedFp} AS `fp` "
            . "INNER JOIN {$quotedTbl} AS `t` ON `t`.`id` = `fp`.`record_id` "
            . 'WHERE `fp`.`module_id` = :_fp_mid AND `fp`.`field_key` = :_fp_fk '
            . "AND `fp`.`special_access` = 1 AND `fp`.`token_hash` IN ({$inHashes}){$secClause}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $extra = [];
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $th = (string) ($r['token_hash'] ?? '');
            foreach ($hashToKey[$th] ?? [] as $origKey) {
                $extra[$origKey] ??= (int) $r['id'];
            }
        }
        $stmt->closeCursor();

        return $extra;
    }

    /**
     * @param list<string> $uniqueValues
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildUniqueKeyPlaceholders(array $uniqueValues): array
    {
        $placeholders = [];
        $params = [];
        foreach ($uniqueValues as $idx => $val) {
            $ph = ':uk_' . $idx;
            $placeholders[] = $ph;
            $params[$ph] = $val;
        }

        return [implode(', ', $placeholders), $params];
    }

    /** @param array<string, mixed> $params */
    private function buildDeduplicationSql(
        string $fullTable,
        string $field,
        string $inSql,
        PermissionContext $context,
        ?ModuleMetadata $module,
        array &$params
    ): string {
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $rawAlias = ($module !== null && SqlIdentifierValidator::isValid($module->tableAlias))
            ? $module->tableAlias
            : 't';
        $quotedTable = SqlIdentifierValidator::quote($fullTable);
        $quotedField = SqlIdentifierValidator::quote($field);
        $quotedAlias = SqlIdentifierValidator::quote($rawAlias);
        $whereCol = $isSqlite
            ? "LOWER(TRIM(CAST({$quotedAlias}.{$quotedField} AS TEXT)))"
            : "{$quotedAlias}.{$quotedField}";
        $secClause = $this->buildSecurityScopeSql($fullTable, $quotedAlias, $context, $module, $params);

        return "SELECT {$quotedAlias}.`id`, {$quotedAlias}.{$quotedField} FROM {$quotedTable} AS {$quotedAlias} "
            . "WHERE {$whereCol} IN ({$inSql}){$secClause}";
    }

    /** @param array<string, mixed> $params */
    private function buildSecurityScopeSql(
        string $fullTable,
        string $quotedAlias,
        PermissionContext $context,
        ?ModuleMetadata $module,
        array &$params
    ): string {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $fullTable);
        $clauses = [];

        $companySql = $this->resolveHelpdeskCompanyPredicate($quotedAlias, $cols, $context, $module, $params);
        if ($companySql === self::SQL_DENY) {
            return self::SQL_DENY;
        }
        if ($companySql !== '') {
            $clauses[] = $companySql;
        }
        if (isset($cols['special_access'])) {
            $clauses[] = $this->guard->canTool($context, 'bypass_owner_scope')
                ? "{$quotedAlias}.`special_access` != 3"
                : "{$quotedAlias}.`special_access` = 1";
        }

        $ownerSql = $this->resolveOwnerPredicate($fullTable, $quotedAlias, $cols, $context, $module, $params);
        if ($ownerSql !== '') {
            $clauses[] = $ownerSql;
        }

        return $clauses === [] ? '' : ' AND ' . implode(' AND ', $clauses);
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $params
     */
    private function resolveHelpdeskCompanyPredicate(
        string $quotedAlias,
        array $cols,
        PermissionContext $context,
        ?ModuleMetadata $module,
        array &$params
    ): string {
        $modName = $module !== null ? $module->name : 'helpdesk';
        if (
            !TierAccessPolicy::hasCompanyIsolationForContext($context)
            || $this->guard->canView($context, 'all_companies', $modName)
        ) {
            return '';
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return self::SQL_DENY;
        }
        $tenantCol = CompanyIsolationKeyPolicy::tenantColumn(
            $modName,
            $cols === [] || isset($cols['company_id'])
        );
        if ($tenantCol !== null) {
            $params[':_dedup_cid'] = $context->actorCompanyId;
        }

        return $tenantCol !== null
            ? "{$quotedAlias}." . SqlIdentifierValidator::quote($tenantCol) . ' = :_dedup_cid'
            : '';
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $params
     */
    private function resolveOwnerPredicate(
        string $fullTable,
        string $quotedAlias,
        array $cols,
        PermissionContext $context,
        ?ModuleMetadata $module,
        array &$params
    ): string {
        $applyOwner = $module !== null
            ? $this->guard->shouldApplyOwnerScope($module, $context)
            : ($context->ownerScopeEnabled && !$this->guard->canTool($context, 'bypass_owner_scope'));
        if (!$applyOwner || ($cols !== [] && !isset($cols['owner']))) {
            return '';
        }

        if ($module !== null && $this->canUseFullSecurityBuilder($module, $fullTable)) {
            return $this->securityBuilder->buildOwnerCondition($module->withTableName($fullTable), $context, $params);
        }

        $params[':_dedup_uid'] = $context->actorUserId;
        $ownerSql = "{$quotedAlias}.`owner` = :_dedup_uid";
        $coOwnerSql = $module === null ? null : (new CoOwnerClauseBuilder($this->pdo))->buildTablePredicate(
            $module->withTableName($fullTable),
            trim($quotedAlias, '`'),
            '_dedup_co',
            $context->actorUserId,
            $params
        );

        return $coOwnerSql === null ? $ownerSql : '(' . $ownerSql . ' OR ' . $coOwnerSql . ')';
    }

    private function canUseFullSecurityBuilder(ModuleMetadata $module, string $fullTable): bool
    {
        $scoped = $module->withTableName($fullTable);
        $coTable = $this->securityBuilder->resolveCoOwnersTable($scoped);
        $userOwnersTable = $this->tablePrefix . 'core_access_user_owners';

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $coTable) !== []
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $userOwnersTable) !== [];
    }

    /**
     * @param list<string> $normalizedUniqueKeys
     * @return array{0: string, 1: string, 2: list<string>}|null
     */
    private function resolveValidatedChunkTargets(
        string $tableName,
        ImportMappingConfig $config,
        array $normalizedUniqueKeys
    ): ?array {
        $hasRowUpdateOverride = in_array(ImportMappingConfig::DECISION_UPDATE, $config->rowDecisions, true);
        if (
            ($config->deduplicationStrategy === ImportMappingConfig::STRATEGY_INSERT_ALL && !$hasRowUpdateOverride)
            || $config->uniqueIdentifierField === null
            || $normalizedUniqueKeys === []
        ) {
            return null;
        }

        $field = (string) preg_replace('/\W/', '', $config->uniqueIdentifierField);
        $fullTable = str_starts_with($tableName, $this->tablePrefix)
            ? $tableName
            : $this->tablePrefix . $tableName;
        $uniqueValues = array_values(array_unique(array_filter(
            $normalizedUniqueKeys,
            static fn(string $v): bool => $v !== ''
        )));

        if (
            !SqlIdentifierValidator::isValid($field)
            || !SqlIdentifierValidator::isValid($fullTable)
            || $uniqueValues === []
        ) {
            return null;
        }

        return [$fullTable, $field, $uniqueValues];
    }
}
