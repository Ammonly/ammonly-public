<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Infrastructure SQL repository executing duplicate-detection read queries strictly within the active tier.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlRecordDuplicateRepository
{
    private const array VALID_PREFIXES = ['p_', 'h_', 'c_', 's_'];

    private string $defaultPrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $defaultPrefix = null,
    ) {
        $this->defaultPrefix = $this->resolvePrefix($defaultPrefix, false);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolveModuleRow(?string $prefix, string $mod): ?array
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $modTable = $resolvedPrefix . 'core_module_records';
        if ($this->pdo === null || SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable) === []) {
            return null;
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `table_name` FROM ' . SqlIdentifierValidator::quote($modTable)
                . ' WHERE `name` = :m LIMIT 1'
            );
            if ($stmt !== false) {
                $stmt->execute([':m' => $mod]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $table = is_array($row) ? trim((string) ($row['table_name'] ?? '')) : '';
                if (is_array($row) && $table !== '' && str_starts_with($table, $resolvedPrefix)) {
                    return $row;
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::resolveModuleRow] ' . $e->getMessage());
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function fetchUniqueFieldKeys(?string $prefix, int $moduleId): array
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $fldTable = $resolvedPrefix . 'core_field_records';
        if ($this->pdo === null
            || $moduleId <= 0
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $fldTable) === []
        ) {
            return [];
        }
        $keys = [];

        try {
            $stmt = $this->pdo->prepare(
                'SELECT `field_key` FROM ' . SqlIdentifierValidator::quote($fldTable)
                . ' WHERE `module_id` = :mid AND (`is_unique` = 1 OR `uitype_id` IN (1003, 1004))'
            );
            if ($stmt !== false) {
                $stmt->execute([':mid' => $moduleId]);
                $keys = array_values(array_filter($stmt->fetchAll(PDO::FETCH_COLUMN), 'is_string'));
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::fetchUniqueFieldKeys] ' . $e->getMessage());
        }

        return $keys;
    }

    /**
     * Loads optional tenant/tier-configured duplicate identifier keys from `*_core_settings_records`.
     *
     * @return list<string>|null
     */
    public function fetchConfiguredDuplicateKeys(?string $prefix): ?array
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $setTable = $resolvedPrefix . 'core_settings_records';
        if ($this->pdo === null || SqlTableSchemaHelper::getTableColumns($this->pdo, $setTable) === []) {
            return null;
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT `setting_value` FROM ' . SqlIdentifierValidator::quote($setTable)
                . " WHERE `setting_key` = 'engine.duplicate_candidate_keys' LIMIT 1"
            );
            if ($stmt !== false) {
                $stmt->execute();
                $raw = trim((string) $stmt->fetchColumn());
                if ($raw !== '') {
                    $decoded = json_decode($raw, true);
                    $items = is_array($decoded) ? $decoded : explode(',', $raw);

                    return array_values(array_filter(array_map('trim', array_map('strval', $items))));
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::fetchConfiguredDuplicateKeys] ' . $e->getMessage());
        }

        return null;
    }

    /**
     * @param array<string, mixed>  $cols
     * @param array<string, string> $matchFields
     * @return list<array<string, mixed>>
     */
    public function queryMatchingSiblingRows(
        string $table,
        array $cols,
        int $recordId,
        array $matchFields,
        ?string $titleCol,
    ): array {
        if ($this->pdo === null || $matchFields === []) {
            return [];
        }
        $orParts = [];
        $params = [':self_id' => $recordId];
        $idx = 0;
        foreach ($matchFields as $col => $val) {
            $pKey = ':m_' . $idx++;
            $orParts[] = 'LOWER(' . SqlIdentifierValidator::quote($col) . ') = LOWER(' . $pKey . ')';
            $params[$pKey] = $val;
        }

        $baseCols = ['id', $titleCol, 'owner', 'co_owners', 'company_id', 'special_access'];
        $sel = array_values(array_unique(array_filter(
            array_merge($baseCols, array_keys($matchFields)),
            static fn(?string $c): bool => $c !== null && isset($cols[$c])
        )));
        $colSql = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $sel));
        $saClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $sql = "SELECT {$colSql} FROM " . SqlIdentifierValidator::quote($table)
             . ' WHERE `id` != :self_id' . $saClause . ' AND (' . implode(' OR ', $orParts) . ') '
             . 'ORDER BY `id` ASC LIMIT 10';

        $rows = [];
        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt !== false) {
                $stmt->execute($params);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordDuplicateRepository::queryMatchingSiblingRows] ' . $e->getMessage());
        }

        return $rows;
    }

    private function resolvePrefix(?string $prefix, bool $useDefault = true): string
    {
        $candidate = $prefix !== null ? trim($prefix) : '';
        if (in_array($candidate, self::VALID_PREFIXES, true)) {
            return $candidate;
        }
        if ($useDefault && in_array($this->defaultPrefix, self::VALID_PREFIXES, true)) {
            return $this->defaultPrefix;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return in_array($resolved, self::VALID_PREFIXES, true) ? $resolved : 'p_';
    }
}
