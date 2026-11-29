<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Session\Infrastructure\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Http\ClientCountryResolver;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\UserAgentTelemetryParser;
use PDO;

/**
 * Column-aware session telemetry builder and in-place session archiver for `{prefix}mod_user_sessions`.
 *
 * When extended session columns (`ended_at`, `device_type`, `session_hash`) are present in the schema,
 * destroyed, expired, and revoked sessions are archived in-place (`data = ''`, `ended_at`, `duration_seconds`,
 * `end_reason`, rotated `ended:<hash>` session token) instead of hard-deleting historical analytics.
 * Automatically falls back to legacy `INSERT`/`DELETE` on minimal SQLite unit-test schemas.
 *
 * @package App\Core\Session\Infrastructure\Handler
 */
final readonly class SessionLifecycleArchiver
{
    private const string PARAM_NOW_TS = ':now_ts';

    public static function hasExtendedSchema(PDO $pdo, string $table): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);

        return isset($cols['ended_at'], $cols['device_type'], $cols['session_hash']);
    }

    public static function hasEndedAtColumn(PDO $pdo, string $table): bool
    {
        return isset(SqlTableSchemaHelper::getTableColumns($pdo, $table)['ended_at']);
    }

    /**
     * Lightweight scalar navigation counter update inside the 60s session payload debounce window.
     *
     * @param array<string, mixed> $serverParams
     */
    public static function touchDebouncedNavigation(
        PDO $pdo, string $table, string $sessionToken, int $nowTs, array $serverParams, bool $isSqlite = false,
    ): void {
        $currentPath = self::extractCleanPath($serverParams);
        $cols = $currentPath !== null ? SqlTableSchemaHelper::getTableColumns($pdo, $table) : [];
        if (
            $currentPath === null
            || str_starts_with($currentPath, '/assets/')
            || preg_match('#(?:^|/)(?:api/v1|htmx)/#', $currentPath) === 1
            || !isset($cols['ended_at'], $cols['request_count'], $cols['last_path'], $cols['duration_seconds'])
        ) {
            return;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $durationExpr = self::buildDurationExpression($isSqlite, self::PARAM_NOW_TS);
        $sql = "UPDATE {$quoted} SET `request_count` = `request_count` + 1, "
            . "`last_path` = :last_path, `duration_seconds` = {$durationExpr} "
            . 'WHERE `session` = :session AND `ended_at` IS NULL';
        try {
            self::executeStatement($pdo, $sql, [
                ':last_path' => $currentPath, self::PARAM_NOW_TS => $nowTs, ':session' => $sessionToken,
            ]);
        } catch (\Exception $e) {
            error_log('[SessionLifecycleArchiver] Debounced touch skipped: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $baseParams
     * @param array<string, mixed> $serverParams
     * @param array<string, mixed> $sessionVars
     * @return array{0: string, 1: array<string, mixed>}
     */
    public static function buildWriteStatement(
        PDO $pdo, string $table, array $baseParams, array $serverParams, array $sessionVars, bool $isSqlite,
    ): array {
        $quotedTable = SqlIdentifierValidator::quote($table);
        if (!self::hasExtendedSchema($pdo, $table)) {
            return [self::buildLegacyUpsertSql($quotedTable, $isSqlite), $baseParams];
        }

        $snapshot = (new UserAgentTelemetryParser())->parseServerParams($serverParams);
        $ip = isset($baseParams[':ip_address']) ? (string) $baseParams[':ip_address'] : null;
        $countryCode = (new ClientCountryResolver(pdo: $pdo, tablePrefix: substr($table, 0, 2)))
            ->resolveFromServerParams($serverParams, $ip);
        $currentPath = self::extractCleanPath($serverParams);
        $defaultMethod = ($baseParams[':user_id'] ?? null) !== null ? 'password' : 'guest';
        $authMethod = !empty($sessionVars['auth_method']) && is_string($sessionVars['auth_method'])
            ? substr(trim($sessionVars['auth_method']), 0, 24)
            : $defaultMethod;

        $extendedParams = $baseParams + [
            ':session_hash'    => hash('sha256', (string) $baseParams[':session']),
            ':auth_method'     => $authMethod,
            ':is_mfa_verified' => !empty($sessionVars['is_mfa_verified']) ? 1 : 0,
            ':device_type'     => $snapshot->deviceType,
            ':browser_family'  => $snapshot->browserFamily,
            ':os_family'       => $snapshot->osFamily,
            ':accept_language' => $snapshot->acceptLanguage,
            ':country_code'    => $countryCode,
            ':entry_path'      => $currentPath,
            ':last_path'       => $currentPath,
            ':referrer_host'   => self::extractExternalReferrerHost($serverParams),
        ];

        return [self::buildExtendedUpsertSql($quotedTable, $isSqlite), $extendedParams];
    }

    /** Archives a single session in-place (or hard-deletes on legacy test schemas without `ended_at`). */
    public static function archiveBySessionToken(
        PDO $pdo, string $table, string $sessionToken, string $endReason = 'logout', bool $isSqlite = false,
    ): bool {
        $quoted = SqlIdentifierValidator::quote($table);
        if (!self::hasEndedAtColumn($pdo, $table)) {
            return self::executeStatement($pdo, "DELETE FROM {$quoted} WHERE `session` = :session", [
                ':session' => $sessionToken,
            ]);
        }

        $nowTs = time();
        $durationExpr = self::buildDurationExpression($isSqlite, self::PARAM_NOW_TS);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        $hashSet = isset($cols['session_hash']) ? '`session_hash` = COALESCE(`session_hash`, :session_hash), ' : '';
        $sql = "UPDATE {$quoted} SET `session` = :archived_token, {$hashSet}"
            . "`data` = '', `ended_at` = :ended_at, `end_reason` = :reason, `duration_seconds` = {$durationExpr} "
            . 'WHERE `session` = :session AND `ended_at` IS NULL';
        $params = [
            ':archived_token' => 'ended:' . substr(hash('sha256', $sessionToken . ':' . hrtime(true)), 0, 58),
            ':ended_at'       => date('Y-m-d H:i:s', $nowTs),
            ':reason'         => substr($endReason, 0, 24),
            ':now_ts'         => $nowTs,
            ':session'        => $sessionToken,
        ];
        if ($hashSet !== '') {
            $params[':session_hash'] = hash('sha256', $sessionToken);
        }

        return self::executeStatement($pdo, $sql, $params);
    }

    /** @param array<string, mixed> $params */
    private static function executeStatement(PDO $pdo, string $sql, array $params): bool
    {
        $stmt = $pdo->prepare($sql);
        if ($stmt === false) {
            return false;
        }
        $ok = $stmt->execute($params);
        $stmt->closeCursor();

        return $ok;
    }

    /** Archives expired active sessions in-place during GC / CRON cleanup. */
    public static function archiveExpired(
        PDO $pdo, string $table, int $idleCutoff, int $absLifetimeSeconds, bool $isSqlite,
    ): int|false {
        $quoted = SqlIdentifierValidator::quote($table);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        $hasEndedAt = isset($cols['ended_at']);
        $hasCreatedAt = isset($cols['created_at']);
        $sql = $hasEndedAt
            ? self::buildExpiredArchiveSql($quoted, $isSqlite)
            : self::buildLegacyExpiredDeleteSql($quoted, $isSqlite, $hasCreatedAt);
        $stmt = $pdo->prepare($sql);
        if ($stmt === false) {
            return false;
        }
        $stmt->bindValue(':idle_cutoff', $idleCutoff, PDO::PARAM_INT);
        if ($hasEndedAt) {
            $stmt->bindValue(':idle_reason_cutoff', $idleCutoff, PDO::PARAM_INT);
        }
        if ($hasEndedAt || $hasCreatedAt) {
            $stmt->bindValue(':abs', $absLifetimeSeconds, PDO::PARAM_INT);
        }
        $count = $stmt->execute() ? $stmt->rowCount() : false;
        $stmt->closeCursor();

        return $count;
    }

    private static function buildLegacyExpiredDeleteSql(string $quoted, bool $isSqlite, bool $hasCreatedAt): string
    {
        if (!$hasCreatedAt) {
            return "DELETE FROM {$quoted} WHERE `last_activity` < :idle_cutoff" . ($isSqlite ? '' : ' LIMIT 5000');
        }
        $cutoffSql = $isSqlite
            ? "datetime('now', '-' || :abs || ' seconds')"
            : 'DATE_SUB(NOW(6), INTERVAL :abs SECOND)';
        $limitSql = $isSqlite ? '' : ' LIMIT 5000';

        return "DELETE FROM {$quoted} WHERE `last_activity` < :idle_cutoff "
            . "OR (`created_at` IS NOT NULL AND `created_at` < {$cutoffSql}){$limitSql}";
    }

    /** Archives active sessions belonging to `$userId` in-place (or deletes on legacy schemas). */
    public static function archiveUserSessions(
        PDO $pdo, string $table, int $userId, string $endReason = 'revoked',
        ?int $onlyRowId = null, ?string $keepSessionToken = null,
    ): int {
        $quoted = SqlIdentifierValidator::quote($table);
        $isSqlite = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        [$whereSql, $params] = self::buildUserFilterClause($userId, $onlyRowId, $keepSessionToken);

        if (!self::hasEndedAtColumn($pdo, $table)) {
            $stmt = $pdo->prepare("DELETE FROM {$quoted} WHERE {$whereSql}");
            $stmt->execute($params);
            $count = (int) $stmt->rowCount();
            $stmt->closeCursor();

            return $count;
        }

        $tokenExpr = $isSqlite
            ? "('ended:' || lower(hex(randomblob(24))))"
            : "LEFT(CONCAT('ended:', SHA2(CONCAT(`session`, ':', `id`), 256)), 64)";
        $nowTs = time();
        $durationExpr = self::buildDurationExpression($isSqlite, self::PARAM_NOW_TS);
        $sql = "UPDATE {$quoted} SET `session` = {$tokenExpr}, `data` = '', "
            . "`ended_at` = :ended_at, `end_reason` = :reason, `duration_seconds` = {$durationExpr} "
            . "WHERE {$whereSql} AND `ended_at` IS NULL";

        $params[':ended_at'] = date('Y-m-d H:i:s', $nowTs);
        $params[':reason'] = substr($endReason, 0, 24);
        $params[self::PARAM_NOW_TS] = $nowTs;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $count = (int) $stmt->rowCount();
        $stmt->closeCursor();

        return $count;
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private static function buildUserFilterClause(
        int $userId, ?int $onlyRowId, ?string $keepSessionToken,
    ): array {
        $clauses = ['`user_id` = :user_id'];
        $params = [':user_id' => $userId];
        if ($onlyRowId !== null) {
            $clauses[] = '`id` = :id';
            $params[':id'] = $onlyRowId;
        }
        if ($keepSessionToken !== null && $keepSessionToken !== '') {
            $clauses[] = '`session` <> :keep_session';
            $params[':keep_session'] = $keepSessionToken;
        }

        return [implode(' AND ', $clauses), $params];
    }

    private static function buildExpiredArchiveSql(string $quotedTable, bool $isSqlite): string
    {
        if ($isSqlite) {
            return "UPDATE {$quotedTable} SET "
                . "`session` = ('ended:' || lower(hex(randomblob(24)))), `data` = '', "
                . "`ended_at` = datetime('now'), "
                . "`end_reason` = CASE WHEN `last_activity` < :idle_reason_cutoff "
                . "THEN 'idle_timeout' ELSE 'absolute_timeout' END, "
                . "`duration_seconds` = MAX(0, `last_activity` - "
                . "COALESCE(CAST(strftime('%s', `created_at`) AS INTEGER), `last_activity`)) "
                . 'WHERE `ended_at` IS NULL AND (`last_activity` < :idle_cutoff '
                . "OR (`created_at` IS NOT NULL AND `created_at` < datetime('now', '-' || :abs || ' seconds')))";
        }

        return "UPDATE {$quotedTable} SET "
            . "`session` = LEFT(CONCAT('ended:', SHA2(CONCAT(`session`, ':', `id`), 256)), 64), "
            . "`data` = '', `ended_at` = NOW(6), "
            . "`end_reason` = CASE WHEN `last_activity` < :idle_reason_cutoff "
            . "THEN 'idle_timeout' ELSE 'absolute_timeout' END, "
            . '`duration_seconds` = GREATEST(0, CAST(`last_activity` AS SIGNED) - '
            . 'CAST(UNIX_TIMESTAMP(`created_at`) AS SIGNED)) '
            . 'WHERE `ended_at` IS NULL AND (`last_activity` < :idle_cutoff '
            . 'OR (`created_at` IS NOT NULL AND `created_at` < DATE_SUB(NOW(6), INTERVAL :abs SECOND))) '
            . 'LIMIT 5000';
    }

    private static function buildDurationExpression(bool $isSqlite, string $endTimestampParam): string
    {
        if ($isSqlite) {
            return "MAX(0, {$endTimestampParam} - "
                . "COALESCE(CAST(strftime('%s', `created_at`) AS INTEGER), {$endTimestampParam}))";
        }

        return "GREATEST(0, CAST({$endTimestampParam} AS SIGNED) - CAST(UNIX_TIMESTAMP(`created_at`) AS SIGNED))";
    }

    private static function buildLegacyUpsertSql(string $quotedTable, bool $isSqlite): string
    {
        $insertPrefix = "INSERT INTO {$quotedTable} "
            . '(`session`, `user_id`, `user_type`, `auth_log_id`, `ip_address`, `user_agent`, `data`, `last_activity`) '
            . 'VALUES (:session, :user_id, :user_type, :auth_log_id, :ip_address, :user_agent, :data, :last_activity) ';

        if ($isSqlite) {
            return $insertPrefix
                . 'ON CONFLICT(`session`) DO UPDATE SET `user_id` = excluded.`user_id`, '
                . '`user_type` = excluded.`user_type`, `auth_log_id` = excluded.`auth_log_id`, '
                . '`ip_address` = excluded.`ip_address`, `user_agent` = excluded.`user_agent`, '
                . '`data` = excluded.`data`, `last_activity` = excluded.`last_activity`';
        }

        return $insertPrefix
            . 'ON DUPLICATE KEY UPDATE `user_id` = VALUES(`user_id`), '
            . '`user_type` = VALUES(`user_type`), `auth_log_id` = VALUES(`auth_log_id`), '
            . '`ip_address` = VALUES(`ip_address`), `user_agent` = VALUES(`user_agent`), '
            . '`data` = VALUES(`data`), `last_activity` = VALUES(`last_activity`)';
    }

    private static function buildExtendedUpsertSql(string $quotedTable, bool $isSqlite): string
    {
        $insert = "INSERT INTO {$quotedTable} "
            . '(`session`, `session_hash`, `user_id`, `user_type`, `auth_log_id`, `auth_method`, `is_mfa_verified`, '
            . '`ip_address`, `user_agent`, `device_type`, `browser_family`, `os_family`, `accept_language`, '
            . '`country_code`, `entry_path`, `last_path`, `referrer_host`, `request_count`, `data`, `last_activity`) '
            . 'VALUES (:session, :session_hash, :user_id, :user_type, :auth_log_id, :auth_method, :is_mfa_verified, '
            . ':ip_address, :user_agent, :device_type, :browser_family, :os_family, :accept_language, '
            . ':country_code, :entry_path, :last_path, :referrer_host, 1, :data, :last_activity) ';

        if ($isSqlite) {
            return $insert
                . 'ON CONFLICT(`session`) DO UPDATE SET '
                . '`session_hash` = COALESCE(`session_hash`, excluded.`session_hash`), '
                . '`user_id` = COALESCE(excluded.`user_id`, `user_id`), '
                . '`user_type` = excluded.`user_type`, '
                . '`auth_log_id` = COALESCE(excluded.`auth_log_id`, `auth_log_id`), '
                . '`auth_method` = excluded.`auth_method`, '
                . '`is_mfa_verified` = MAX(`is_mfa_verified`, excluded.`is_mfa_verified`), '
                . '`ip_address` = excluded.`ip_address`, `user_agent` = excluded.`user_agent`, '
                . '`device_type` = excluded.`device_type`, `browser_family` = excluded.`browser_family`, '
                . '`os_family` = excluded.`os_family`, '
                . '`accept_language` = COALESCE(excluded.`accept_language`, `accept_language`), '
                . '`country_code` = COALESCE(excluded.`country_code`, `country_code`), '
                . '`entry_path` = COALESCE(`entry_path`, excluded.`entry_path`), '
                . '`last_path` = COALESCE(excluded.`last_path`, `last_path`), '
                . '`referrer_host` = COALESCE(`referrer_host`, excluded.`referrer_host`), '
                . '`request_count` = `request_count` + 1, '
                . '`duration_seconds` = MAX(0, excluded.`last_activity` - '
                . "COALESCE(CAST(strftime('%s', `created_at`) AS INTEGER), excluded.`last_activity`)), "
                . '`data` = excluded.`data`, `last_activity` = excluded.`last_activity`';
        }

        return $insert
            . 'ON DUPLICATE KEY UPDATE '
            . '`session_hash` = COALESCE(`session_hash`, VALUES(`session_hash`)), '
            . '`user_id` = COALESCE(VALUES(`user_id`), `user_id`), '
            . '`user_type` = VALUES(`user_type`), '
            . '`auth_log_id` = COALESCE(VALUES(`auth_log_id`), `auth_log_id`), '
            . '`auth_method` = VALUES(`auth_method`), '
            . '`is_mfa_verified` = GREATEST(`is_mfa_verified`, VALUES(`is_mfa_verified`)), '
            . '`ip_address` = VALUES(`ip_address`), `user_agent` = VALUES(`user_agent`), '
            . '`device_type` = VALUES(`device_type`), `browser_family` = VALUES(`browser_family`), '
            . '`os_family` = VALUES(`os_family`), '
            . '`accept_language` = COALESCE(VALUES(`accept_language`), `accept_language`), '
            . '`country_code` = COALESCE(VALUES(`country_code`), `country_code`), '
            . '`entry_path` = COALESCE(`entry_path`, VALUES(`entry_path`)), '
            . '`last_path` = COALESCE(VALUES(`last_path`), `last_path`), '
            . '`referrer_host` = COALESCE(`referrer_host`, VALUES(`referrer_host`)), '
            . '`request_count` = `request_count` + 1, '
            . '`duration_seconds` = GREATEST(0, CAST(VALUES(`last_activity`) AS SIGNED) - '
            . 'CAST(UNIX_TIMESTAMP(`created_at`) AS SIGNED)), '
            . '`data` = VALUES(`data`), `last_activity` = VALUES(`last_activity`)';
    }

    /** @param array<string, mixed> $serverParams */
    private static function extractCleanPath(array $serverParams): ?string
    {
        $rawUri = trim((string) ($serverParams['REQUEST_URI'] ?? ''));
        if ($rawUri === '') {
            return null;
        }
        $path = (string) (parse_url($rawUri, PHP_URL_PATH) ?? '');
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $path) ?? '');

        return $clean !== '' ? substr($clean, 0, 255) : null;
    }

    /** @param array<string, mixed> $serverParams */
    private static function extractExternalReferrerHost(array $serverParams): ?string
    {
        $rawReferer = trim((string) ($serverParams['HTTP_REFERER'] ?? ''));
        $refHost = $rawReferer !== '' ? strtolower(trim((string) (parse_url($rawReferer, PHP_URL_HOST) ?? ''))) : '';
        if ($refHost === '') {
            return null;
        }
        $currentHost = strtolower(ClientIpResolver::fromEnvironment()->resolveServerHost($serverParams));
        $currentHostOnly = explode(':', $currentHost, 2)[0];

        return ($currentHostOnly !== '' && $refHost === $currentHostOnly) ? null : substr($refHost, 0, 128);
    }
}
