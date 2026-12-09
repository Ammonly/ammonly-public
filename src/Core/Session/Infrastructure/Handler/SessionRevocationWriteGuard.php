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
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use PDO;

/**
 * Prevents concurrent or post-logout session resurrection (`#137`) by enforcing UPDATE-only writes
 * for pre-existing session IDs and rejecting archived `session_hash` tombstones.
 */
final readonly class SessionRevocationWriteGuard
{
    /**
     * Checks whether `$sessionToken` matches an archived session tombstone (`ended_at IS NOT NULL`).
     */
    public static function isArchivedSessionHash(PDO $pdo, string $table, string $sessionToken): bool
    {
        $cols = $sessionToken !== '' ? SqlTableSchemaHelper::getTableColumns($pdo, $table) : [];
        if (!isset($cols['ended_at'], $cols['session_hash'])) {
            return false;
        }
        $found = false;
        try {
            $quoted = SqlIdentifierValidator::quote($table);
            $stmt = $pdo->prepare(
                "SELECT 1 FROM {$quoted} WHERE `session_hash` = :hash AND `ended_at` IS NOT NULL LIMIT 1"
            );
            if ($stmt !== false && $stmt->execute([':hash' => hash('sha256', $sessionToken)])) {
                $found = $stmt->fetchColumn() !== false;
                $stmt->closeCursor();
            }
        } catch (Exception $e) {
            error_log('[SessionRevocationWriteGuard] Tombstone probe failed: ' . $e->getMessage());
        }

        return $found;
    }

    /**
     * Builds an UPDATE-only statement for a pre-existing session ID so concurrent revocations
     * (which rename `session` to `ended:...` or delete the row) affect 0 rows instead of re-inserting.
     *
     * @param array<string, mixed> $baseParams
     * @param array<string, mixed> $serverParams
     * @param array<string, mixed> $sessionVars
     * @return array{0: string, 1: array<string, mixed>}
     */
    public static function buildUpdateOnlyStatement(
        PDO $pdo,
        string $table,
        array $baseParams,
        array $serverParams,
        array $sessionVars,
        bool $isSqlite,
    ): array {
        $quotedTable = SqlIdentifierValidator::quote($table);
        if (!SessionLifecycleArchiver::hasExtendedSchema($pdo, $table)) {
            $where = SessionLifecycleArchiver::hasEndedAtColumn($pdo, $table)
                ? ' WHERE `session` = :session AND `ended_at` IS NULL'
                : ' WHERE `session` = :session';
            $sql = "UPDATE {$quotedTable} SET `user_id` = :user_id, `user_type` = :user_type, "
                . '`auth_log_id` = :auth_log_id, `ip_address` = :ip_address, `user_agent` = :user_agent, '
                . '`data` = :data, `last_activity` = :last_activity' . $where;

            return [$sql, $baseParams];
        }

        $snapshot = (new UserAgentTelemetryParser())->parseServerParams($serverParams);
        $ip = isset($baseParams[':ip_address']) ? (string) $baseParams[':ip_address'] : null;
        $prefix = TierRegistry::extractTablePrefix($table) ?? AppTier::panel()->prefix();
        $countryCode = (new ClientCountryResolver(pdo: $pdo, tablePrefix: $prefix))
            ->resolveFromServerParams($serverParams, $ip);
        $currentPath = self::extractCleanPath($serverParams);
        $hasUser = ($baseParams[':user_id'] ?? null) !== null;
        $authMethod = SessionAuthMethod::normalize($sessionVars['auth_method'] ?? null, $hasUser)->value;
        $mfaExpr = $isSqlite
            ? 'MAX(`is_mfa_verified`, :is_mfa_verified)'
            : 'GREATEST(`is_mfa_verified`, :is_mfa_verified)';
        $durExpr = $isSqlite
            ? "MAX(0, :dur_ts - COALESCE(CAST(strftime('%s', `created_at`) AS INTEGER), :dur_ts_fb))"
            : 'GREATEST(0, CAST(:dur_ts AS SIGNED) - CAST(UNIX_TIMESTAMP(`created_at`) AS SIGNED))';

        $lastAct = (int) ($baseParams[':last_activity'] ?? time());
        $params = $baseParams + [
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
            ':dur_ts'          => $lastAct,
        ];
        if ($isSqlite) {
            $params[':dur_ts_fb'] = $lastAct;
        }
        $sql = "UPDATE {$quotedTable} SET "
            . '`session_hash` = COALESCE(`session_hash`, :session_hash), '
            . '`user_id` = COALESCE(:user_id, `user_id`), `user_type` = :user_type, '
            . '`auth_log_id` = COALESCE(:auth_log_id, `auth_log_id`), `auth_method` = :auth_method, '
            . "`is_mfa_verified` = {$mfaExpr}, `ip_address` = :ip_address, `user_agent` = :user_agent, "
            . '`device_type` = :device_type, `browser_family` = :browser_family, `os_family` = :os_family, '
            . '`accept_language` = COALESCE(:accept_language, `accept_language`), '
            . '`country_code` = COALESCE(:country_code, `country_code`), '
            . '`entry_path` = COALESCE(`entry_path`, :entry_path), `last_path` = COALESCE(:last_path, `last_path`), '
            . '`referrer_host` = COALESCE(`referrer_host`, :referrer_host), `request_count` = `request_count` + 1, '
            . "`duration_seconds` = {$durExpr}, `data` = :data, `last_activity` = :last_activity "
            . 'WHERE `session` = :session AND `ended_at` IS NULL';

        return [$sql, $params];
    }

    /** @param array<string, mixed> $serverParams */
    private static function extractCleanPath(array $serverParams): ?string
    {
        $rawUri = trim((string) ($serverParams['REQUEST_URI'] ?? ''));
        $path = $rawUri !== '' ? (string) (parse_url($rawUri, PHP_URL_PATH) ?? '') : '';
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
