<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Time\Infrastructure\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Time\Domain\Contract\NtpTimeSyncServiceInterface;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Authoritative Time Synchronization Service with SSRF-Guarded NTP Clock Drift Compensation.
 *
 * Synchronizes local system clock with configured atomic NTP servers stored in `p_core_settings_records`,
 * enforcing `SsrfGuard::resolveAndValidateHost()`, RFC 5905 Kiss-o'-Death / Stratum / Leap Indicator
 * validation, and a strict +/- 300 second maximum accepted drift bound.
 *
 * @package App\Core\Time\Infrastructure\Service
 */
class NtpTimeSyncService implements NtpTimeSyncServiceInterface, ResettableCacheInterface
{
    /** @var int NTP epoch offset from Unix epoch (1970 - 1900 in seconds). */
    private const int NTP_EPOCH_OFFSET = 2208988800;

    /** @var int Cache TTL for clock drift in seconds (10 minutes). */
    private const int CACHE_TTL_SECONDS = 600;

    /** @var float Maximum accepted clock drift in seconds to prevent spoofed offset poisoning. */
    private const float MAX_ACCEPTED_DRIFT_SECONDS = 300.0;

    /** @var string Default primary NTP server fallback (empty when unconfigured). */
    private const string DEFAULT_NTP_HOST = '';

    /** @var float|null In-memory cached clock drift in seconds. */
    protected static ?float $memoryDrift = null;

    /** @var int|null Timestamp when in-memory drift was measured. */
    protected static ?int $memoryDriftTime = null;

    /**
     * @param PDO|null                           $pdo               Optional PDO for querying configured NTP settings.
     * @param string|null                        $cacheDir          Optional custom cache directory.
     * @param string|null                        $tablePrefix       Optional active tier table prefix.
     * @param bool                               $allowPrivateHosts Whether loopback/private NTP hosts are permitted.
     * @param Closure(string): list<string>|null $dnsResolver       Optional deterministic DNS resolver.
     */
    public function __construct(
        private readonly ?PDO $pdo = null,
        private readonly ?string $cacheDir = null,
        private readonly ?string $tablePrefix = null,
        private readonly bool $allowPrivateHosts = false,
        private readonly ?Closure $dnsResolver = null
    ) {
    }

    public static function resetMemoryState(): void
    {
        self::$memoryDrift = null;
        self::$memoryDriftTime = null;
    }

    /** {@inheritdoc} */
    public function getAdjustedTimestamp(): int
    {
        $drift = $this->getClockDriftSeconds();
        return (int) round(time() + $drift);
    }

    /** {@inheritdoc} */
    public function getAdjustedDateTime(): DateTimeImmutable
    {
        $adjustedTimestamp = $this->getAdjustedTimestamp();
        return (new DateTimeImmutable('@' . $adjustedTimestamp))->setTimezone(new DateTimeZone('UTC'));
    }

    /** {@inheritdoc} */
    public function getClockDriftSeconds(): float
    {
        $now = time();
        if (
            self::$memoryDrift !== null
            && self::$memoryDriftTime !== null
            && ($now - self::$memoryDriftTime) < self::CACHE_TTL_SECONDS
            && abs(self::$memoryDrift) <= self::MAX_ACCEPTED_DRIFT_SECONDS
        ) {
            return self::$memoryDrift;
        }

        $cachedDrift = $this->loadDriftFromDiskCache($now);
        if ($cachedDrift !== null) {
            self::$memoryDrift = $cachedDrift;
            self::$memoryDriftTime = $now;
            return $cachedDrift;
        }

        $measuredDrift = $this->syncWithNtp();
        self::$memoryDrift = $measuredDrift;
        self::$memoryDriftTime = $now;
        $this->saveDriftToDiskCache($measuredDrift, $now);

        return $measuredDrift;
    }

    /** {@inheritdoc} */
    public function syncWithNtp(?string $host = null, int $port = 123, int $timeout = 2): float
    {
        $targetHost = $host ?? $this->resolveConfiguredNtpHost();
        $drift = $this->queryNtpServer($targetHost, $port, $timeout);

        if ($drift === null && $host === null && $targetHost !== self::DEFAULT_NTP_HOST) {
            $drift = $this->queryNtpServer(self::DEFAULT_NTP_HOST, $port, $timeout);
        }

        return $drift ?? 0.0;
    }

    /** {@inheritdoc} */
    public function isTokenExpired(DateTimeInterface $expiresAt): bool
    {
        return $expiresAt->getTimestamp() <= $this->getAdjustedTimestamp();
    }

    private function queryNtpServer(string $host, int $port, int $timeout): ?float
    {
        $packet = $this->exchangeNtpPacket($host, $port, $timeout);
        if ($packet === null) {
            return null;
        }

        return $this->computeNtpDrift($packet['data'], $packet['send_time'], $packet['recv_time']);
    }

    /**
     * @return array{data: string, send_time: float, recv_time: float}|null
     */
    private function exchangeNtpPacket(string $host, int $port, int $timeout): ?array
    {
        $resolvedIp = $this->resolveSafeSocketIp($host, $port);
        if ($resolvedIp === null) {
            return null;
        }

        $socketHost = str_contains($resolvedIp, ':') ? ('[' . $resolvedIp . ']') : $resolvedIp;
        $connectTimeout = $timeout > 0 ? (float) $timeout : 0.01;
        $socket = $this->runQuietly(
            static function () use ($socketHost, $port, $connectTimeout): mixed {
                $errNo = 0;
                $errStr = '';
                return stream_socket_client('udp://' . $socketHost . ':' . $port, $errNo, $errStr, $connectTimeout);
            }
        );
        if (!is_resource($socket)) {
            return null;
        }

        if ($timeout > 0) {
            stream_set_timeout($socket, $timeout);
        } else {
            stream_set_timeout($socket, 0, 10000);
        }

        $requestPacket = "\x1b" . str_repeat("\0", 47);
        $response = false;
        $sendTime = 0.0;
        $recvTime = 0.0;
        if ($this->runQuietly(static fn(): int|false => fwrite($socket, $requestPacket)) === 48) {
            $sendTime = microtime(true);
            $response = $this->runQuietly(static fn(): string|false => fread($socket, 48));
            $recvTime = microtime(true);
        }
        fclose($socket);

        return ($response !== false && strlen($response) >= 48)
            ? ['data' => $response, 'send_time' => $sendTime, 'recv_time' => $recvTime]
            : null;
    }

    private function resolveSafeSocketIp(string $host, int $port): ?string
    {
        if (trim($host) === '' || $port < 1 || $port > 65535) {
            return null;
        }

        try {
            return SsrfGuard::resolveAndValidateHost($host, $this->allowPrivateHosts, $this->dnsResolver);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function computeNtpDrift(string $response, float $sendTime, float $recvTime): ?float
    {
        $ntpTimestamp = $this->extractValidatedNtpTimestamp($response);
        if ($ntpTimestamp === null) {
            return null;
        }

        $localTimestamp = ($sendTime + $recvTime) / 2.0;
        $drift = round($ntpTimestamp - $localTimestamp, 4);

        return abs($drift) <= self::MAX_ACCEPTED_DRIFT_SECONDS ? $drift : null;
    }

    private function extractValidatedNtpTimestamp(string $response): ?float
    {
        if (strlen($response) < 48 || !$this->isValidNtpHeader($response)) {
            return null;
        }

        $data = unpack('N12', $response);
        if ($data === false || (!isset($data[11]) && !isset($data[9]))) {
            return null;
        }

        $useTransmit = ((int) ($data[11] ?? 0)) > 0;
        $ntpSeconds = $useTransmit ? (int) $data[11] : (int) ($data[9] ?? 0);
        $ntpFraction = $useTransmit ? (int) ($data[12] ?? 0) : (int) ($data[10] ?? 0);

        return $ntpSeconds >= self::NTP_EPOCH_OFFSET
            ? (($ntpSeconds - self::NTP_EPOCH_OFFSET) + ($ntpFraction / 4294967296))
            : null;
    }

    private function isValidNtpHeader(string $response): bool
    {
        $leapIndicator = (ord($response[0]) >> 6) & 0x03;
        $stratum = ord($response[1]);

        return $leapIndicator !== 3 && $stratum >= 1 && $stratum <= 15;
    }

    private function resolveConfiguredNtpHost(): string
    {
        if ($this->pdo === null) {
            return self::DEFAULT_NTP_HOST;
        }

        $rawPrefix = $this->tablePrefix ?? (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix();
        $prefix = SqlIdentifierValidator::assertIdentifier($rawPrefix, 'table_prefix');
        $host = $this->queryNtpHostFromSettingsTable($prefix . 'core_settings_records');

        if ($host === '' && $prefix !== AppTier::panel()->prefix()) {
            return $this->queryNtpHostFromSettingsTable(AppTier::panel()->coreTable('settings_records'));
        }

        return $host;
    }

    private function queryNtpHostFromSettingsTable(string $tableName): string
    {
        if ($this->pdo === null) {
            return self::DEFAULT_NTP_HOST;
        }

        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $sql = "SELECT `setting_value` FROM {$quotedTable} "
            . "WHERE `setting_key` IN ('ntp_host', 'ntp.host') AND `special_access` = 1 "
            . 'ORDER BY `id` ASC LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt !== false) {
                $stmt->execute();
                $host = $stmt->fetchColumn();
                if (is_string($host) && trim($host) !== '') {
                    return trim($host);
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return self::DEFAULT_NTP_HOST;
    }

    private function loadDriftFromDiskCache(int $now): ?float
    {
        $payload = $this->readDriftCachePayload();
        if ($payload === null) {
            return null;
        }

        $age = $now - (int) $payload['timestamp'];
        $drift = (float) $payload['drift'];
        if ($age < 0 || $age >= self::CACHE_TTL_SECONDS || !is_finite($drift)) {
            return null;
        }

        return abs($drift) <= self::MAX_ACCEPTED_DRIFT_SECONDS ? $drift : null;
    }

    /**
     * @return array{drift: float, timestamp: int}|null
     */
    private function readDriftCachePayload(): ?array
    {
        $cachePath = $this->getCacheFilePath();
        $cacheDir = dirname($cachePath);
        if (is_link($cacheDir) || is_link($cachePath) || !is_file($cachePath)) {
            return null;
        }

        $raw = $this->runQuietly(static fn(): string|false => file_get_contents($cachePath));
        if ($raw === false || $raw === '') {
            return null;
        }

        $payload = json_decode($raw, true);
        return is_array($payload) && isset($payload['drift'], $payload['timestamp']) ? $payload : null;
    }

    private function saveDriftToDiskCache(float $drift, int $now): void
    {
        $cachePath = $this->getCacheFilePath();
        $cacheDir = dirname($cachePath);
        if (is_link($cacheDir)) {
            return;
        }
        if (!is_dir($cacheDir)) {
            $this->runQuietly(static fn(): bool => mkdir($cacheDir, 0750, true));
        }
        if (!is_dir($cacheDir) || is_link($cachePath)) {
            return;
        }

        $payload = json_encode(['drift' => $drift, 'timestamp' => $now]);
        if ($payload !== false) {
            $this->runQuietly(static fn(): int|false => file_put_contents($cachePath, $payload, LOCK_EX));
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function runQuietly(callable $operation): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    private function getCacheFilePath(): string
    {
        $dir = $this->cacheDir ?? (InstanceConfigPaths::rootDir() . '/storage/cache');
        return rtrim($dir, '/\\') . '/ntp_drift.json';
    }
}
