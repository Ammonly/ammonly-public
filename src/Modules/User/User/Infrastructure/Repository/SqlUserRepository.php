<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Domain\Model\AuthAttemptLog;
use App\Modules\User\Domain\Model\User;
use App\Modules\User\Domain\Repository\PasswordHashUpgradableRepositoryInterface;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * SQL Implementation of User Repository Interface.
 */
final class SqlUserRepository implements
    UserRepositoryInterface,
    PasswordHashUpgradableRepositoryInterface,
    ResettableCacheInterface
{
    private const int MAX_USER_CACHE = 256;
    private const string SYSTEM_USERNAME = 'system';
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s.u';

    private readonly AppTier $tier;
    private readonly string $tablePrefix;
    private readonly string $usersTable;
    private readonly string $quotedUsersTable;
    private readonly UserEntityHydrator $hydrator;
    private readonly SqlUserSessionRepository $sessionRepo;
    private readonly SqlUserAuthAttemptLogger $attemptLogger;
    private readonly SqlUserSearchQueryHelper $searchHelper;
    /** @var array<string, array<string, mixed>|null> */
    private static array $profileCache = [];
    /** @var array<string, User> */
    private static array $userCacheById = [];
    /** @var array<string, User> */
    private static array $userCacheByLogin = [];

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?UserEntityHydrator $hydrator = null,
        ?SqlUserSessionRepository $sessionRepo = null,
        ?SqlUserAuthAttemptLogger $attemptLogger = null,
        ?string $usersTable = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolvedPrefix);
        if ($tier === null) {
            throw new InvalidArgumentException(sprintf('Invalid user repository table prefix "%s".', $resolvedPrefix));
        }

        $this->tier = $tier;
        $this->tablePrefix = $tier->prefix();
        $this->usersTable = $usersTable !== null
            ? SqlIdentifierValidator::assertIdentifier($usersTable)
            : $tier->usersTable();
        $this->quotedUsersTable = SqlIdentifierValidator::quote($this->usersTable);
        $this->hydrator = $hydrator ?? new UserEntityHydrator();
        $this->sessionRepo = $sessionRepo ?? new SqlUserSessionRepository($this->pdo, $this->tablePrefix);
        $this->attemptLogger = $attemptLogger ?? new SqlUserAuthAttemptLogger($this->pdo, $this->tablePrefix);
        $this->searchHelper = new SqlUserSearchQueryHelper($this->pdo, $this->tier, $this->usersTable);
    }

    public static function clearCache(): void
    {
        self::$profileCache = [];
        self::$userCacheById = [];
        self::$userCacheByLogin = [];
        SqlUserColumnCapabilityInspector::clearCache();
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    private function baseUserCols(): string
    {
        $aiCol = SqlUserColumnCapabilityInspector::projectAiAgentColumn($this->pdo, $this->usersTable);
        return '`id`, `username`, `email`, `password_hash`, `locale`, `status`, `special_access`, '
            . "`profile_id`, {$this->colSuperuser()}, {$this->colMfa()}, {$this->colAuthMode()}, {$aiCol}, "
            . '`created_at`, `updated_at`, `created_by`, `owner`';
    }

    /** {@inheritdoc} */
    public function findByEmail(string $email): ?User
    {
        return $this->findUserByCondition('`email` = :val_email', [':val_email' => $email], $email);
    }

    /** {@inheritdoc} */
    public function findByUsernameOrEmail(string $usernameOrEmail): ?User
    {
        return $this->findUserByCondition(
            '(`username` = :val_user OR `email` = :val_email)',
            [':val_user' => $usernameOrEmail, ':val_email' => $usernameOrEmail],
            $usernameOrEmail
        );
    }

    /** @param array<string, mixed> $params */
    private function findUserByCondition(string $whereClause, array $params, string $cacheIdentifier): ?User
    {
        $cacheKey = spl_object_id($this->pdo) . ':' . $this->usersTable . ':' . strtolower($cacheIdentifier);
        $cached = BoundedLruMap::get(self::$userCacheByLogin, $cacheKey);
        if ($cached instanceof User) {
            return $cached;
        }

        $sql = "SELECT {$this->baseUserCols()} FROM {$this->quotedUsersTable} "
            . "WHERE {$whereClause} AND `status` = 'active' AND `special_access` = 1 LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $row === false ? null : $this->cacheHydratedUser($this->hydrator->mapRowToUser($row), $cacheKey);
    }

    /** {@inheritdoc} */
    public function findById(int $id): ?User
    {
        $cacheKey = spl_object_id($this->pdo) . ':' . $this->usersTable . ':' . $id;
        $cached = BoundedLruMap::get(self::$userCacheById, $cacheKey);
        if ($cached instanceof User) {
            return $cached;
        }

        $sql = "SELECT {$this->baseUserCols()} FROM {$this->quotedUsersTable} "
            . "WHERE `id` = :id AND `status` = 'active' AND `special_access` = 1 LIMIT 1";
        $row = false;
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $id]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
        } catch (PDOException $e) {
            if (!str_contains($e->getMessage(), '1142')) {
                throw $e;
            }
            error_log('SqlUserRepository::findById cross-tier skip: ' . $e->getMessage());
        }

        return $row === false ? null : $this->cacheHydratedUser($this->hydrator->mapRowToUser($row));
    }

    /**
     * The connection, table and column projection of a user row, for readers that select it with more data.
     *
     * @return array{0: PDO, 1: string, 2: string}
     */
    public function sessionSubjectSource(): array
    {
        return [$this->pdo, $this->usersTable, $this->baseUserCols()];
    }

    /** @param array<string, mixed> $row A row selected with the projection of sessionSubjectSource(). */
    public function hydrateUserRow(array $row): User
    {
        return $this->cacheHydratedUser($this->hydrator->mapRowToUser($row));
    }

    private function cacheHydratedUser(User $user, ?string $extraLoginKey = null): User
    {
        $seed = spl_object_id($this->pdo) . ':' . $this->usersTable . ':';
        $cap = self::MAX_USER_CACHE;
        if ($extraLoginKey !== null) {
            BoundedLruMap::put(self::$userCacheByLogin, $extraLoginKey, $user, $cap, self::class);
        }
        BoundedLruMap::put(self::$userCacheByLogin, $seed . strtolower($user->getUsername()), $user, $cap, self::class);
        BoundedLruMap::put(self::$userCacheByLogin, $seed . strtolower($user->getEmail()), $user, $cap, self::class);
        if ($user->getId() !== null) {
            BoundedLruMap::put(self::$userCacheById, $seed . $user->getId(), $user, $cap, self::class);
        }

        return $user;
    }

    /** {@inheritdoc} */
    public function searchAutocomplete(string $query, int $limit = 10): array
    {
        return $this->searchHelper->searchAutocomplete($query, $limit);
    }

    /** {@inheritdoc} */
    public function findUsersByIds(array $ids): array
    {
        return $this->searchHelper->findUsersByIds($ids);
    }

    /** {@inheritdoc} */
    public function getActiveUsers(int $limit = 200): array
    {
        return $this->searchHelper->getActiveUsers($limit);
    }

    /** {@inheritdoc} */
    public function logAuthAttempt(AuthAttemptLog $attempt): int
    {
        return $this->attemptLogger->logAuthAttempt($attempt);
    }

    /** {@inheritdoc} */
    public function updateLocale(int $userId, string $locale): bool
    {
        self::clearCache();
        $sql = "UPDATE {$this->quotedUsersTable} SET `locale` = :locale, `updated_at` = :updated_at WHERE `id` = :id";

        return $this->pdo->prepare($sql)->execute([
            ':locale'     => $locale,
            ':updated_at' => (new DateTimeImmutable())->format(self::DATETIME_FORMAT),
            ':id'         => $userId,
        ]);
    }

    /** {@inheritdoc} */
    public function updatePassword(int $userId, string $passwordHash, ?string $keepSessionToken = null): bool
    {
        $updated = $this->persistPasswordHashColumn($userId, $passwordHash);
        if ($updated) {
            if ($keepSessionToken !== null && $keepSessionToken !== '') {
                $this->sessionRepo->revokeOtherUserSessions($userId, $keepSessionToken, false);
            } else {
                $this->sessionRepo->revokeAllUserSessions($userId, false);
            }
        }

        return $updated;
    }

    /** {@inheritdoc} */
    public function upgradePasswordHash(int $userId, string $passwordHash): bool
    {
        return $this->persistPasswordHashColumn($userId, $passwordHash);
    }

    private function persistPasswordHashColumn(int $userId, string $passwordHash): bool
    {
        $checkStmt = $this->pdo->prepare(
            "SELECT `username`, `special_access` FROM {$this->quotedUsersTable} WHERE `id` = :id LIMIT 1"
        );
        $checkStmt->execute([':id' => $userId]);
        /** @var array<string, mixed>|false $row */
        $row = $checkStmt->fetch(PDO::FETCH_ASSOC);
        $checkStmt->closeCursor();
        if (
            $row === false
            || strtolower((string) ($row['username'] ?? '')) === self::SYSTEM_USERNAME
            || (int) ($row['special_access'] ?? 0) !== 1
        ) {
            return false;
        }
        $sql = "UPDATE {$this->quotedUsersTable} "
            . 'SET `password_hash` = :hash, `updated_at` = :updated_at '
            . "WHERE `id` = :id AND LOWER(`username`) != 'system' AND `special_access` = 1";
        $stmt = $this->pdo->prepare($sql);
        $executed = $stmt->execute([
            ':hash' => $passwordHash,
            ':updated_at' => (new DateTimeImmutable())->format(self::DATETIME_FORMAT),
            ':id' => $userId,
        ]);
        self::clearCache();

        return $executed && $stmt->rowCount() === 1;
    }

    /** {@inheritdoc} */
    public function getUserProfile(int $userId): ?array
    {
        $cacheKey = spl_object_id($this->pdo) . ':' . $this->tablePrefix . ':' . $userId;
        if (BoundedLruMap::has(self::$profileCache, $cacheKey)) {
            return BoundedLruMap::get(self::$profileCache, $cacheKey);
        }

        $userCols = $this->tablePrefix === AppTier::PREFIX_CRM
            ? '`c_cn`, `job_title`, `has_dav_account`, `dav_account`'
            : "'' AS `c_cn`, '' AS `job_title`, 0 AS `has_dav_account`, NULL AS `dav_account`";
        $sql = "SELECT `id`, `username`, `first_name`, `last_name`, {$userCols}, `email`, `phone`, `avatar_url`, "
            . "`locale`, `timezone`, `profile_id`, `hide_pinned_menu`, {$this->colSuperuser()}, `status`, "
            . "`special_access`, {$this->colMfa()}, {$this->colAuthMode()} FROM {$this->quotedUsersTable} "
            . "WHERE `id` = :id AND `status` = 'active' AND `special_access` = 1 LIMIT 1";
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $profile = is_array($row) ? $row : null;
            if ($profile !== null) {
                $pid = isset($profile['profile_id']) ? (int) $profile['profile_id'] : 0;
                $profile['profile_name'] = $this->searchHelper->resolveProfileName($pid);
            }
            BoundedLruMap::put(self::$profileCache, $cacheKey, $profile, self::MAX_USER_CACHE, self::class);

            return $profile;
        } catch (PDOException $e) {
            error_log('Failed to fetch user profile: ' . $e->getMessage());
            return null;
        }
    }

    public function updateAvatar(int $userId, string $avatarUrl): bool
    {
        self::clearCache();
        $sql = "UPDATE {$this->quotedUsersTable} "
            . 'SET `avatar_url` = :avatar, `updated_at` = :updated_at WHERE `id` = :id';

        return $this->pdo->prepare($sql)->execute([
            ':avatar'     => $avatarUrl,
            ':updated_at' => (new DateTimeImmutable())->format(self::DATETIME_FORMAT),
            ':id'         => $userId,
        ]);
    }

    public function updateHidePinnedMenu(int $userId, bool $hide): bool
    {
        self::clearCache();
        $sql = "UPDATE {$this->quotedUsersTable} "
            . 'SET `hide_pinned_menu` = :hide, `updated_at` = :updated_at WHERE `id` = :id';

        return $this->pdo->prepare($sql)->execute([
            ':hide'       => $hide ? 1 : 0,
            ':updated_at' => (new DateTimeImmutable())->format(self::DATETIME_FORMAT),
            ':id'         => $userId,
        ]);
    }

    public function getUserActiveSessions(int $userId): array
    {
        return $this->sessionRepo->getUserActiveSessions($userId);
    }

    public function revokeUserSession(int $userId, int $sessionId): bool
    {
        return $this->sessionRepo->revokeUserSession($userId, $sessionId);
    }

    public function revokeOtherUserSessions(
        int $userId,
        string $currentSessionToken,
        bool $acrossAllTiers = true
    ): int {
        return $this->sessionRepo->revokeOtherUserSessions($userId, $currentSessionToken, $acrossAllTiers);
    }

    public function revokeAllUserSessions(int $userId, bool $acrossAllTiers = true): int
    {
        return $this->sessionRepo->revokeAllUserSessions($userId, $acrossAllTiers);
    }

    /** Creates clone repository configured with alternative table prefix. */
    public function forPrefix(string $prefix): self
    {
        $tier = AppTier::tryFromPrefix($prefix);
        if ($tier === null) {
            throw new InvalidArgumentException(sprintf('Invalid user repository table prefix "%s".', $prefix));
        }

        return new self($this->pdo, $tier->prefix(), $this->hydrator, null, null, $tier->usersTable());
    }

    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, $tier->prefix(), $this->hydrator, null, null, $tier->usersTable());
    }

    private function colSuperuser(): string
    {
        return SqlUserColumnCapabilityInspector::projectSuperuserColumn($this->pdo, $this->tier, $this->usersTable);
    }

    private function colMfa(): string
    {
        return SqlUserColumnCapabilityInspector::projectMfaColumn($this->pdo, $this->usersTable);
    }

    private function colAuthMode(): string
    {
        return SqlUserColumnCapabilityInspector::projectAuthModeColumn($this->pdo, $this->usersTable);
    }
}
