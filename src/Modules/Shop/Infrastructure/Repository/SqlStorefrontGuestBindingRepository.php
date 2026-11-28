<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Shop\Domain\Repository\StorefrontGuestBindingRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of {@see StorefrontGuestBindingRepositoryInterface}.
 *
 * @package App\Modules\Shop\Infrastructure\Repository
 */
final readonly class SqlStorefrontGuestBindingRepository implements StorefrontGuestBindingRepositoryInterface
{
    public function __construct(private PDO $pdo)
    {
    }

    public function hasSeededShopProfileActions(): bool
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, 's_core_profile_actions') === []) {
            return false;
        }

        try {
            $stmt = $this->pdo->query('SELECT 1 FROM `s_core_profile_actions` LIMIT 1');
            $hasRows = $stmt !== false && $stmt->fetchColumn() !== false;
            if ($stmt !== false) {
                $stmt->closeCursor();
            }

            return $hasRows;
        } catch (PDOException $e) {
            error_log($e->getMessage());

            return false;
        }
    }

    public function hasShopAccessModulesTable(): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, 's_core_access_modules') !== [];
    }

    public function hasShopApiKeysTable(): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, 's_core_api_key_records') !== [];
    }

    public function fetchGuestApiKeyRow(): ?array
    {
        if (!$this->hasShopApiKeysTable()) {
            return null;
        }
        try {
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_core_api_key_records');
            $hasPfx = isset($cols['key_prefix']);
            $matchExpr = $hasPfx ? "`key_prefix` = 'guest_shop' OR `name` = 'guest_shop'" : "`name` = 'guest_shop'";
            $stmt = $this->pdo->prepare(
                "SELECT `bound_user_id`, `profile_id`, `access_id`, `ownership_mode`, `special_access` "
                . "FROM `s_core_api_key_records` "
                . "WHERE ({$matchExpr} OR `api_plane` = 'guest') "
                . "ORDER BY CASE WHEN {$matchExpr} THEN 0 ELSE 1 END ASC, `id` ASC LIMIT 1"
            );
            $stmt->execute([]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log($e->getMessage());

            return ['special_access' => 0];
        }
    }

    public function findShopUserProfileAndAccess(int $userId, int $defaultProfileId): array
    {
        $result = [$defaultProfileId, 2];
        $cols = $userId > 0 ? SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_users_records') : [];
        if ($userId <= 0 || $cols === []) {
            return $result;
        }

        try {
            $hasSpecialAccess = isset($cols['special_access']);
            $selectCols = $hasSpecialAccess
                ? '`profile_id`, `access_id`, `special_access`'
                : '`profile_id`, `access_id`';
            $stmt = $this->pdo->prepare(
                "SELECT {$selectCols} FROM `s_mod_users_records` WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (is_array($row)) {
                $result = $this->hydrateUserProfileTuple($row, $hasSpecialAccess, $defaultProfileId);
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
            $result = [0, 0];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: int, 1: int}
     */
    private function hydrateUserProfileTuple(array $row, bool $hasSpecialAccess, int $defaultProfileId): array
    {
        if ($hasSpecialAccess && (int) ($row['special_access'] ?? 1) !== 1) {
            return [0, 0];
        }
        $prof = isset($row['profile_id']) && (int) $row['profile_id'] > 0
            ? (int) $row['profile_id']
            : $defaultProfileId;
        $acc = isset($row['access_id']) && (int) $row['access_id'] > 0 ? (int) $row['access_id'] : 2;

        return [$prof, $acc];
    }
}
