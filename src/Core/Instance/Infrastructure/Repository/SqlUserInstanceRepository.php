<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Domain\Repository\UserInstanceRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * SQL Implementation of UserInstanceRepositoryInterface.
 *
 * @package App\Core\Instance\Infrastructure\Repository
 */
final readonly class SqlUserInstanceRepository implements UserInstanceRepositoryInterface
{
    private string $table;

    /**
     * SqlUserInstanceRepository constructor.
     *
     * @param PDO         $pdo    Database connection.
     * @param string|null $prefix Table prefix or explicit table name.
     */
    public function __construct(
        private PDO $pdo,
        ?string $prefix = null
    ) {
        if ($prefix !== null && !str_contains($prefix, 'core_tiers')) {
            $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');
            $resolvedTable = $safePrefix . 'mod_user_instances_records';
        } else {
            $resolvedTable = $prefix ?? ((new TierPrefixResolver())->resolvePrefix() . 'core_tiers');
        }
        $this->table = SqlIdentifierValidator::assertIdentifier($resolvedTable, 'table');
    }

    /**
     * @inheritDoc
     */
    public function findById(int $id): ?UserInstance
    {
        try {
            $bearerCol = $this->hasColumn('api_bearer_token') ? '`api_bearer_token`' : "'' AS `api_bearer_token`";
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `name`, `environment`, `api_base_url`, {$bearerCol}, " .
                "`is_active`, `description` FROM `{$this->table}` WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return ($row !== false) ? UserInstance::fromRow($row) : null;
        } catch (\Exception $e) {
            error_log('[SqlUserInstanceRepository] findById notice: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @inheritDoc
     */
    public function findAllActive(): array
    {
        try {
            $bearerCol = $this->hasColumn('api_bearer_token') ? '`api_bearer_token`' : "'' AS `api_bearer_token`";
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `name`, `environment`, `api_base_url`, {$bearerCol}, " .
                "`is_active`, `description` FROM `{$this->table}` WHERE `is_active` = 1 ORDER BY `id` ASC"
            );
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $instances = [];
            foreach ($rows as $row) {
                $instances[] = UserInstance::fromRow($row);
            }

            return $instances;
        } catch (\Exception $e) {
            error_log('[SqlUserInstanceRepository] findAllActive notice: ' . $e->getMessage());
            return [];
        }
    }

    private function hasColumn(string $column): bool
    {
        if (str_contains($this->table, 'core_tiers')) {
            return false;
        }
        try {
            $stmt = $this->pdo->query("SELECT `{$column}` FROM `{$this->table}` LIMIT 0");
            return $stmt !== false;
        } catch (\Exception $e) {
            error_log('[SqlUserInstanceRepository] hasColumn check: ' . $e->getMessage());
            return false;
        }
    }
}
