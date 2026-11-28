<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Http\ClientCountryResolver;
use App\Core\Security\Http\UserAgentTelemetryParser;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Domain\Model\AuthAttemptLog;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Handles database logging and fail-closed querying for authentication attempts across tiers (`p_`/`h_`/`c_`/`s_`).
 */
final readonly class SqlUserAuthAttemptLogger
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s.u';

    private string $tablePrefix;
    private string $logsTableName;
    private string $quotedLogsTable;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolvedPrefix);
        if ($tier === null) {
            throw new InvalidArgumentException(sprintf('Invalid auth attempt table prefix "%s".', $resolvedPrefix));
        }

        $this->tablePrefix = $tier->prefix();
        $this->logsTableName = $this->tablePrefix . 'logs_user_auth_records';
        $this->quotedLogsTable = SqlIdentifierValidator::quote($this->logsTableName);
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
     * Records an authentication attempt log entry with column-aware client & GeoIP telemetry.
     */
    public function logAuthAttempt(AuthAttemptLog $attempt): int
    {
        $params = [
            ':user_id'          => $attempt->userId,
            ':actor_tier_id'    => $attempt->actorTierId,
            ':user_type'        => $attempt->userType,
            ':status'           => $attempt->status ? 1 : 0,
            ':failure_reason'   => $attempt->failureReason,
            ':login_identifier' => $attempt->loginIdentifier !== null
                ? substr($attempt->loginIdentifier, 0, 128)
                : null,
            ':ip_address'       => substr($attempt->ipAddress, 0, 45),
            ':user_agent'       => $attempt->userAgent !== null ? substr($attempt->userAgent, 0, 512) : null,
            ':http_protocol'    => $attempt->httpProtocol !== null ? substr($attempt->httpProtocol, 0, 16) : null,
            ':request_id'       => $attempt->requestId,
            ':created_at'       => (new DateTimeImmutable())->format(self::DATETIME_FORMAT),
        ];

        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->logsTableName);
        if (!isset($cols['event_type'], $cols['device_type'])) {
            $sql = "INSERT INTO {$this->quotedLogsTable} "
                . '(`user_id`, `actor_tier_id`, `user_type`, `status`, `failure_reason`, `login_identifier`, '
                . '`ip_address`, `user_agent`, `http_protocol`, `request_id`, `created_at`) '
                . 'VALUES (:user_id, :actor_tier_id, :user_type, :status, :failure_reason, :login_identifier, '
                . ':ip_address, :user_agent, :http_protocol, :request_id, :created_at)';

            return $this->executeLogAttempt($sql, $params);
        }

        $params += $this->buildExtendedTelemetryParams($attempt);
        $sql = "INSERT INTO {$this->quotedLogsTable} "
            . '(`user_id`, `actor_tier_id`, `user_type`, `event_type`, `auth_method`, `mfa_used`, `session_hash`, '
            . '`status`, `failure_reason`, `login_identifier`, `ip_address`, `user_agent`, `device_type`, '
            . '`browser_family`, `os_family`, `accept_language`, `country_code`, `http_protocol`, '
            . '`auth_duration_ms`, `request_id`, `created_at`) '
            . 'VALUES (:user_id, :actor_tier_id, :user_type, :event_type, :auth_method, :mfa_used, :session_hash, '
            . ':status, :failure_reason, :login_identifier, :ip_address, :user_agent, :device_type, '
            . ':browser_family, :os_family, :accept_language, :country_code, :http_protocol, '
            . ':auth_duration_ms, :request_id, :created_at)';

        return $this->executeLogAttempt($sql, $params);
    }

    /** @return array<string, mixed> */
    private function buildExtendedTelemetryParams(AuthAttemptLog $attempt): array
    {
        $parser = new UserAgentTelemetryParser();
        $rawAcceptLang = $attempt->acceptLanguage
            ?? (isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? (string) $_SERVER['HTTP_ACCEPT_LANGUAGE'] : null);
        $chMobile = isset($_SERVER['HTTP_SEC_CH_UA_MOBILE']) ? (string) $_SERVER['HTTP_SEC_CH_UA_MOBILE'] : null;
        $chPlatform = isset($_SERVER['HTTP_SEC_CH_UA_PLATFORM']) ? (string) $_SERVER['HTTP_SEC_CH_UA_PLATFORM'] : null;
        $parsed = $parser->parseHeaders($attempt->userAgent, $rawAcceptLang, $chMobile, $chPlatform);

        $countryCode = $attempt->countryCode !== null
            ? ClientCountryResolver::normalizeIsoCountryCode($attempt->countryCode)
            : (new ClientCountryResolver(pdo: $this->pdo, tablePrefix: $this->tablePrefix))
                ->resolveFromServerParams($_SERVER, $attempt->ipAddress);

        $sessionHash = $attempt->sessionHash;
        if ($sessionHash === null && session_status() === PHP_SESSION_ACTIVE && session_id() !== '') {
            $sessionHash = hash('sha256', session_id());
        }

        return [
            ':event_type'       => substr($attempt->eventType !== '' ? $attempt->eventType : 'login', 0, 24),
            ':auth_method'      => substr($attempt->authMethod !== '' ? $attempt->authMethod : 'password', 0, 24),
            ':mfa_used'         => $attempt->mfaUsed ? 1 : 0,
            ':session_hash'     => $sessionHash !== null ? substr($sessionHash, 0, 64) : null,
            ':device_type'      => substr($attempt->deviceType ?? $parsed->deviceType, 0, 16),
            ':browser_family'   => substr($attempt->browserFamily ?? $parsed->browserFamily, 0, 32),
            ':os_family'        => substr($attempt->osFamily ?? $parsed->osFamily, 0, 32),
            ':accept_language'  => $attempt->acceptLanguage ?? $parsed->acceptLanguage,
            ':country_code'     => $countryCode,
            ':auth_duration_ms' => $attempt->authDurationMs !== null ? max(0, $attempt->authDurationMs) : null,
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function executeLogAttempt(string $sql, array $params): int
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $e) {
            if ($params[':user_id'] !== null) {
                $params[':user_id'] = null;
                return $this->executeFallbackLogAttempt($sql, $params);
            }
            error_log('Failed to log auth attempt: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private function executeFallbackLogAttempt(string $sql, array $params): int
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $fallbackEx) {
            error_log('Failed to log auth attempt with null user_id: ' . $fallbackEx->getMessage());
            return 0;
        }
    }

    /**
     * Counts recent failed login attempts from a given IP address (fails closed by propagating storage errors).
     */
    public function countRecentFailedAttempts(string $ipAddress, int $windowSeconds = 900): int
    {
        $cutoff = (new DateTimeImmutable())
            ->sub(new DateInterval('PT' . max(1, $windowSeconds) . 'S'))
            ->format(self::DATETIME_FORMAT);
        $sql = "SELECT COUNT(*) FROM {$this->quotedLogsTable} "
            . 'WHERE `ip_address` = :ip AND `status` = 0 AND `created_at` >= :cutoff';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':ip', substr($ipAddress, 0, 45));
            $stmt->bindValue(':cutoff', $cutoff);
            $stmt->execute();

            return (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('Failed to count recent failed attempts by IP: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Counts recent failed login attempts for a username or email (fails closed by propagating storage errors).
     */
    public function countRecentFailedAttemptsByLogin(string $loginIdentifier, int $windowSeconds = 900): int
    {
        $cleanLogin = trim($loginIdentifier);
        if ($cleanLogin === '') {
            return 0;
        }

        $cutoff = (new DateTimeImmutable())
            ->sub(new DateInterval('PT' . max(1, $windowSeconds) . 'S'))
            ->format(self::DATETIME_FORMAT);
        $sql = "SELECT COUNT(*) FROM {$this->quotedLogsTable} "
            . 'WHERE `login_identifier` = :login AND `status` = 0 AND `created_at` >= :cutoff';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':login', substr($cleanLogin, 0, 128));
            $stmt->bindValue(':cutoff', $cutoff);
            $stmt->execute();

            return (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('Failed to count recent failed attempts by login: ' . $e->getMessage());
            throw $e;
        }
    }
}
