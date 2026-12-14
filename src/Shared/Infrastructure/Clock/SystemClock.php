<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Clock;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Domain\Clock\ClockInterface;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Central Infrastructure Clock Implementation with optional deterministic frozen instant.
 *
 * @package App\Shared\Infrastructure\Clock
 */
final readonly class SystemClock implements ClockInterface
{
    private DateTimeZone $timezone;

    public function __construct(
        ?DateTimeZone $timezone = null,
        private ?DateTimeImmutable $frozenInstant = null,
    ) {
        $this->timezone = $timezone ?? new DateTimeZone(date_default_timezone_get() ?: 'UTC');
    }

    /**
     * Creates a deterministic frozen clock pinned to a specific instant.
     */
    public static function frozen(DateTimeImmutable $instant): self
    {
        return new self($instant->getTimezone(), $instant);
    }

    /**
     * {@inheritdoc}
     */
    public function now(): DateTimeImmutable
    {
        return $this->frozenInstant ?? new DateTimeImmutable('now', $this->timezone);
    }
}
