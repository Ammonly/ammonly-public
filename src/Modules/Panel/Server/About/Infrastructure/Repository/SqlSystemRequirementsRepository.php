<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Server\About\Domain\Model\SystemRequirement;
use App\Modules\Panel\Server\About\Domain\Repository\SystemRequirementsRepositoryInterface;
use PDO;

/**
 * SQL System Requirements Repository.
 *
 * Implements persistence access for system benchmark definitions using PDO.
 *
 * @package App\Modules\Panel\Server\About\Infrastructure\Repository
 */
final readonly class SqlSystemRequirementsRepository implements SystemRequirementsRepositoryInterface
{
    private string $tablePrefix;

    /**
     * SqlSystemRequirementsRepository constructor.
     *
     * @param PDO         $pdo         Database connection instance.
     * @param string|null $tablePrefix Database table prefix.
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * {@inheritdoc}
     */
    public function getActiveRequirements(?string $category = null): array
    {
        $tableName = SqlIdentifierValidator::quote($this->tablePrefix . 'core_system_requirements');

        if ($category !== null && $category !== '') {
            $sql = "SELECT `id`, `category`, `requirement_key`, `label`, `recommended_value`, `minimum_value`,
                           `severity`, `description`, `impact_on_failure`, `sort_order`, `special_access`
                    FROM {$tableName}
                    WHERE `special_access` = 1 AND `category` = :category
                    ORDER BY `sort_order` ASC, `id` ASC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':category' => $category]);
        } else {
            $sql = "SELECT `id`, `category`, `requirement_key`, `label`, `recommended_value`, `minimum_value`,
                           `severity`, `description`, `impact_on_failure`, `sort_order`, `special_access`
                    FROM {$tableName}
                    WHERE `special_access` = 1
                    ORDER BY `category` ASC, `sort_order` ASC, `id` ASC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute();
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(
            static fn(array $row): SystemRequirement => SystemRequirement::fromArray($row),
            $rows
        );
    }

    /**
     * {@inheritdoc}
     */
    public function getRequirementByKey(string $key): ?SystemRequirement
    {
        $tableName = SqlIdentifierValidator::quote($this->tablePrefix . 'core_system_requirements');
        $sql = "SELECT `id`, `category`, `requirement_key`, `label`, `recommended_value`, `minimum_value`,
                       `severity`, `description`, `impact_on_failure`, `sort_order`, `special_access`
                FROM {$tableName}
                WHERE `requirement_key` = :key
                LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':key' => $key]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return SystemRequirement::fromArray($row);
    }
}
