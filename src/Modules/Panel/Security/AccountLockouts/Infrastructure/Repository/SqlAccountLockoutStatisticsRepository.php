<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Domain\Repository\AccountLockoutStatisticsRepositoryInterface;
use DateTimeImmutable;
use PDO;
use PDOException;

/**
 * MariaDB/SQL implementation of AccountLockoutStatisticsRepositoryInterface.
 *
 * Uses O(1)-memory SQL aggregations backed by ESR composite indexes so performance
 * remains constant for both 1-user and 1000+ user installations.
 */
final readonly class SqlAccountLockoutStatisticsRepository implements AccountLockoutStatisticsRepositoryInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $panelPrefix = AppTier::panel()->prefix();
        $candidate = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = TierRegistry::isValidPrefix((string) ($candidate)) ? $candidate : $panelPrefix;
    }

    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, $tier->prefix());
    }

    public function getKpiSummary(int $windowSeconds = 900, int $ipThreshold = 25): array
    {
        $nowObj = new DateTimeImmutable();
        $now = $nowObj->format(self::DATETIME_FORMAT);
        $cutoff24h = $nowObj->modify('-24 hours')->format(self::DATETIME_FORMAT);
        $cutoff30d = $nowObj->modify('-30 days')->format(self::DATETIME_FORMAT);
        $lockoutTable = $this->tablePrefix . 'sys_account_lockouts';

        $sql = "SELECT
                    COALESCE(SUM(CASE
                        WHEN status = 'active' AND (locked_until IS NULL OR locked_until > :now_active) THEN 1
                        ELSE 0
                    END), 0) AS active_lockouts,
                    COALESCE(SUM(CASE
                        WHEN status = 'active' AND locked_until IS NULL THEN 1
                        ELSE 0
                    END), 0) AS permanent_lockouts,
                    COALESCE(SUM(CASE
                        WHEN locked_at >= :cutoff_24h THEN 1
                        ELSE 0
                    END), 0) AS incidents_last_24h,
                    COALESCE(SUM(CASE
                        WHEN status = 'unlocked_by_admin' AND locked_at >= :cutoff_30d_admin THEN 1
                        ELSE 0
                    END), 0) AS unlocked_by_admin_30d,
                    COALESCE(SUM(CASE
                        WHEN status = 'unlocked_by_user' AND locked_at >= :cutoff_30d_user THEN 1
                        ELSE 0
                    END), 0) AS unlocked_by_user_30d
                FROM `{$lockoutTable}`
                WHERE special_access = " . SpecialAccess::AVAILABLE;

        $row = [
            'active_lockouts'       => 0,
            'permanent_lockouts'    => 0,
            'incidents_last_24h'    => 0,
            'unlocked_by_admin_30d' => 0,
            'unlocked_by_user_30d'  => 0,
        ];

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':now_active'       => $now,
                ':cutoff_24h'       => $cutoff24h,
                ':cutoff_30d_admin' => $cutoff30d,
                ':cutoff_30d_user'  => $cutoff30d,
            ]);
            /** @var array<string, int|string>|false $fetched */
            $fetched = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($fetched)) {
                $row = $fetched;
            }
        } catch (PDOException $e) {
            error_log('[SqlAccountLockoutStatisticsRepository] KPI summary query failed: ' . $e->getMessage());
        }

        return [
            'active_lockouts'       => (int) ($row['active_lockouts'] ?? 0),
            'permanent_lockouts'    => (int) ($row['permanent_lockouts'] ?? 0),
            'incidents_last_24h'    => (int) ($row['incidents_last_24h'] ?? 0),
            'unlocked_by_admin_30d' => (int) ($row['unlocked_by_admin_30d'] ?? 0),
            'unlocked_by_user_30d'  => (int) ($row['unlocked_by_user_30d'] ?? 0),
            'abusive_ips_in_window' => $this->countAbusiveIpsInWindow($nowObj, $windowSeconds, $ipThreshold),
        ];
    }

    public function getDailyTimelineByType(?string $cutoffDate): array
    {
        $lockoutTable = $this->tablePrefix . 'sys_account_lockouts';
        $whereCutoff = $cutoffDate !== null && $cutoffDate !== '' ? ' AND locked_at >= :cutoff' : '';
        $sql = "SELECT
                    DATE(locked_at) AS day_bucket,
                    COALESCE(SUM(CASE WHEN lockout_type = 'brute_force' THEN 1 ELSE 0 END), 0) AS brute_force,
                    COALESCE(SUM(CASE WHEN lockout_type = 'ip_abuse' THEN 1 ELSE 0 END), 0) AS ip_abuse,
                    COALESCE(SUM(CASE WHEN lockout_type = 'manual_admin' THEN 1 ELSE 0 END), 0) AS manual_admin
                FROM `{$lockoutTable}`
                WHERE special_access = " . SpecialAccess::AVAILABLE . "{$whereCutoff}
                GROUP BY day_bucket
                ORDER BY day_bucket ASC
                LIMIT 366";

        try {
            $stmt = $this->pdo->prepare($sql);
            $params = $cutoffDate !== null && $cutoffDate !== '' ? [':cutoff' => $cutoffDate] : [];
            $stmt->execute($params);
            /** @var list<array<string, int|string>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlAccountLockoutStatisticsRepository] Timeline query failed: ' . $e->getMessage());
            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'day'          => (string) ($row['day_bucket'] ?? ''),
                'brute_force'  => (int) ($row['brute_force'] ?? 0),
                'ip_abuse'     => (int) ($row['ip_abuse'] ?? 0),
                'manual_admin' => (int) ($row['manual_admin'] ?? 0),
            ];
        }

        return $result;
    }

    public function getStatusBreakdown(?string $cutoffDate = null): array
    {
        $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $lockoutTable = $this->tablePrefix . 'sys_account_lockouts';
        $whereCutoff = $cutoffDate !== null && $cutoffDate !== '' ? ' AND locked_at >= :cutoff' : '';

        $sql = "SELECT
                    COALESCE(SUM(CASE
                        WHEN status = 'active' AND (locked_until IS NULL OR locked_until > :now_active) THEN 1
                        ELSE 0
                    END), 0) AS active_count,
                    COALESCE(SUM(CASE
                        WHEN status = 'unlocked_by_admin' THEN 1
                        ELSE 0
                    END), 0) AS admin_count,
                    COALESCE(SUM(CASE
                        WHEN status = 'unlocked_by_user' THEN 1
                        ELSE 0
                    END), 0) AS user_count,
                    COALESCE(SUM(CASE
                        WHEN status = 'expired'
                            OR (status = 'active' AND locked_until IS NOT NULL AND locked_until <= :now_exp)
                        THEN 1
                        ELSE 0
                    END), 0) AS expired_count
                FROM `{$lockoutTable}`
                WHERE special_access = " . SpecialAccess::AVAILABLE . "{$whereCutoff}";

        $params = [':now_active' => $now, ':now_exp' => $now];
        if ($cutoffDate !== null && $cutoffDate !== '') {
            $params[':cutoff'] = $cutoffDate;
        }

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var array<string, int|string>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlAccountLockoutStatisticsRepository] Breakdown query failed: ' . $e->getMessage());
            $row = false;
        }

        return [
            'active'            => is_array($row) ? (int) ($row['active_count'] ?? 0) : 0,
            'unlocked_by_admin' => is_array($row) ? (int) ($row['admin_count'] ?? 0) : 0,
            'unlocked_by_user'  => is_array($row) ? (int) ($row['user_count'] ?? 0) : 0,
            'expired'           => is_array($row) ? (int) ($row['expired_count'] ?? 0) : 0,
        ];
    }

    public function getActiveThreatsOverview(int $limit = 8, int $ipWindowSeconds = 86400): array
    {
        $boundedLimit = max(1, min(25, $limit));
        $nowObj = new DateTimeImmutable();

        return [
            'active_lockouts' => $this->fetchActiveLockoutRows($nowObj, $boundedLimit),
            'top_ips'         => $this->fetchTopAggressiveIps($nowObj, $boundedLimit, $ipWindowSeconds),
        ];
    }

    private function countAbusiveIpsInWindow(DateTimeImmutable $nowObj, int $windowSeconds, int $ipThreshold): int
    {
        $authTable = $this->tablePrefix . 'logs_user_auth_records';
        $safeWindow = max(60, $windowSeconds);
        $safeThreshold = max(1, $ipThreshold);
        $windowStart = $nowObj->modify("-{$safeWindow} seconds")->format(self::DATETIME_FORMAT);

        $sql = "SELECT COUNT(*) FROM (
                    SELECT ip_address
                    FROM `{$authTable}`
                    WHERE status = 0 AND created_at >= :window_start AND ip_address <> ''
                    GROUP BY ip_address
                    HAVING COUNT(*) >= :threshold
                ) AS abusive_sources";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':window_start', $windowStart, PDO::PARAM_STR);
            $stmt->bindValue(':threshold', $safeThreshold, PDO::PARAM_INT);
            $stmt->execute();
            return (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('[SqlAccountLockoutStatisticsRepository] Abusive IP count failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * @return list<array{
     *     id: int,
     *     subject_type: string,
     *     subject_id: int|null,
     *     login_identifier: string,
     *     lockout_type: string,
     *     failed_attempts_count: int,
     *     primary_ip: string,
     *     ip_count: int,
     *     locked_at: string,
     *     locked_until: string|null,
     *     is_permanent: bool,
     *     is_user_active: bool
     * }>
     */
    private function fetchActiveLockoutRows(DateTimeImmutable $nowObj, int $limit): array
    {
        $now = $nowObj->format(self::DATETIME_FORMAT);
        $lockoutTable = $this->tablePrefix . 'sys_account_lockouts';
        $usersTable = $this->tablePrefix . 'mod_users_records';

        $sql = "SELECT
                    l.id,
                    l.subject_type,
                    l.subject_id,
                    l.login_identifier,
                    l.lockout_type,
                    l.failed_attempts_count,
                    l.source_ips,
                    l.locked_at,
                    l.locked_until,
                    COALESCE(u.special_access, 1) AS user_special_access
                FROM `{$lockoutTable}` AS l
                LEFT JOIN `{$usersTable}` AS u ON u.id = l.subject_id
                WHERE l.special_access = " . SpecialAccess::AVAILABLE . "
                  AND l.status = 'active'
                  AND (l.locked_until IS NULL OR l.locked_until > :now_active)
                ORDER BY l.locked_at DESC
                LIMIT {$limit}";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':now_active' => $now]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlAccountLockoutStatisticsRepository] Active threats query failed: ' . $e->getMessage());
            return [];
        }

        $items = [];
        foreach ($rows as $row) {
            $decodedIps = json_decode((string) ($row['source_ips'] ?? '[]'), true);
            $ips = is_array($decodedIps) ? array_values(array_filter($decodedIps, 'is_string')) : [];
            $lockedUntil = isset($row['locked_until']) && $row['locked_until'] !== ''
                ? (string) $row['locked_until']
                : null;
            $items[] = [
                'id'                    => (int) ($row['id'] ?? 0),
                'subject_type'          => (string) ($row['subject_type'] ?? 'user'),
                'subject_id'            => isset($row['subject_id']) ? (int) $row['subject_id'] : null,
                'login_identifier'      => (string) ($row['login_identifier'] ?? ''),
                'lockout_type'          => (string) ($row['lockout_type'] ?? 'brute_force'),
                'failed_attempts_count' => (int) ($row['failed_attempts_count'] ?? 0),
                'primary_ip'            => $ips[0] ?? '—',
                'ip_count'              => count($ips),
                'locked_at'             => (string) ($row['locked_at'] ?? ''),
                'locked_until'          => $lockedUntil,
                'is_permanent'          => $lockedUntil === null,
                'is_user_active'        => (int) ($row['user_special_access'] ?? 1) === 1,
            ];
        }

        return $items;
    }

    /**
     * @return list<array{
     *     ip_address: string,
     *     failed_attempts: int,
     *     targeted_accounts: int,
     *     last_seen_at: string
     * }>
     */
    private function fetchTopAggressiveIps(DateTimeImmutable $nowObj, int $limit, int $windowSeconds): array
    {
        $authTable = $this->tablePrefix . 'logs_user_auth_records';
        $safeWindow = max(300, $windowSeconds);
        $cutoff = $nowObj->modify("-{$safeWindow} seconds")->format(self::DATETIME_FORMAT);

        $sql = "SELECT
                    ip_address,
                    COUNT(*) AS failed_attempts,
                    COUNT(DISTINCT login_identifier) AS targeted_accounts,
                    MAX(created_at) AS last_seen_at
                FROM `{$authTable}`
                WHERE status = 0 AND created_at >= :cutoff AND ip_address <> ''
                GROUP BY ip_address
                ORDER BY failed_attempts DESC, last_seen_at DESC
                LIMIT {$limit}";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':cutoff' => $cutoff]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlAccountLockoutStatisticsRepository] Top IPs query failed: ' . $e->getMessage());
            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'ip_address'        => (string) ($row['ip_address'] ?? ''),
                'failed_attempts'   => (int) ($row['failed_attempts'] ?? 0),
                'targeted_accounts' => (int) ($row['targeted_accounts'] ?? 0),
                'last_seen_at'      => (string) ($row['last_seen_at'] ?? ''),
            ];
        }

        return $result;
    }
}
