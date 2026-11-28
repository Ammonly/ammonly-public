<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable execution context passed to external migration plugins, preflight auditors, and steps.
 */
final readonly class MigrationRunContextDto
{
    /**
     * @param array<string, mixed> $options
     */
    public function __construct(
        public string $sourceSystem,
        public string $rootDir,
        public bool $dryRun = false,
        public bool $truncateTarget = false,
        public ?string $onlyStep = null,
        public array $options = [],
    ) {
    }
}
