<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable report returned by an external migration plugin preflight schema and connectivity check.
 */
final readonly class MigrationPreflightReportDto
{
    /**
     * @param list<array{check: string, passed: bool, detail: string}> $checks
     * @param list<string>                                             $warnings
     * @param array<string, int|string>                                $metrics
     */
    public function __construct(
        public bool $passed,
        public string $sourceSystem,
        public array $checks,
        public array $warnings = [],
        public array $metrics = [],
    ) {
    }
}
