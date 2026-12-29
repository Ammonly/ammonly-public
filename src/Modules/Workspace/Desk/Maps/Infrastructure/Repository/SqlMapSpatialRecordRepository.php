<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapSpatialRecordRepositoryInterface;
use PDO;

/**
 * SQL implementation executing spatial Haversine bounding-box, hierarchy, and auth-log queries.
 */
final readonly class SqlMapSpatialRecordRepository implements MapSpatialRecordRepositoryInterface
{
    private const string SQL_ADDRESS_FIELDS = '`r`.`address_postal_code`, `r`.`address_city`, `r`.`address_country`, ';
    private const string SQL_PERSON_NAME_COLS = '`r`.`first_name`, `r`.`last_name`';
    private const string SQL_ORG_NAME_COL = '`r`.`name`';
    private const string SQL_AND_SPECIAL_ACCESS = ' AND `r`.`special_access` = 1';

    public function __construct(
        private ?PDO $pdo = null,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->pdo !== null;
    }

    public function fetchNearbyCandidateRows(
        string $table,
        bool $isPerson,
        bool $hasSpecialAccess,
        array $ownerCols,
        string $scopeSql,
        array $params,
        int $limit,
    ): array {
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($table)) {
            return [];
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $specialSql = $hasSpecialAccess ? self::SQL_AND_SPECIAL_ACCESS : '';
        $selectName = $isPerson ? self::SQL_PERSON_NAME_COLS : self::SQL_ORG_NAME_COL;
        $subName = $isPerson ? 'sub.first_name, sub.last_name' : 'sub.name';
        $subCols = "sub.id, {$subName}, sub.address_street, sub.address_building_number, "
            . 'sub.address_postal_code, sub.address_city, sub.address_country, sub.address_latitude, '
            . 'sub.address_longitude, sub.distance_km' . $ownerCols['sub'];
        $safeLimit = max(1, min($limit, 200));

        $sql = "SELECT {$subCols} FROM (SELECT `r`.`id`, {$selectName}, `r`.`address_street`, "
            . '`r`.`address_building_number`, ' . self::SQL_ADDRESS_FIELDS
            . '`r`.`address_latitude`, `r`.`address_longitude`, (6371 * acos(least(1.0, greatest(-1.0, '
            . 'cos(radians(:lat1)) * cos(radians(`r`.`address_latitude`)) * '
            . 'cos(radians(`r`.`address_longitude`) - radians(:lon)) + '
            . 'sin(radians(:lat2)) * sin(radians(`r`.`address_latitude`)))))) AS distance_km'
            . "{$ownerCols['inner']} FROM {$quotedTable} AS `r` "
            . "WHERE `r`.`address_latitude` IS NOT NULL AND `r`.`address_longitude` IS NOT NULL{$specialSql} "
            . 'AND `r`.`address_latitude` BETWEEN :min_lat AND :max_lat '
            . "AND `r`.`address_longitude` BETWEEN :min_lon AND :max_lon{$scopeSql}"
            . ") AS sub WHERE distance_km <= :radius ORDER BY distance_km ASC LIMIT {$safeLimit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function fetchHierarchyRootRow(
        string $table,
        bool $hasSpecialAccess,
        array $ownerCols,
        string $scopeSql,
        array $params,
    ): ?array {
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($table)) {
            return null;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $specialSql = $hasSpecialAccess ? self::SQL_AND_SPECIAL_ACCESS : '';
        $stmt = $this->pdo->prepare(
            "SELECT `r`.`id`, `r`.`parent_id`{$ownerCols['inner']} FROM {$quotedTable} AS `r` "
            . "WHERE `r`.`id` = :id{$specialSql}{$scopeSql} LIMIT 1"
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function fetchHierarchyMemberRows(
        string $table,
        bool $isPerson,
        bool $hasSpecialAccess,
        array $ownerCols,
        string $scopeSql,
        array $params,
    ): array {
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($table)) {
            return [];
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $specialSql = $hasSpecialAccess ? self::SQL_AND_SPECIAL_ACCESS : '';
        $nameExpr = $isPerson ? self::SQL_PERSON_NAME_COLS : self::SQL_ORG_NAME_COL;
        $columns = "`r`.`id`, {$nameExpr}, `r`.`address_street`, `r`.`address_building_number`, "
            . self::SQL_ADDRESS_FIELDS . "`r`.`address_latitude`, `r`.`address_longitude`, `r`.`parent_id`"
            . $ownerCols['inner'];

        $stmt = $this->pdo->prepare(
            "SELECT {$columns} FROM {$quotedTable} AS `r` "
            . "WHERE (`r`.`id` = :root_id OR `r`.`parent_id` = :parent_id){$specialSql}{$scopeSql} LIMIT 200"
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function fetchAuthLogRows(string $authLogTable, array $ids): array
    {
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($authLogTable)) {
            return [];
        }
        $quotedTable = SqlIdentifierValidator::quote($authLogTable);
        $cols = '`id`, `user_id`, `status`, `failure_reason`, '
            . '`login_identifier`, `ip_address`, `user_agent`, `created_at`';
        $params = [];
        $inSql = $this->buildIdInPlaceholders($ids, $params);
        $sql = $inSql !== ''
            ? "SELECT {$cols} FROM {$quotedTable} WHERE `id` IN ({$inSql})"
            : "SELECT {$cols} FROM {$quotedTable} ORDER BY `id` DESC LIMIT 100";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function fetchStandardModuleRows(
        string $table,
        bool $isPerson,
        bool $hasSpecialAccess,
        array $ownerCols,
        string $scopeSql,
        array $ids,
        array $params,
    ): array {
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($table)) {
            return [];
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $selectName = $isPerson ? self::SQL_PERSON_NAME_COLS : self::SQL_ORG_NAME_COL;
        $columns = "`r`.`id`, {$selectName}, `r`.`address_street`, `r`.`address_building_number`, "
            . self::SQL_ADDRESS_FIELDS . "`r`.`address_latitude`, `r`.`address_longitude`, `r`.`parent_id`"
            . $ownerCols['inner'];
        $specialSql = $hasSpecialAccess ? '`r`.`special_access` = 1' : '1 = 1';
        $inSql = $this->buildIdInPlaceholders($ids, $params);
        $sql = $inSql !== ''
            ? "SELECT {$columns} FROM {$quotedTable} AS `r` WHERE `r`.`id` IN ({$inSql}) AND {$specialSql}{$scopeSql}"
            : "SELECT {$columns} FROM {$quotedTable} AS `r` WHERE {$specialSql}{$scopeSql} LIMIT 200";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<int, int>      $ids
     * @param array<string, mixed> $params
     */
    private function buildIdInPlaceholders(array $ids, array &$params): string
    {
        if ($ids === []) {
            return '';
        }
        $placeholders = [];
        foreach (array_slice(array_values($ids), 0, 200) as $idx => $rawId) {
            $key = ':id_' . $idx;
            $placeholders[] = $key;
            $params[$key] = (int) $rawId;
        }

        return implode(', ', $placeholders);
    }
}
