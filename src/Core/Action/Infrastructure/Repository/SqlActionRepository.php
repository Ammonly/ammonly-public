<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Action\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Action\Domain\Model\ActionMetadata;
use App\Core\Action\Domain\Repository\ActionRepositoryInterface;
use PDO;

/**
 * SQL Action Repository Implementation.
 *
 * Persists and fetches action configurations from `p_core_action_records`.
 *
 * @package App\Core\Action\Infrastructure\Repository
 */
final readonly class SqlActionRepository implements ActionRepositoryInterface
{
    private string $tablePrefix;

    /**
     * SqlActionRepository constructor.
     *
     * @param PDO         $pdo         Database connection.
     * @param string|null $tablePrefix Table name prefix.
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /** {@inheritdoc} */
    public function findByCategory(string $category, ?int $moduleId = null): array
    {
        $rows = $this->queryRows(
            'WHERE `category` = :category AND `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC',
            [':category' => $category]
        );

        $actions = [];
        foreach ($rows as $row) {
            $action = ActionMetadata::fromRow($row);
            if ($action->appliesToModule($moduleId)) {
                $actions[] = $action;
            }
        }

        return $actions;
    }

    /** {@inheritdoc} */
    public function findByName(string $name, ?int $moduleId = null): ?ActionMetadata
    {
        $rows = $this->queryRows(
            'WHERE `name` = :name AND `is_active` = 1 ORDER BY `module_id` DESC, `id` ASC',
            [':name' => $name]
        );

        foreach ($rows as $row) {
            $action = ActionMetadata::fromRow($row);
            if ($action->appliesToModule($moduleId)) {
                return $action;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    private function queryRows(string $whereAndOrder, array $params): array
    {
        $tableName = $this->tablePrefix . 'core_action_records';
        $colsWithTargets = '`id`, `module_id`, `target_module_ids`, `name`, `label`, `category`, '
            . '`target_type`, `handler_key`, `icon_class`, `button_class`, `confirmation_required`, '
            . '`confirmation_message`, `sort_order`, `is_active`, `is_system`';
        $colsBase = '`id`, `module_id`, `name`, `label`, `category`, `target_type`, '
            . '`handler_key`, `icon_class`, `button_class`, `confirmation_required`, '
            . '`confirmation_message`, `sort_order`, `is_active`, `is_system`';

        try {
            return $this->fetchRows("SELECT {$colsWithTargets} FROM `{$tableName}` {$whereAndOrder}", $params);
        } catch (\PDOException) {
            return $this->fetchRows("SELECT {$colsBase} FROM `{$tableName}` {$whereAndOrder}", $params);
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    private function fetchRows(string $sql, array $params): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
