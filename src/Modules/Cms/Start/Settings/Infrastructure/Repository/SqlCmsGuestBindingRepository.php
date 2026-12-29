<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Application\Service\DefaultUserRoleAssignmentResolver;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Start\Settings\Domain\Repository\CmsGuestBindingRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of {@see CmsGuestBindingRepositoryInterface}.
 *
 * @package App\Modules\Cms\Start\Settings\Infrastructure\Repository
 */
final readonly class SqlCmsGuestBindingRepository implements CmsGuestBindingRepositoryInterface
{
    public function __construct(private PDO $pdo)
    {
    }

    public function hasSeededShopProfileActions(): bool
    {
        $shopPrefix = CmsTierContext::prefix();
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $this->coreTable('profile_actions')) === []) {
            return false;
        }

        try {
            $stmt = $this->pdo->query("SELECT 1 FROM `{$shopPrefix}core_profile_actions` LIMIT 1");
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
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $this->coreTable('access_modules')) !== [];
    }

    public function hasShopApiKeysTable(): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $this->coreTable('api_key_records')) !== [];
    }

    public function fetchGuestApiKeyRow(): ?array
    {
        $shopPrefix = CmsTierContext::prefix();
        if (!$this->hasShopApiKeysTable()) {
            return null;
        }
        try {
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->coreTable('api_key_records'));
            $hasPfx = isset($cols['key_prefix']);
            $matchExpr = $hasPfx ? "`key_prefix` = 'guest_shop' OR `name` = 'guest_shop'" : "`name` = 'guest_shop'";
            $stmt = $this->pdo->prepare(
                "SELECT `bound_user_id`, `profile_id`, `access_id`, `ownership_mode`, `special_access` "
                . "FROM `{$shopPrefix}core_api_key_records` "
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
        $shopPrefix = CmsTierContext::prefix();
        $shopUsersTable = CmsTierContext::tier()->moduleTable('users');
        $defaults = DefaultUserRoleAssignmentResolver::resolve($this->pdo, $shopPrefix);
        $fallbackProf = $this->resolveStorefrontCustomerProfileId($shopPrefix, $defaultProfileId);
        $fallbackAcc = $defaults['access_id'] ?? 0;
        $result = [$fallbackProf, $fallbackAcc];
        $cols = $userId > 0 ? SqlTableSchemaHelper::getTableColumns($this->pdo, $shopUsersTable) : [];
        if ($userId <= 0 || $cols === []) {
            return $result;
        }

        try {
            $hasSpecialAccess = isset($cols['special_access']);
            $selectCols = $hasSpecialAccess
                ? '`profile_id`, `access_id`, `special_access`'
                : '`profile_id`, `access_id`';
            $stmt = $this->pdo->prepare(
                "SELECT {$selectCols} FROM `{$shopPrefix}mod_users_records` WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (is_array($row)) {
                $result = $this->hydrateUserProfileTuple($row, $hasSpecialAccess, $fallbackAcc);
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
            $result = [0, 0];
        }

        return $result;
    }

    private function resolveStorefrontCustomerProfileId(string $shopPrefix, int $defaultProfileId): int
    {
        $profilesTable = $shopPrefix . 'mod_profiles_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $profilesTable);
        if (!isset($cols['code'])) {
            return $defaultProfileId > 1 ? $defaultProfileId : 0;
        }

        try {
            $conds = ["`code` = 'storefront_customer'", '`id` <> 1'];
            if (isset($cols['special_access'])) {
                $conds[] = '`special_access` = 1';
            }
            if (isset($cols['status'])) {
                $conds[] = "`status` = 'active'";
            }
            $stmt = $this->pdo->query(
                "SELECT `id` FROM `{$profilesTable}` WHERE " . implode(' AND ', $conds) . ' ORDER BY `id` ASC LIMIT 1'
            );
            $found = $stmt !== false ? $stmt->fetchColumn() : false;
            if ($stmt !== false) {
                $stmt->closeCursor();
            }

            return $found !== false && (int) $found > 1 ? (int) $found : 0;
        } catch (PDOException $e) {
            error_log($e->getMessage());

            return 0;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: int, 1: int}
     */
    private function hydrateUserProfileTuple(
        array $row,
        bool $hasSpecialAccess,
        int $fallbackAcc
    ): array {
        if ($hasSpecialAccess && (int) ($row['special_access'] ?? 1) !== 1) {
            return [0, 0];
        }
        $prof = isset($row['profile_id']) && (int) $row['profile_id'] > 0 ? (int) $row['profile_id'] : 0;
        if ($prof <= 0) {
            return [0, 0];
        }
        $acc = isset($row['access_id']) && (int) $row['access_id'] > 0 ? (int) $row['access_id'] : $fallbackAcc;

        return [$prof, $acc];
    }

    private function coreTable(string $baseName): string
    {
        return CmsTierContext::tier()->coreTable($baseName);
    }
}
