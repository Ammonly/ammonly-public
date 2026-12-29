<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserImpersonationRepositoryInterface;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Concrete PDO implementation of tier-isolated user impersonation grants repository (`p_`/`h_`/`c_`/`s_`).
 *
 * @package App\Modules\Workspace\Start\Users\Infrastructure\Repository
 */
final readonly class SqlUserImpersonationRepository implements UserImpersonationRepositoryInterface
{
    private const string PARAM_USER_ID = ':user_id';
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s.u';

    private string $tablePrefix;
    private string $quotedTableName;

    /**
     * SqlUserImpersonationRepository constructor.
     *
     * @param PDO $pdo Active PDO database connection.
     * @param string|null $tablePrefix Canonical database tier table prefix (`p_`, `h_`, `c_`, `s_`).
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolvedPrefix);
        if ($tier === null) {
            throw new InvalidArgumentException(sprintf('Invalid impersonation table prefix "%s".', $resolvedPrefix));
        }

        $this->tablePrefix = $tier->prefix();
        $this->quotedTableName = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_user_impersonation_grants');
    }

    public function forPrefix(string $prefix): self
    {
        return new self($this->pdo, $prefix);
    }

    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, $tier->prefix());
    }

    /**
     * {@inheritdoc}
     */
    public function canImpersonate(int $userId, int $targetUserId): bool
    {
        if ($userId <= 0 || $targetUserId <= 0) {
            return false;
        }

        $sql = "SELECT 1 FROM {$this->quotedTableName} "
            . 'WHERE `user_id` = :user_id AND `target_user_id` = :target_id LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(self::PARAM_USER_ID, $userId, PDO::PARAM_INT);
            $stmt->bindValue(':target_id', $targetUserId, PDO::PARAM_INT);
            $stmt->execute();

            return (bool) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('SqlUserImpersonationRepository: canImpersonate failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getGrantedTargetUserIds(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $sql = "SELECT `target_user_id` FROM {$this->quotedTableName} "
            . 'WHERE `user_id` = :user_id ORDER BY `target_user_id` ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(self::PARAM_USER_ID, $userId, PDO::PARAM_INT);
            $stmt->execute();

            /** @var array<int, int|string> $ids */
            $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

            return array_map('intval', $ids);
        } catch (PDOException $e) {
            error_log('SqlUserImpersonationRepository: getGrantedTargetUserIds failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getAllGrantsMap(): array
    {
        $sql = "SELECT `user_id`, `target_user_id` FROM {$this->quotedTableName} "
            . 'ORDER BY `user_id` ASC, `target_user_id` ASC';

        try {
            $stmt = $this->pdo->query($sql);
            if ($stmt === false) {
                return [];
            }

            /** @var array<int, array{user_id: int|string, target_user_id: int|string}> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $map = [];
            foreach ($rows as $row) {
                $uId = (int) $row['user_id'];
                $tId = (int) $row['target_user_id'];
                $map[$uId][] = $tId;
            }

            return $map;
        } catch (PDOException $e) {
            error_log('SqlUserImpersonationRepository: getAllGrantsMap failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getGrantedActorUserIds(int $targetUserId): array
    {
        if ($targetUserId <= 0) {
            return [];
        }

        $sql = "SELECT `user_id` FROM {$this->quotedTableName} "
            . 'WHERE `target_user_id` = :target_id ORDER BY `user_id` ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':target_id', $targetUserId, PDO::PARAM_INT);
            $stmt->execute();

            /** @var array<int, int|string> $ids */
            $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

            return array_map('intval', $ids);
        } catch (PDOException $e) {
            error_log('SqlUserImpersonationRepository: getGrantedActorUserIds failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function saveGrants(int $userId, array $targetUserIds, int $operatorId): void
    {
        if ($userId <= 0) {
            return;
        }
        if ($operatorId <= 0) {
            throw new InvalidArgumentException('Valid positive operator ID is required to save impersonation grants.');
        }

        $cleanTargets = array_values(array_unique(array_filter(
            array_map('intval', $targetUserIds),
            static fn(int $id): bool => $id > 0 && $id !== $userId
        )));

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $delStmt = $this->pdo->prepare("DELETE FROM {$this->quotedTableName} WHERE `user_id` = :user_id");
            $delStmt->bindValue(self::PARAM_USER_ID, $userId, PDO::PARAM_INT);
            $delStmt->execute();

            if ($cleanTargets !== []) {
                $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
                $insStmt = $this->pdo->prepare(
                    "INSERT INTO {$this->quotedTableName} "
                    . '(`user_id`, `target_user_id`, `created_at`, `created_by`) '
                    . 'VALUES (:user_id, :target_user_id, :created_at, :created_by)'
                );

                foreach ($cleanTargets as $targetId) {
                    $insStmt->bindValue(self::PARAM_USER_ID, $userId, PDO::PARAM_INT);
                    $insStmt->bindValue(':target_user_id', $targetId, PDO::PARAM_INT);
                    $insStmt->bindValue(':created_at', $now);
                    $insStmt->bindValue(':created_by', $operatorId, PDO::PARAM_INT);
                    $insStmt->execute();
                }
            }

            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
