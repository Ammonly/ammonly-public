<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Infrastructure SQL repository loading active tier menu route rows (`{prefix}core_menu_records`)
 * for `MenuRouteContextResolver`.
 */
final readonly class SqlMenuRouteContextRepository
{
    private const array MENU_COLS = [
        'id', 'parent_id', 'path', 'target_tier_id', 'language_code', 'is_home', 'view_access',
        'allowed_profile_ids', 'allowed_access_ids', 'sort_mode', 'module_name', 'type', 'target_type',
        'target_entity_id', 'template_id', 'sidebar_position', 'page_heading', 'show_page_heading',
        'page_heading_tag', 'meta_title', 'meta_description', 'meta_robots', 'label', 'route_url',
        'params_json', 'sort_order', 'is_active', 'special_access',
    ];

    public function __construct(
        private PDO $pdo,
        private AppTier $tier,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchActiveTierMenuRows(): array
    {
        $table = $this->tier->menuTable();
        $cols = SqlTableSchemaHelper::tableExists($this->pdo, $table)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        $selectCols = array_values(array_filter(self::MENU_COLS, static fn(string $c): bool => isset($cols[$c])));
        if ($selectCols === []) {
            return [];
        }

        $qTable = SqlIdentifierValidator::quote($table);
        $qSelect = implode(', ', array_map(SqlIdentifierValidator::quote(...), $selectCols));
        $where = [];
        if (isset($cols['is_active'])) {
            $where[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $where[] = '`special_access` = 1';
        }
        $params = [];
        if ($this->tier->isControlPlane() && isset($cols['target_tier_id'])) {
            $where[] = '`target_tier_id` = :tid';
            $params[':tid'] = $this->tier->tierId();
        }
        $whereSql = $where !== [] ? ('WHERE ' . implode(' AND ', $where)) : '';

        try {
            $stmt = $this->pdo->prepare(
                "SELECT {$qSelect} FROM {$qTable} {$whereSql} ORDER BY `sort_order` ASC, `id` ASC"
            );
            $stmt->execute($params);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlMenuRouteContextRepository] ' . $e->getMessage());

            return [];
        }
    }
}
