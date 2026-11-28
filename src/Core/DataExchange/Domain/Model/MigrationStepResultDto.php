<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable execution summary emitted by a single external migration step.
 */
final readonly class MigrationStepResultDto
{
    /**
     * @param list<string> $warnings
     */
    public function __construct(
        public string $stepKey,
        public int $processedCount,
        public int $createdCount,
        public int $updatedCount,
        public int $skippedCount = 0,
        public float $durationSeconds = 0.0,
        public array $warnings = [],
    ) {
    }
}
