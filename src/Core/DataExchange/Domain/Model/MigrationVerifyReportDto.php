<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable post-migration reconciliation report comparing source and target counts/integrity.
 */
final readonly class MigrationVerifyReportDto
{
    /**
     * @param list<array{
     *     entity: string,
     *     source_count: int,
     *     target_count: int,
     *     mapped_count: int,
     *     passed: bool,
     *     detail: string
     * }> $reconciliations
     * @param list<string> $warnings
     */
    public function __construct(
        public bool $passed,
        public string $sourceSystem,
        public array $reconciliations,
        public array $warnings = [],
    ) {
    }
}
