<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Session\Infrastructure\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Exception\SystemConfigurationException;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Session\Application\Policy\PassiveSessionRequestMatcher;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;
use SessionHandlerInterface;
use SessionIdInterface;
use SessionUpdateTimestampHandlerInterface;

/** PDO-backed session handler storing tier-isolated sessions in `{prefix}mod_user_sessions`. */
class SqlSessionHandler implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface
{
    private const int MAX_USER_AGENT_LENGTH = 512;
    private const int MAX_READ_SNAPSHOTS = 16;
    private const string TABLE_SUFFIX = 'mod_user_sessions';

    /** @var array<string, array{data: string, time: int}> */
    private array $readSnapshots = [];
    /** @var array<string, true> */
    private array $knownExistingIds = [];
    /** @var array<string, true> */
    private array $mintedSessionIds = [];
    /** @var array<string, string> */
    private array $destroyReasons = [];

    private readonly string $tablePrefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
        private readonly int $idleTimeoutSeconds = 1800,
        private readonly int $absoluteLifetimeSeconds = 43200,
        private readonly bool $enableAgentBinding = false,
        private readonly ?AesGcmEncryptionService $encryption = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolvedPrefix);
        if ($tier === null || $tier->prefix() !== $resolvedPrefix) {
            throw new InvalidArgumentException(sprintf('Invalid session table prefix "%s".', $resolvedPrefix));
        }
        $this->tablePrefix = $tier->prefix();
    }

    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function updateTimestamp(string $id, string $data): bool { return $this->write($id, $data); }
    public function read(string $id): string
    {
        return $this->executeRead($this->tablePrefix . self::TABLE_SUFFIX, $id) ?? '';
    }

    public function create_sid(): string
    {
        $sid = bin2hex(random_bytes(32));
        $this->mintedSessionIds[$sid] = true;
        return $sid;
    }

    public function validateId(string $id): bool
    {
        return preg_match('/^[\w,-]{16,128}$/', $id) === 1
            && (isset($this->readSnapshots[$id]) || $this->read($id) !== '');
    }

    private function executeRead(string $table, string $id): ?string
    {
        try {
            $quotedTable = SqlIdentifierValidator::quote($table);
            $activeFilter = SessionLifecycleArchiver::hasEndedAtColumn($this->pdo, $table)
                ? ' AND `ended_at` IS NULL'
                : '';
            $sql = sprintf(
                'SELECT `data`, `last_activity`, `created_at`, `user_agent` '
                . 'FROM %s WHERE `session` = :session%s LIMIT 1',
                $quotedTable,
                $activeFilter
            );
            $stmt = $this->pdo->prepare($sql);
            if ($stmt === false || !$stmt->execute([':session' => $id])) {
                return null;
            }
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $this->processFetchedSessionRow($row, $id);
        } catch (Exception $e) {
            error_log('[SqlSessionHandler] Read query failed: ' . $e->getMessage());

            return null;
        }
    }

    /** @param array<string, mixed>|false $row */
    private function processFetchedSessionRow(array|false $row, string $id): string
    {
        if ($row === false || !isset($row['data'])) {
            return '';
        }
        $dataStr = $this->isSessionExpiredOrHijacked($row, $id)
            ? null
            : SessionPayloadCipher::open((string) $row['data'], $this->tablePrefix, $id, $this->encryption);
        if ($dataStr === null) {
            $this->destroyReasons[$id] ??= 'tampered_payload';
            $this->destroy($id);
            return '';
        }
        $this->knownExistingIds[$id] = true;
        unset($this->mintedSessionIds[$id]);
        $storedActivity = (int) ($row['last_activity'] ?? 0);
        $this->rememberSnapshot($id, $dataStr, $storedActivity > 0 ? $storedActivity : time());

        return $dataStr;
    }

    private function rememberSnapshot(string $id, string $data, int $timestamp): void
    {
        unset($this->readSnapshots[$id]);
        if (count($this->readSnapshots) >= self::MAX_READ_SNAPSHOTS) {
            $oldest = array_key_first($this->readSnapshots);
            if ($oldest !== null) {
                unset($this->readSnapshots[$oldest]);
            }
        }
        $this->readSnapshots[$id] = ['data' => $data, 'time' => $timestamp];
    }

    /** @param array<string, mixed> $row */
    private function isSessionExpiredOrHijacked(array $row, string $id = ''): bool
    {
        $now = time();
        $lastActivity = (int) ($row['last_activity'] ?? 0);
        $createdAt = strtotime((string) ($row['created_at'] ?? ''));

        $isIdleExpired = $this->idleTimeoutSeconds > 0 && ($now - $lastActivity) > $this->idleTimeoutSeconds;
        $isAbsoluteExpired = $this->absoluteLifetimeSeconds > 0 && $createdAt > 0
            && ($now - $createdAt) > $this->absoluteLifetimeSeconds;

        if ($isIdleExpired || $isAbsoluteExpired) {
            if ($id !== '') {
                $this->destroyReasons[$id] = $isIdleExpired ? 'idle_timeout' : 'absolute_timeout';
            }
            return true;
        }

        return $this->isAgentBindingMismatch($row, $id);
    }

    /** @param array<string, mixed> $row */
    private function isAgentBindingMismatch(array $row, string $id): bool
    {
        if (!$this->enableAgentBinding || empty($row['user_agent'])) {
            return false;
        }
        $storedUa = $this->normalizeUserAgent((string) $row['user_agent']) ?? '';
        $rawCurrentUa = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null;
        $currentUa = $this->normalizeUserAgent($rawCurrentUa) ?? '';
        $hijacked = $currentUa === '' || !hash_equals($storedUa, $currentUa);
        if ($hijacked && $id !== '') {
            $this->destroyReasons[$id] = 'ua_mismatch';
        }

        return $hijacked;
    }

    public function write(string $id, string $data): bool
    {
        $now = time();
        $table = $this->tablePrefix . self::TABLE_SUFFIX;
        $isPassive = PassiveSessionRequestMatcher::isPassiveServerParams($_SERVER) && isset($this->readSnapshots[$id]);
        $lastActivity = $isPassive ? $this->readSnapshots[$id]['time'] : $now;
        if ($this->shouldSkipFullPersistence($id, $data, $table, $lastActivity, $isPassive)) {
            return true;
        }

        try {
            $params = $this->buildWriteParameters($id, $data, $lastActivity);
        } catch (SystemConfigurationException $e) {
            error_log('[SqlSessionHandler] Refusing to persist unencrypted session payload: ' . $e->getMessage());
            return false;
        }
        $isRevokedTombstone = $params !== null
            && !isset($this->mintedSessionIds[$id])
            && SessionRevocationWriteGuard::isArchivedSessionHash($this->pdo, $table, $id);
        if ($isRevokedTombstone) {
            unset($this->readSnapshots[$id], $this->knownExistingIds[$id]);
        }

        return $params === null || $isRevokedTombstone || (
            $this->executeWrite($table, $params, $id, $data, $lastActivity)
            && SessionImpersonationLink::sync($this->pdo, $table, $id, $_SESSION ?? [])
        );
    }

    private function shouldSkipFullPersistence(
        string $id, string $data, string $table, int $lastActivity, bool $isPassive
    ): bool {
        if ($isPassive) {
            return $this->isPayloadSemanticallyUnchanged($id, $data);
        }
        if (!$this->isUnchangedWithinDebounceWindow($id, $data, $lastActivity)) {
            return false;
        }
        SessionLifecycleArchiver::touchDebouncedNavigation(
            $this->pdo, $table, $id, $lastActivity, $_SERVER, $this->isSqliteDriver()
        );
        return true;
    }

    /** @return array<string, mixed>|null */
    private function buildWriteParameters(string $id, string $data, int $lastActivity): ?array
    {
        $coreUserId = !empty($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
        $shopCustomerId = !empty($_SESSION['shop_customer_id']) ? (int) $_SESSION['shop_customer_id'] : null;
        $userId = $coreUserId ?? $shopCustomerId;
        if ($userId === null && trim($data) === '' && !isset($this->readSnapshots[$id])) {
            return null;
        }
        $defaultType = match (true) {
            $coreUserId !== null     => 'administrator',
            $shopCustomerId !== null => 'customer',
            default                  => 'guest',
        };
        $rawUa = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null;

        return [
            ':session'       => $id,
            ':user_id'       => $userId,
            ':user_type'     => !empty($_SESSION['user_type']) ? (string) $_SESSION['user_type'] : $defaultType,
            ':auth_log_id'   => !empty($_SESSION['auth_log_id']) ? (int) $_SESSION['auth_log_id'] : null,
            ':ip_address'    => isset($_SERVER['REMOTE_ADDR'])
                ? ClientIpResolver::fromEnvironment()->resolveServerParams($_SERVER) : null,
            ':user_agent'    => $this->normalizeUserAgent($rawUa),
            ':data'          => SessionPayloadCipher::seal($data, $this->tablePrefix, $id, $this->encryption),
            ':last_activity' => $lastActivity,
        ];
    }

    private function isUnchangedWithinDebounceWindow(string $id, string $data, int $lastActivity): bool
    {
        if (!isset($this->readSnapshots[$id])) {
            return false;
        }
        $windowSeconds = min(30, max(5, intdiv(max(60, $this->idleTimeoutSeconds), 12)));

        return ($lastActivity - $this->readSnapshots[$id]['time']) < $windowSeconds
            && $this->isPayloadSemanticallyUnchanged($id, $data);
    }

    private function isPayloadSemanticallyUnchanged(string $id, string $data): bool
    {
        if (!isset($this->readSnapshots[$id])) {
            return false;
        }
        $prevData = $this->readSnapshots[$id]['data'];

        return $prevData === $data || self::stripActivityStamp($prevData) === self::stripActivityStamp($data);
    }

    private static function stripActivityStamp(string $raw): string
    {
        return (string) preg_replace('/(?:last_activity\|i:\d+;|s:13:"last_activity";i:\d+;)/', '', $raw);
    }

    private function normalizeUserAgent(?string $userAgent): ?string
    {
        return $userAgent !== null ? substr($userAgent, 0, self::MAX_USER_AGENT_LENGTH) : null;
    }

    /** @param array<string, mixed> $params */
    private function executeWrite(string $table, array $params, string $id, string $data, int $lastActivity): bool
    {
        $isUpdateOnly = isset($this->knownExistingIds[$id]) && !isset($this->mintedSessionIds[$id]);
        [$sql, $boundParams] = $isUpdateOnly
            ? SessionRevocationWriteGuard::buildUpdateOnlyStatement(
                $this->pdo, $table, $params, $_SERVER, $_SESSION ?? [], $this->isSqliteDriver()
            )
            : SessionLifecycleArchiver::buildWriteStatement(
                $this->pdo, $table, $params, $_SERVER, $_SESSION ?? [], $this->isSqliteDriver()
            );

        try {
            $stmt = $this->pdo->prepare($sql);
            $success = $stmt !== false && $stmt->execute($boundParams);
            $affected = ($stmt !== false && $success) ? $stmt->rowCount() : 0;
            if ($stmt !== false) {
                $stmt->closeCursor();
            }
        } catch (PDOException $e) {
            $success = $this->retryWithoutAuthLogOnFkViolation($sql, $boundParams, $e);
            $affected = $success ? 1 : 0;
        }

        if ($isUpdateOnly && $affected === 0) {
            unset($this->readSnapshots[$id], $this->knownExistingIds[$id]);
            return true;
        }
        if ($success) {
            $this->knownExistingIds[$id] = true;
            unset($this->mintedSessionIds[$id]);
            $this->rememberSnapshot($id, $data, $lastActivity);
        }

        return $success;
    }

    /** @param array<string, mixed> $params */
    private function retryWithoutAuthLogOnFkViolation(string $sql, array $params, PDOException $exception): bool
    {
        $sqlState = (string) $exception->getCode();
        $isIntegrityViolation = $sqlState === '23000'
            || (is_array($exception->errorInfo) && (string) ($exception->errorInfo[0] ?? '') === '23000');

        if (!$isIntegrityViolation || ($params[':auth_log_id'] ?? null) === null) {
            error_log('[SqlSessionHandler] Write query failed: ' . $exception->getMessage());
            return false;
        }

        try {
            $params[':auth_log_id'] = null;
            $stmt = $this->pdo->prepare($sql);
            $success = $stmt !== false && $stmt->execute($params);
            if ($stmt !== false) {
                $stmt->closeCursor();
            }
            return $success;
        } catch (Exception $retryException) {
            error_log('[SqlSessionHandler] Write retry without auth_log_id failed: ' . $retryException->getMessage());
            return false;
        }
    }

    private function isSqliteDriver(): bool
    {
        try {
            return strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        } catch (Exception $e) {
            error_log('[SqlSessionHandler] Driver check failed: ' . $e->getMessage());
            return false;
        }
    }

    public function destroy(string $id): bool
    {
        unset($this->readSnapshots[$id], $this->knownExistingIds[$id], $this->mintedSessionIds[$id]);
        $reason = $this->destroyReasons[$id] ?? 'logout';
        unset($this->destroyReasons[$id]);

        try {
            return SessionLifecycleArchiver::archiveBySessionToken(
                $this->pdo, $this->tablePrefix . self::TABLE_SUFFIX, $id, $reason, $this->isSqliteDriver()
            );
        } catch (Exception $e) {
            error_log('[SqlSessionHandler] Destroy query failed: ' . $e->getMessage());
            return false;
        }
    }

    public function gc(int $max_lifetime): int|false
    {
        try {
            $effectiveIdle = $this->idleTimeoutSeconds > 0 ? $this->idleTimeoutSeconds : $max_lifetime;
            $idleCutoff = time() - min($max_lifetime, $effectiveIdle);
            $absCutoff = $this->absoluteLifetimeSeconds > 0 ? $this->absoluteLifetimeSeconds : 43200;

            return SessionLifecycleArchiver::archiveExpired(
                $this->pdo, $this->tablePrefix . self::TABLE_SUFFIX, $idleCutoff, $absCutoff, $this->isSqliteDriver()
            );
        } catch (Exception $e) {
            error_log('[SqlSessionHandler] Garbage collection failed: ' . $e->getMessage());
            return false;
        }
    }
}
