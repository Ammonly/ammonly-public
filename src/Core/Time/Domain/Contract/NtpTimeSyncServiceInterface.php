<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Time\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Domain Interface for Network Time Protocol (NTP) Time Synchronization Service.
 *
 * Provides clock-drift-aware authoritative timestamps and token expiration checks
 * using certified atomic time servers (GUM, NIST, Cloudflare).
 *
 * @package App\Core\Time\Domain\Contract
 */
interface NtpTimeSyncServiceInterface
{
    /**
     * Returns current authoritative Unix timestamp adjusted by verified NTP clock drift.
     *
     * @return int Authoritative Unix timestamp in seconds.
     */
    public function getAdjustedTimestamp(): int;

    /**
     * Returns current authoritative DateTimeImmutable instance adjusted by NTP clock drift.
     *
     * @return DateTimeImmutable Authoritative UTC DateTime.
     */
    public function getAdjustedDateTime(): DateTimeImmutable;

    /**
     * Returns current measured clock drift in seconds (positive if server clock is behind NTP).
     *
     * @return float Clock drift offset in seconds.
     */
    public function getClockDriftSeconds(): float;

    /**
     * Explicitly queries reference NTP server to measure and cache clock drift.
     *
     * @param string|null $host Optional NTP server hostname.
     * @param int $port NTP port (default 123).
     * @param int $timeout Socket timeout in seconds.
     * @return float Measured clock drift in seconds.
     */
    public function syncWithNtp(?string $host = null, int $port = 123, int $timeout = 2): float;

    /**
     * Checks if given expiration time is reached according to authoritative adjusted clock.
     *
     * @param DateTimeInterface $expiresAt Target expiration timestamp.
     * @return bool True if expired, false if still valid.
     */
    public function isTokenExpired(DateTimeInterface $expiresAt): bool;
}
