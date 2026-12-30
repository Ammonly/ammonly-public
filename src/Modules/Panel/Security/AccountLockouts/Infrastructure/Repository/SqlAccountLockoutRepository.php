<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Closure;
use DateTimeImmutable;
use Exception;
use PDO;
use PDOException;
use App\Core\Database\Security\{SqlIdentifierValidator, SqlParameterSanitizer};
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Tier\Application\Service\{LocalHostingTierResolver, TierPrefixResolver};
use App\Modules\Panel\Security\AccountLockouts\Domain\Model\{AccountLockout, LockoutStatus, LockoutType};
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Domain\Repository\AccountLockoutRepositoryInterface;

/** SQL implementation of AccountLockoutRepositoryInterface. */
final class SqlAccountLockoutRepository implements AccountLockoutRepositoryInterface
{
    private const string MICROSECOND_FORMAT = 'Y-m-d H:i:s.u';
    private const string WHERE_AVAILABLE = 'WHERE special_access = ' . SpecialAccess::AVAILABLE;
    /** Failures of one account under any login spelling; refusals of a locked account / blocked IP do not count. */
    private const string ATTEMPT_SUBJECT_FILTER =
        '(login_identifier = :ident OR user_id = :uid) AND status = 0 AND failure_reason NOT IN (0, 4)';
    private const string SELECT_COLUMNS_QUERY =
        'SELECT id, subject_type, subject_id, login_identifier, lockout_type, status, ' .
        'failed_attempts_count, source_ips, last_user_agent, locked_at, locked_until, ' .
        'unlocked_at, unlocked_by_user_id, unlock_note FROM ';

    private readonly string $tablePrefix;

    /** @var array<string, array{items: list<array<string, mixed>>, total: int}> */
    private array $remotePageCache = [];

    /** @var array<string, int> */
    private array $remoteTotalCache = [];

    /**
     * @param (Closure(string, array<string, mixed>): array<string, mixed>)|null $remoteFetcher
     */
    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
        private readonly ?Closure $remoteFetcher = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, $tier->prefix(), $this->remoteFetcher);
    }

    public function forPrefix(string $prefix): self
    {
        return new self($this->pdo, $prefix, $this->remoteFetcher);
    }

    public function findById(int $id): ?AccountLockout
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_lockouts');
        $sql = self::SELECT_COLUMNS_QUERY . "{$table} WHERE id = :id AND special_access = "
            . SpecialAccess::AVAILABLE . ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->mapRowToLockout($row) : null;
    }

    public function findActiveLockout(string $subjectType, int $subjectId): ?AccountLockout
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_lockouts');
        $now = (new DateTimeImmutable())->format(self::MICROSECOND_FORMAT);
        $this->expireStaleLockouts($table, $now);
        $sql = self::SELECT_COLUMNS_QUERY . "{$table} " . self::WHERE_AVAILABLE .
               " AND subject_type = :stype AND subject_id = :sid AND status = 'active' " .
               'AND (locked_until IS NULL OR locked_until > :now) ORDER BY id DESC LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':stype' => $subjectType, ':sid' => $subjectId, ':now' => $now]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->mapRowToLockout($row) : null;
    }

    public function findActiveLockoutByIdentifier(string $loginIdentifier): ?AccountLockout
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_lockouts');
        $now = (new DateTimeImmutable())->format(self::MICROSECOND_FORMAT);
        $this->expireStaleLockouts($table, $now);
        $sql = self::SELECT_COLUMNS_QUERY . "{$table} " . self::WHERE_AVAILABLE .
               " AND login_identifier = :ident AND status = 'active' " .
               'AND (locked_until IS NULL OR locked_until > :now) ORDER BY id DESC LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':ident' => $loginIdentifier, ':now' => $now]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->mapRowToLockout($row) : null;
    }

    private function expireStaleLockouts(string $quotedTable, string $now): void
    {
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE {$quotedTable} SET status = 'expired' "
                . self::WHERE_AVAILABLE . " AND status = 'active' "
                . 'AND locked_until IS NOT NULL AND locked_until <= :now'
            );
            $stmt->execute([':now' => $now]);
        } catch (PDOException $e) {
            error_log('[SqlAccountLockoutRepository::expireStaleLockouts] ' . $e->getMessage());
        }
    }

    public function save(AccountLockout $lockout): int
    {
        if ($lockout->getId() === null) {
            return $this->insertLockout($lockout);
        }

        $this->updateLockout($lockout);
        return (int) $lockout->getId();
    }

    public function countFailedAttemptsInWindow(string $loginIdentifier, int $windowSeconds, ?int $userId = null): int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'logs_user_auth_records');
        $lockoutTable = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_lockouts');
        $windowStart = (new DateTimeImmutable())->modify("-{$windowSeconds} seconds")->format(self::MICROSECOND_FORMAT);
        $sql = "SELECT COUNT(*) FROM {$table} " .
               'WHERE ' . self::ATTEMPT_SUBJECT_FILTER . ' AND created_at >= :window_start ' .
               "AND created_at > COALESCE((SELECT MAX(unlocked_at) FROM {$lockoutTable} " .
               'WHERE (login_identifier = :ident_unlock OR subject_id = :uid_unlock) ' .
               "AND unlocked_at IS NOT NULL), '1970-01-01 00:00:00')";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':ident' => $loginIdentifier, ':uid' => $userId, ':window_start' => $windowStart,
            ':ident_unlock' => $loginIdentifier, ':uid_unlock' => $userId,
        ]);

        return (int) $stmt->fetchColumn();
    }

    public function countFailedAttemptsFromIpInWindow(string $ipAddress, int $windowSeconds): int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'logs_user_auth_records');
        $windowStart = (new DateTimeImmutable())->modify("-{$windowSeconds} seconds")->format(self::MICROSECOND_FORMAT);
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE ip_address = :ip AND status = 0 AND created_at >= :window_start"
        );
        $stmt->execute([':ip' => $ipAddress, ':window_start' => $windowStart]);

        return (int) $stmt->fetchColumn();
    }

    public function getRecentFailedIps(string $loginIdentifier, int $windowSeconds, ?int $userId = null): array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'logs_user_auth_records');
        $windowStart = (new DateTimeImmutable())->modify("-{$windowSeconds} seconds")->format(self::MICROSECOND_FORMAT);
        $sql = "SELECT ip_address FROM {$table} WHERE " . self::ATTEMPT_SUBJECT_FILTER . ' ' .
               'AND created_at >= :window_start GROUP BY ip_address ORDER BY MAX(created_at) DESC LIMIT 25';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':ident' => $loginIdentifier, ':uid' => $userId, ':window_start' => $windowStart]);

        /** @var list<string> */
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public function findAll(
        int $limit = 20,
        int $offset = 0,
        ?string $statusFilter = null,
        ?string $search = null
    ): array {
        [$where, $params] = $this->buildFilterWhere($statusFilter, $search);
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_lockouts');
        $sql = self::SELECT_COLUMNS_QUERY . "{$table} {$where} " .
               "ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}";

        $targetTier = AppTier::tryFromPrefix($this->tablePrefix);
        if ($targetTier !== null && LocalHostingTierResolver::isRemotePaired($targetTier, $this->pdo)) {
            $rows = $this->fetchRemoteLockouts($statusFilter, $search, $limit, $offset)['items'];
            return array_map(fn (array $row): AccountLockout => $this->mapRowToLockout($row), $rows);
        }
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if (!str_contains($e->getMessage(), '1142')) {
                throw $e;
            }
            $rows = $this->fetchRemoteLockouts($statusFilter, $search, $limit, $offset)['items'];
        }
        return array_map(fn (array $row): AccountLockout => $this->mapRowToLockout($row), $rows);
    }

    public function countAll(?string $statusFilter = null, ?string $search = null): int
    {
        $targetTier = AppTier::tryFromPrefix($this->tablePrefix);
        if ($targetTier !== null && LocalHostingTierResolver::isRemotePaired($targetTier, $this->pdo)) {
            $filterKey = $this->buildFilterCacheKey($statusFilter, $search);
            return $this->remoteTotalCache[$filterKey]
                ?? $this->fetchRemoteLockouts($statusFilter, $search, 20, 0)['total'];
        }
        [$where, $params] = $this->buildFilterWhere($statusFilter, $search);
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_lockouts');
        $sql = "SELECT COUNT(*) FROM {$table} {$where}";
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $total = (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            if (!str_contains($e->getMessage(), '1142')) {
                throw $e;
            }
            $filterKey = $this->buildFilterCacheKey($statusFilter, $search);
            $total = $this->remoteTotalCache[$filterKey]
                ?? $this->fetchRemoteLockouts($statusFilter, $search, 20, 0)['total'];
        }
        return $total;
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function buildFilterWhere(?string $statusFilter, ?string $search): array
    {
        $clauses = ['special_access = ' . SpecialAccess::AVAILABLE];
        $params = [];
        if ($statusFilter !== null && $statusFilter !== '') {
            $clauses[] = 'status = :status';
            $params[':status'] = $statusFilter;
        }
        if ($search !== null && trim($search) !== '') {
            $escape = SqlParameterSanitizer::likeEscapeClause($this->pdo);
            $clauses[] = "(login_identifier LIKE :search1{$escape} OR unlock_note LIKE :search2{$escape})";
            $params[':search1'] = $params[':search2'] = SqlParameterSanitizer::likeContains(trim($search));
        }

        return ['WHERE ' . implode(' AND ', $clauses), $params];
    }

    private function buildFilterCacheKey(?string $status, ?string $search): string
    {
        return (string) ($status ?? '') . '|' . trim((string) ($search ?? ''));
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    private function fetchRemoteLockouts(?string $status, ?string $search, int $limit, int $offset): array
    {
        $filterKey = $this->buildFilterCacheKey($status, $search);
        $pageKey = "{$filterKey}|{$limit}|{$offset}";
        if (isset($this->remotePageCache[$pageKey])) {
            return $this->remotePageCache[$pageKey];
        }

        $result = $this->executeRemoteFetch($status, $search, $limit, $offset);
        $this->remotePageCache[$pageKey] = $result;
        $this->remoteTotalCache[$filterKey] = $result['total'];

        return $result;
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    private function executeRemoteFetch(?string $status, ?string $search, int $limit, int $offset): array
    {
        $query = [
            'limit' => $limit,
            'offset' => $offset,
            'status' => (string) ($status ?? ''),
            'search' => (string) ($search ?? ''),
        ];

        try {
            $res = $this->dispatchRemoteQuery($query);
            /** @var list<array<string, mixed>> $items */
            $items = is_array($res['data'] ?? null) ? array_values($res['data']) : [];
            $total = is_array($res['meta'] ?? null) ? (int) ($res['meta']['total'] ?? count($items)) : count($items);
            $payload = $res === null ? ['items' => [], 'total' => 0] : ['items' => $items, 'total' => $total];
        } catch (Exception $e) {
            error_log('SqlAccountLockoutRepository cross-tier fallback error: ' . $e->getMessage());
            $payload = ['items' => [], 'total' => 0];
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>|null
     */
    private function dispatchRemoteQuery(array $query): ?array
    {
        if ($this->remoteFetcher !== null) {
            return ($this->remoteFetcher)('/security/lockouts', $query);
        }

        $tier = AppTier::tryFromPrefix($this->tablePrefix);
        $instance = SystemLevelResolver::resolveCrossTierInstance($tier?->value);

        return $instance !== null
            ? RemoteInstanceApiClient::forSystemPlane()->get($instance, '/security/lockouts', $query)
            : null;
    }

    private function insertLockout(AccountLockout $lockout): int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_lockouts');
        $sql = "INSERT INTO {$table} " .
               '(subject_type, subject_id, login_identifier, lockout_type, status, failed_attempts_count, ' .
               'source_ips, last_user_agent, locked_at, locked_until, unlocked_at, unlocked_by_user_id, unlock_note) ' .
               'VALUES (:stype, :sid, :ident, :ltype, :status, :count, :ips, :ua, :lat, :luntil, :uat, :uby, :note)';
        $sid = $lockout->getSubjectId();
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':stype'  => $lockout->getSubjectType(),
            ':sid'    => ($sid !== null && $sid > 0) ? $sid : null,
            ':ident'  => $lockout->getLoginIdentifier(),
            ':ltype'  => $lockout->getLockoutType()->value,
            ':status' => $lockout->getStatus()->value,
            ':count'  => $lockout->getFailedAttemptsCount(),
            ':ips'    => json_encode($lockout->getSourceIps(), JSON_THROW_ON_ERROR),
            ':ua'     => $lockout->getLastUserAgent(),
            ':lat'    => $lockout->getLockedAt()->format(self::MICROSECOND_FORMAT),
            ':luntil' => $lockout->getLockedUntil()?->format(self::MICROSECOND_FORMAT),
            ':uat'    => $lockout->getUnlockedAt()?->format(self::MICROSECOND_FORMAT),
            ':uby'    => $lockout->getUnlockedByUserId(),
            ':note'   => $lockout->getUnlockNote(),
        ]);

        $newId = (int) $this->pdo->lastInsertId();
        $lockout->setId($newId);

        return $newId;
    }

    private function updateLockout(AccountLockout $lockout): void
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_lockouts');
        $sql = "UPDATE {$table} SET " .
               'status = :status, failed_attempts_count = :count, source_ips = :ips, last_user_agent = :ua, ' .
               'locked_until = :luntil, unlocked_at = :uat, unlocked_by_user_id = :uby, unlock_note = :note ' .
               'WHERE id = :id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':status' => $lockout->getStatus()->value,
            ':count'  => $lockout->getFailedAttemptsCount(),
            ':ips'    => json_encode($lockout->getSourceIps(), JSON_THROW_ON_ERROR),
            ':ua'     => $lockout->getLastUserAgent(),
            ':luntil' => $lockout->getLockedUntil()?->format(self::MICROSECOND_FORMAT),
            ':uat'    => $lockout->getUnlockedAt()?->format(self::MICROSECOND_FORMAT),
            ':uby'    => $lockout->getUnlockedByUserId(),
            ':note'   => $lockout->getUnlockNote(),
            ':id'     => $lockout->getId(),
        ]);
    }

    /** @param array<string, mixed> $row */
    private function mapRowToLockout(array $row): AccountLockout
    {
        $sourceIps = [];
        if (is_array($row['source_ips'] ?? null)) {
            $sourceIps = array_values(array_map('strval', $row['source_ips']));
        } elseif (!empty($row['source_ips'])) {
            $decoded = json_decode((string) $row['source_ips'], true);
            $sourceIps = is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
        }

        return new AccountLockout(
            id: (int) $row['id'],
            subjectType: (string) $row['subject_type'],
            subjectId: isset($row['subject_id']) && $row['subject_id'] !== '' ? (int) $row['subject_id'] : null,
            loginIdentifier: (string) $row['login_identifier'],
            lockoutType: LockoutType::from((string) $row['lockout_type']),
            status: LockoutStatus::from((string) $row['status']),
            failedAttemptsCount: (int) $row['failed_attempts_count'],
            sourceIps: $sourceIps,
            lastUserAgent: ($row['last_user_agent'] ?? null) !== null ? (string) $row['last_user_agent'] : null,
            lockedAt: new DateTimeImmutable((string) $row['locked_at']),
            lockedUntil: ($row['locked_until'] ?? null) !== null
                ? new DateTimeImmutable((string) $row['locked_until']) : null,
            unlockedAt: ($row['unlocked_at'] ?? null) !== null
                ? new DateTimeImmutable((string) $row['unlocked_at']) : null,
            unlockedByUserId: ($row['unlocked_by_user_id'] ?? null) !== null
                ? (int) $row['unlocked_by_user_id'] : null,
            unlockNote: ($row['unlock_note'] ?? null) !== null ? (string) $row['unlock_note'] : null
        );
    }
}
