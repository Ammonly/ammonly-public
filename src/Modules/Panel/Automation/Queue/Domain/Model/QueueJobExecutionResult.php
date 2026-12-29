<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Stringable;

/**
 * Immutable execution outcome returned by a background queue job handler.
 *
 * Carries human-readable diagnostic summary text together with an optional
 * relative action URL (e.g. batch archive download or target module view)
 * surfaced in the user task queue drawer and completion bell notification.
 */
final readonly class QueueJobExecutionResult implements Stringable
{
    public ?string $resultUrl;

    public function __construct(
        public string $outputLog,
        ?string $resultUrl = null,
    ) {
        $this->resultUrl = self::sanitizeRelativeUrl($resultUrl);
    }

    public static function of(string $outputLog, ?string $resultUrl = null): self
    {
        return new self($outputLog, $resultUrl);
    }

    public function __toString(): string
    {
        return $this->outputLog;
    }

    public static function sanitizeRelativeUrl(?string $url): ?string
    {
        $trimmed = is_string($url) ? trim($url) : '';
        if ($trimmed === '' || !str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//')) {
            return null;
        }
        if (preg_match('/[\r\n\0]/', $trimmed) === 1) {
            return null;
        }

        return mb_substr($trimmed, 0, 255);
    }
}
