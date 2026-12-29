<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineCalendarQueryRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use PDOException;

/**
 * PDO-backed implementation of {@see EngineCalendarQueryRepositoryInterface}.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineCalendarQueryRepository implements EngineCalendarQueryRepositoryInterface
{
    private const string COL_SPECIAL_ACCESS = 'special_access';

    public function __construct(private PDO $pdo) {}

    /** {@inheritdoc} */
    public function findTeamMemberUserIds(string $prefix, int $actorUserId): array
    {
        $ids = $actorUserId > 0 ? [$actorUserId] : [];
        $relTable = "{$prefix}rel_users_structure";
        if ($actorUserId > 0 && SqlTableSchemaHelper::getTableColumns($this->pdo, $relTable) !== []) {
            $safeRel = SqlIdentifierValidator::quote($relTable);
            $sql = "SELECT DISTINCT `r2`.`user_id` FROM {$safeRel} `r1` "
                . "INNER JOIN {$safeRel} `r2` ON `r2`.`structure_id` = `r1`.`structure_id` "
                . 'WHERE `r1`.`user_id` = :actor_uid LIMIT 500';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':actor_uid' => $actorUserId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $peerId) {
                if ((int) $peerId > 0) {
                    $ids[] = (int) $peerId;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /** {@inheritdoc} */
    public function fetchActiveCalendarFacetRows(): array
    {
        $panel = AppTier::panel();
        $p = $panel->prefix();
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $panel->coreTable('picklist_value_records')) === []) {
            return [];
        }
        $sql = 'SELECT `p`.`name` AS `picklist_name`, `v`.`value`, `v`.`label`, `v`.`color`, `v`.`icon_class` '
            . "FROM `{$p}core_picklist_records` `p` "
            . "INNER JOIN `{$p}core_picklist_value_records` `v` ON `v`.`picklist_id` = `p`.`id` "
            . "WHERE `p`.`name` IN ('calendar_event_type', 'calendar_status') AND `v`.`is_active` = 1 "
            . 'ORDER BY `v`.`sort_order` ASC, `v`.`id` ASC';
        $stmt = $this->pdo->query($sql);

        /** @var list<array<string, mixed>> */
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /** {@inheritdoc} */
    public function fetchUserDirectoryPageRows(
        string $userTable,
        array $userCols,
        string $userWhere,
        array $userParams,
        array $pinnedIds,
        array $window,
    ): array {
        $safeUserTable = SqlIdentifierValidator::quote($userTable);
        $selectCols = ['`u`.`id`', '`u`.`username`', '`u`.`email`'];
        foreach (['first_name', 'last_name', 'c_cn', 'color', 'status', self::COL_SPECIAL_ACCESS] as $optCol) {
            if (in_array($optCol, $userCols, true)) {
                $selectCols[] = "`u`.`{$optCol}`";
            }
        }
        $orderParts = [];
        if ($pinnedIds !== []) {
            $pinPh = [];
            foreach ($pinnedIds as $idx => $pid) {
                $ph = ':_cal_pin_' . $idx;
                $pinPh[] = $ph;
                $userParams[$ph] = $pid;
            }
            $orderParts[] = 'CASE WHEN `u`.`id` IN (' . implode(', ', $pinPh) . ') THEN 0 ELSE 1 END ASC';
        }
        if (in_array('status', $userCols, true)) {
            $orderParts[] = "CASE WHEN `u`.`status` = 'active' THEN 0 ELSE 1 END ASC";
        }
        $orderParts[] = '`u`.`username` ASC';

        $fetchLimit = max(1, $window['limit']);
        $offset = max(0, $window['offset']);
        $sql = 'SELECT ' . implode(', ', $selectCols)
            . " FROM {$safeUserTable} `u` WHERE {$userWhere}"
            . ' ORDER BY ' . implode(', ', $orderParts)
            . " LIMIT {$fetchLimit} OFFSET {$offset}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($userParams);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function fetchBoundedUserEventCounts(
        string $tableName,
        string $tableAlias,
        array $userIds,
        string $filterWhere,
        array $filterParams,
        array $dateRange,
    ): array {
        if ($userIds === []) {
            return [];
        }
        $params = $filterParams;
        $inPh = [];
        foreach (array_values($userIds) as $idx => $uid) {
            $ph = ':_cal_cnt_u_' . $idx;
            $inPh[] = $ph;
            $params[$ph] = $uid;
        }
        $safeAlias = SqlIdentifierValidator::quote($tableAlias);
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $calCols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName));

        $where = "{$safeAlias}.`owner` IN (" . implode(', ', $inPh) . ')';
        if ($calCols === [] || in_array(self::COL_SPECIAL_ACCESS, $calCols, true)) {
            $where .= " AND {$safeAlias}.`special_access` = 1";
        }
        if ($dateRange['start'] !== null && $dateRange['end'] !== null) {
            $where .= " AND ({$safeAlias}.`start_date` <= :_cal_cnt_end"
                . " AND {$safeAlias}.`end_date` >= :_cal_cnt_start)";
            $params[':_cal_cnt_start'] = $dateRange['start'];
            $params[':_cal_cnt_end'] = $dateRange['end'];
        }
        if ($filterWhere !== '') {
            $where .= " AND ({$filterWhere})";
        }

        $sql = "SELECT {$safeAlias}.`owner` AS `owner_id`, COUNT({$safeAlias}.`id`) AS `events_count` "
            . "FROM {$safeTable} {$safeAlias} WHERE {$where} GROUP BY {$safeAlias}.`owner`";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($row['owner_id'])) {
                $counts[(int) $row['owner_id']] = (int) ($row['events_count'] ?? 0);
            }
        }

        return $counts;
    }

    /** {@inheritdoc} */
    public function findDeclaredTemporalFieldKeys(
        string $activePrefix,
        int $moduleId,
        array $temporalUiTypeIds,
    ): ?array {
        $fieldTable = $activePrefix . 'core_field_records';
        $fCols = $moduleId > 0 ? SqlTableSchemaHelper::getTableColumns($this->pdo, $fieldTable) : [];
        if (!isset($fCols['module_id'], $fCols['field_key'], $fCols['uitype_id']) || $temporalUiTypeIds === []) {
            return null;
        }

        return $this->queryDeclaredTemporalFields($fieldTable, $moduleId, $temporalUiTypeIds);
    }

    /**
     * @param list<int> $temporalUiTypeIds
     * @return list<string>|null
     */
    private function queryDeclaredTemporalFields(
        string $fieldTable,
        int $moduleId,
        array $temporalUiTypeIds,
    ): ?array {
        try {
            $quoted = SqlIdentifierValidator::quote($fieldTable);
            $cntStmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$quoted} WHERE `module_id` = :mid");
            $cntStmt->execute([':mid' => $moduleId]);
            if ((int) $cntStmt->fetchColumn() === 0) {
                return null;
            }
            $inList = implode(',', array_map('intval', $temporalUiTypeIds));
            $stmt = $this->pdo->prepare(
                "SELECT `field_key` FROM {$quoted} WHERE `module_id` = :mid AND `uitype_id` IN ({$inList})"
            );
            $stmt->execute([':mid' => $moduleId]);

            return array_values(array_filter(
                array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)),
                static fn(string $k): bool => $k !== '' && SqlIdentifierValidator::isValid($k)
            ));
        } catch (PDOException $e) {
            error_log('[SqlEngineCalendarQueryRepository::findDeclaredTemporalFieldKeys] ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function probeActiveModuleCalendarMetadata(string $prefix, string $moduleName): ?array
    {
        $modTable = $prefix . 'core_module_records';
        $modCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable);
        if ($modCols === []) {
            return null;
        }
        $selectCols = ['`table_name`', '`route_url`'];
        foreach (['id', 'calendar_config_json'] as $optCol) {
            if (isset($modCols[$optCol])) {
                $selectCols[] = "`{$optCol}`";
            }
        }
        try {
            $stmt = $this->pdo->prepare(
                'SELECT ' . implode(', ', $selectCols) . ' FROM ' . SqlIdentifierValidator::quote($modTable)
                . ' WHERE `name` = :mod AND `is_active` = 1 LIMIT 1'
            );
            $stmt->execute([':mod' => $moduleName]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $tblName = is_array($row) ? (string) ($row['table_name'] ?? '') : '';
            if (
                is_array($row)
                && $tblName !== ''
                && SqlIdentifierValidator::isValid($tblName)
                && str_starts_with($tblName, $prefix)
            ) {
                $modId = isset($row['id']) ? (int) $row['id'] : 0;

                return [
                    'id'              => $modId,
                    'table'           => $tblName,
                    'route'           => (string) ($row['route_url'] ?? ('/' . str_replace('_', '-', $moduleName))),
                    'calendar_config' => $this->decodeJsonObject($row['calendar_config_json'] ?? null),
                    'title_field'     => $modId > 0
                        ? SqlModuleCatalogReader::queryPrimaryTitleField(
                            $this->pdo,
                            $prefix . 'core_field_records',
                            $modId
                        )
                        : null,
                ];
            }
        } catch (PDOException $e) {
            error_log('[SqlEngineCalendarQueryRepository::probeActiveModuleCalendarMetadata] ' . $e->getMessage());
        }

        return null;
    }

    /** {@inheritdoc} */
    public function queryProjectedCalendarRows(
        string $table,
        string $colSql,
        array $whereClauses,
        array $params,
        string $startCol,
        int $limit,
    ): array {
        $safeLimit = max(1, min(5000, $limit));
        $sql = "SELECT {$colSql} FROM " . SqlIdentifierValidator::quote($table) . ' AS `r`'
            . ' WHERE ' . implode(' AND ', $whereClauses)
            . ' ORDER BY `r`.' . SqlIdentifierValidator::quote($startCol) . " ASC LIMIT {$safeLimit}";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlEngineCalendarQueryRepository::queryProjectedCalendarRows] ' . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function queryModuleCalendarEventRows(
        string $tableName,
        string $tableAlias,
        string $selectCols,
        string $whereSql,
        array $params,
        string $startCol,
        int $limit,
    ): array {
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safeAlias = SqlIdentifierValidator::quote($tableAlias);
        $startColSql = SqlIdentifierValidator::quote($startCol);
        $safeLimit = max(1, min(5000, $limit));
        $sql = "SELECT {$selectCols} FROM {$safeTable} {$safeAlias} "
            . "WHERE {$whereSql} ORDER BY {$safeAlias}.{$startColSql} ASC LIMIT {$safeLimit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function queryRelatedCalendarEventRows(
        string $calTable,
        string $usersTable,
        string $whereClause,
        array $params,
        int $limit,
    ): array {
        $safeLimit = max(1, min(5000, $limit));
        $safeCalTable = SqlIdentifierValidator::quote($calTable);
        $safeUsersTable = SqlIdentifierValidator::quote($usersTable);
        $sql = 'SELECT `cal`.`id`, `cal`.`subject`, `cal`.`start_date`, `cal`.`end_date`, '
            . '`cal`.`is_all_day`, `cal`.`status`, `cal`.`event_type`, `cal`.`priority`, '
            . '`cal`.`color`, `cal`.`location`, `cal`.`meeting_url`, `u`.`username` AS `owner_name` '
            . "FROM {$safeCalTable} `cal` LEFT JOIN {$safeUsersTable} `u` ON `u`.`id` = `cal`.`owner` "
            . "WHERE {$whereClause} ORDER BY `cal`.`start_date` DESC LIMIT {$safeLimit}";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('Failed to fetch related calendar events: ' . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function findActiveCalendarEventById(string $table, array $cols, int $parentId): ?array
    {
        if ($cols === [] || $parentId <= 0) {
            return null;
        }
        $safeTable = SqlIdentifierValidator::quote($table);
        $saClause = in_array(self::COL_SPECIAL_ACCESS, $cols, true) ? ' AND `special_access` = 1' : '';
        $colSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
        $stmt = $this->pdo->prepare("SELECT {$colSql} FROM {$safeTable} WHERE `id` = :id{$saClause} LIMIT 1");
        $stmt->execute([':id' => $parentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function updateCalendarEventStatus(string $table, array $cols, int $parentId, string $status): void
    {
        $safeTable = SqlIdentifierValidator::quote($table);
        $sa = ($cols === [] || in_array(self::COL_SPECIAL_ACCESS, $cols, true)) ? ' AND `special_access` = 1' : '';
        $stmt = $this->pdo->prepare("UPDATE {$safeTable} SET `status` = :status WHERE `id` = :id{$sa}");
        $stmt->execute([':status' => $status, ':id' => $parentId]);
    }

    /** @return array<string, mixed> */
    private function decodeJsonObject(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : [];
    }
}
