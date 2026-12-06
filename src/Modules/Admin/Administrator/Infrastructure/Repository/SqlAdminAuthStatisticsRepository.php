<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Administrator\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Admin\Administrator\Domain\Repository\AdminAuthStatisticsRepositoryInterface;
use PDO;
use Exception;

/**
 * SQL persistence implementation of AdminAuthStatisticsRepositoryInterface.
 *
 * @package App\Modules\Admin\Administrator\Infrastructure\Repository
 */
final readonly class SqlAdminAuthStatisticsRepository implements AdminAuthStatisticsRepositoryInterface
{
    private string $tablePrefix;

    /**
     * SqlAdminAuthStatisticsRepository constructor.
     *
     * @param PDO         $pdo         PDO database connection instance.
     * @param string|null $tablePrefix Optional database table prefix.
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Returns a repository clone scoped to the specified application tier prefix.
     */
    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, $tier->prefix());
    }

    /**
     * {@inheritdoc}
     */
    public function getFailedLoginsSummary(?string $cutoffDate = null, int $limit = 20): array
    {
        $userTable = $this->resolveUserTable();
        $authTable = $this->resolveAuthTable();
        $quotedUser = SqlIdentifierValidator::quote($userTable);
        $quotedAuth = SqlIdentifierValidator::quote($authTable);
        $userCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $userTable);
        $identifierMatch = isset($userCols['email'])
            ? '(l.`login_identifier` = u.`username` OR l.`login_identifier` = u.`email`)'
            : 'l.`login_identifier` = u.`username`';

        $idExpr = 'COALESCE(u.`id`, 0)';
        $userExpr = "COALESCE(NULLIF(u.`username`, ''), NULLIF(l.`login_identifier`, ''), 'unknown')";
        $firstExpr = "COALESCE(u.`first_name`, '')";
        $lastExpr = "COALESCE(u.`last_name`, '')";
        $initExpr = "COALESCE(u.`initials`, '')";
        $avatarExpr = "COALESCE(u.`avatar_url`, '')";
        $colorExpr = "COALESCE(u.`color`, '')";

        $sql = "SELECT {$idExpr} AS `id`, {$userExpr} AS `username`, "
            . "{$firstExpr} AS `first_name`, {$lastExpr} AS `last_name`, "
            . "{$initExpr} AS `initials`, {$avatarExpr} AS `avatar_url`, "
            . "{$colorExpr} AS `color`, COUNT(l.`id`) AS `cnt` "
            . "FROM {$quotedAuth} l "
            . "LEFT JOIN {$quotedUser} u "
            . "ON (l.`user_id` = u.`id` OR (l.`user_id` IS NULL AND {$identifierMatch})) "
            . 'WHERE l.`status` = 0 ';

        $bindings = [];
        if ($cutoffDate !== null && $cutoffDate !== '') {
            $sql .= 'AND l.`created_at` >= :cutoff ';
            $bindings[':cutoff'] = $cutoffDate;
        }

        $sanitizedLimit = max(1, min(100, $limit));
        $sql .= "GROUP BY {$idExpr}, {$userExpr}, {$firstExpr}, {$lastExpr}, "
            . "{$initExpr}, {$avatarExpr}, {$colorExpr} "
            . 'ORDER BY `cnt` DESC LIMIT ' . $sanitizedLimit;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log('[SqlAdminAuthStatisticsRepository] Failed logins query failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getPasswordResetsSummary(?string $cutoffDate = null, int $limit = 20): array
    {
        $userTable = $this->resolveUserTable();
        $resetTable = $this->resolveResetTable();
        $quotedUser = SqlIdentifierValidator::quote($userTable);
        $quotedReset = SqlIdentifierValidator::quote($resetTable);
        $resetCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $resetTable);
        $fallbackUser = isset($resetCols['email'])
            ? "COALESCE(NULLIF(u.`username`, ''), NULLIF(r.`email`, ''), 'unknown')"
            : "COALESCE(NULLIF(u.`username`, ''), 'unknown')";

        $idExpr = 'COALESCE(u.`id`, COALESCE(r.`user_id`, 0))';
        $firstExpr = "COALESCE(u.`first_name`, '')";
        $lastExpr = "COALESCE(u.`last_name`, '')";
        $initExpr = "COALESCE(u.`initials`, '')";
        $avatarExpr = "COALESCE(u.`avatar_url`, '')";
        $colorExpr = "COALESCE(u.`color`, '')";

        $sql = "SELECT {$idExpr} AS `id`, {$fallbackUser} AS `username`, "
            . "{$firstExpr} AS `first_name`, {$lastExpr} AS `last_name`, "
            . "{$initExpr} AS `initials`, {$avatarExpr} AS `avatar_url`, "
            . "{$colorExpr} AS `color`, COUNT(r.`id`) AS `cnt` "
            . "FROM {$quotedReset} r "
            . "LEFT JOIN {$quotedUser} u ON r.`user_id` = u.`id` "
            . 'WHERE 1=1 ';

        $bindings = [];
        if ($cutoffDate !== null && $cutoffDate !== '') {
            $sql .= 'AND r.`created_at` >= :cutoff ';
            $bindings[':cutoff'] = $cutoffDate;
        }

        $sanitizedLimit = max(1, min(100, $limit));
        $sql .= "GROUP BY {$idExpr}, {$fallbackUser}, {$firstExpr}, {$lastExpr}, "
            . "{$initExpr}, {$avatarExpr}, {$colorExpr} "
            . 'ORDER BY `cnt` DESC LIMIT ' . $sanitizedLimit;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log('[SqlAdminAuthStatisticsRepository] Password resets query failed: ' . $e->getMessage());
            return [];
        }
    }

    private function resolveUserTable(): string
    {
        $candidates = array_values(array_unique([
            $this->tablePrefix . 'mod_users_records',
            ...AppTier::allUsersTables(),
        ]));
        foreach ($candidates as $cand) {
            try {
                $quotedCand = SqlIdentifierValidator::quote($cand);
                if ($this->pdo->query("SELECT 1 FROM {$quotedCand} LIMIT 1") !== false) {
                    return $cand;
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        $tier = AppTier::tryFromPrefix($this->tablePrefix) ?? AppTier::from('panel');
        return $tier->usersTable();
    }

    private function resolveAuthTable(): string
    {
        $candidates = [
            $this->tablePrefix . 'logs_user_auth_records',
            AppTier::panel()->logsTable('user_auth'),
            AppTier::helpdesk()->logsTable('user_auth'),
            AppTier::crm()->logsTable('user_auth'),
        ];
        foreach ($candidates as $cand) {
            try {
                $quotedCand = SqlIdentifierValidator::quote($cand);
                if ($this->pdo->query("SELECT 1 FROM {$quotedCand} LIMIT 1") !== false) {
                    return $cand;
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        return $this->tablePrefix . 'logs_user_auth_records';
    }

    private function resolveResetTable(): string
    {
        $candidates = [
            $this->tablePrefix . 'mod_user_password_resets_records',
            AppTier::panel()->moduleTable('user_password_resets'),
            AppTier::helpdesk()->moduleTable('user_password_resets'),
            AppTier::crm()->moduleTable('user_password_resets'),
        ];
        foreach ($candidates as $cand) {
            try {
                $quotedCand = SqlIdentifierValidator::quote($cand);
                if ($this->pdo->query("SELECT 1 FROM {$quotedCand} LIMIT 1") !== false) {
                    return $cand;
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        $tier = AppTier::tryFromPrefix($this->tablePrefix) ?? AppTier::from('panel');
        return $tier->moduleTable('user_password_resets');
    }
}
