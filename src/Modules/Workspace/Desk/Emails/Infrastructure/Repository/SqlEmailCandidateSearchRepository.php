<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\EmailCandidateSearchRepositoryInterface;
use PDO;

/**
 * SQL implementation for CBAC/BOLA-scoped CRM candidate typeahead searches across tier tables.
 */
final readonly class SqlEmailCandidateSearchRepository implements EmailCandidateSearchRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public function isModuleTableAvailable(string $moduleName): bool
    {
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if (!in_array($driver, ['mysql', 'sqlite'], true)) {
            return true;
        }

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $this->moduleTable($moduleName)) !== [];
    }

    public function searchContacts(
        string $query,
        int $limit,
        string $ownerScopeSql = '',
        array $ownerScopeParams = [],
    ): array {
        $table = $this->moduleTable('contacts');
        $quotedTable = SqlIdentifierValidator::quote($table);
        $term = SqlParameterSanitizer::likeContains($query);
        $params = array_merge([':q1' => $term, ':q2' => $term, ':q3' => $term], $ownerScopeParams);
        $accessPrefix = $this->buildActiveAccessPrefix($table);
        $safeLimit = max(1, min(50, $limit));
        $sql = "SELECT `r`.`id`, `r`.`first_name`, `r`.`last_name`, `r`.`email` FROM {$quotedTable} `r` "
            . "WHERE {$accessPrefix}(`r`.`first_name` LIKE :q1 OR `r`.`last_name` LIKE :q2 OR `r`.`email` LIKE :q3)"
            . "{$ownerScopeSql} LIMIT {$safeLimit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }
            $email = (string) ($row['email'] ?? '');
            $name = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
            $results[] = [
                'id'      => (int) ($row['id'] ?? 0),
                'name'    => $name !== '' ? $name : $email,
                'subtext' => $email,
                'type'    => 'contact',
            ];
        }

        return $results;
    }

    public function searchCompanies(
        string $query,
        int $limit,
        string $defaultSubtext,
        string $ownerScopeSql = '',
        array $ownerScopeParams = [],
    ): array {
        $table = $this->moduleTable('companies');
        $quotedTable = SqlIdentifierValidator::quote($table);
        $term = SqlParameterSanitizer::likeContains($query);
        $params = array_merge([':q1' => $term, ':q2' => $term, ':q3' => $term], $ownerScopeParams);
        $accessPrefix = $this->buildActiveAccessPrefix($table);
        $safeLimit = max(1, min(50, $limit));
        $sql = "SELECT `r`.`id`, `r`.`name`, `r`.`tax_identifier`, `r`.`email`, `r`.`website` FROM {$quotedTable} `r` "
            . "WHERE {$accessPrefix}"
            . "(`r`.`name` LIKE :q1 OR `r`.`tax_identifier` LIKE :q2 OR `r`.`email` LIKE :q3)"
            . "{$ownerScopeSql} LIMIT {$safeLimit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }
            $sub = $this->firstNonEmptyString($row, ['tax_identifier', 'website', 'email']);
            $results[] = [
                'id'      => (int) ($row['id'] ?? 0),
                'name'    => (string) ($row['name'] ?? ''),
                'subtext' => $sub !== '' ? $sub : $defaultSubtext,
                'type'    => 'company',
            ];
        }

        return $results;
    }

    public function searchPartners(
        string $query,
        int $limit,
        string $defaultSubtext,
        string $ownerScopeSql = '',
        array $ownerScopeParams = [],
    ): array {
        $table = $this->moduleTable('partners');
        $quotedTable = SqlIdentifierValidator::quote($table);
        $term = SqlParameterSanitizer::likeContains($query);
        $params = array_merge([':q1' => $term, ':q2' => $term], $ownerScopeParams);
        $accessPrefix = $this->buildActiveAccessPrefix($table);
        $safeLimit = max(1, min(50, $limit));
        $sql = "SELECT `r`.`id`, `r`.`name`, `r`.`email`, `r`.`website` FROM {$quotedTable} `r` "
            . "WHERE {$accessPrefix}(`r`.`name` LIKE :q1 OR `r`.`email` LIKE :q2)"
            . "{$ownerScopeSql} LIMIT {$safeLimit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }
            $sub = $this->firstNonEmptyString($row, ['email', 'website']);
            $results[] = [
                'id'      => (int) ($row['id'] ?? 0),
                'name'    => (string) ($row['name'] ?? ''),
                'subtext' => $sub !== '' ? $sub : $defaultSubtext,
                'type'    => 'partner',
            ];
        }

        return $results;
    }

    public function searchModuleCandidates(
        string $type,
        string $moduleName,
        array $candidateColumns,
        string $query,
        int $limit,
        string $subtext,
        array $options = [],
    ): array {
        $table = $this->moduleTable($moduleName);
        $validCols = $this->resolveCandidateColumns($table, $candidateColumns, !empty($options['filter_schema']));
        if ($validCols === []) {
            return [];
        }

        $term = SqlParameterSanitizer::likeContains($query);
        $params = is_array($options['owner_scope_params'] ?? null) ? $options['owner_scope_params'] : [];
        $likes = [];
        $selectCols = [];
        foreach ($validCols as $idx => $col) {
            $quotedCol = SqlIdentifierValidator::quote($col);
            $paramKey = ':cq' . $idx;
            $params[$paramKey] = $term;
            $likes[] = "`r`.{$quotedCol} LIKE {$paramKey}";
            $selectCols[] = "`r`.{$quotedCol}";
        }

        $quotedTable = SqlIdentifierValidator::quote($table);
        $ownerScopeSql = (string) ($options['owner_scope_sql'] ?? '');
        $safeLimit = max(1, min(50, $limit));
        $whereMatch = count($likes) === 1 ? $likes[0] : '(' . implode(' OR ', $likes) . ')';
        $sql = 'SELECT `r`.`id`, ' . implode(', ', $selectCols) . " FROM {$quotedTable} `r` WHERE "
            . $this->buildActiveAccessPrefix($table) . $whereMatch . "{$ownerScopeSql} LIMIT {$safeLimit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $this->hydrateCandidateRows($stmt, $validCols, $subtext, $type);
    }

    /**
     * @param list<string> $candidateColumns
     * @return list<string>
     */
    private function resolveCandidateColumns(string $table, array $candidateColumns, bool $filterSchema): array
    {
        if (!$filterSchema) {
            return $candidateColumns;
        }
        $schemaCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);

        return array_values(array_filter(
            $candidateColumns,
            static fn(string $col): bool => $schemaCols === [] || isset($schemaCols[$col])
        ));
    }

    /**
     * @param \PDOStatement $stmt
     * @param list<string>  $validCols
     * @return list<array{id: int, name: string, subtext: string, type: string}>
     */
    private function hydrateCandidateRows(\PDOStatement $stmt, array $validCols, string $subtext, string $type): array
    {
        $results = [];
        $isSingleCol = count($validCols) === 1;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $name = $isSingleCol
                ? (string) ($row[$validCols[0]] ?? '')
                : $this->joinDistinctColumnValues($row, $validCols, $id);
            $results[] = [
                'id'      => $id,
                'name'    => $name,
                'subtext' => $subtext,
                'type'    => $type,
            ];
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $cols
     */
    private function joinDistinctColumnValues(array $row, array $cols, int $fallbackId): string
    {
        $parts = [];
        foreach ($cols as $col) {
            $val = trim((string) ($row[$col] ?? ''));
            if ($val !== '' && !in_array($val, $parts, true)) {
                $parts[] = $val;
            }
        }

        return $parts !== [] ? implode(' ', $parts) : ('#' . $fallbackId);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $keys
     */
    private function firstNonEmptyString(array $row, array $keys): string
    {
        foreach ($keys as $key) {
            $val = trim((string) ($row[$key] ?? ''));
            if ($val !== '') {
                return $val;
            }
        }

        return '';
    }

    private function moduleTable(string $moduleName): string
    {
        return $this->tablePrefix . 'mod_' . $moduleName . '_records';
    }

    private function buildActiveAccessPrefix(string $table): string
    {
        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

        return (!$isSqlite || SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access'))
            ? '`r`.`special_access` = 1 AND '
            : '';
    }
}
