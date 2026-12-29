<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * System Requirement Benchmark Model.
 *
 * Represents an infrastructure, runtime, environment or security benchmark.
 *
 * @package App\Modules\Panel\Server\About\Domain\Model
 */
final readonly class SystemRequirement
{
    /**
     * SystemRequirement constructor.
     *
     * @param int    $id               Primary key ID.
     * @param string $category         Category group (e.g. server, php, sql, cache, filesystem, security).
     * @param string $requirementKey   Unique requirement identifier key.
     * @param string $label            Human-readable label.
     * @param string $recommendedValue Recommended target configuration value.
     * @param string $minimumValue     Minimum acceptable value threshold.
     * @param string $severity         Severity level (critical, warning, recommended).
     * @param string $description      Detailed description of the requirement purpose.
     * @param string $impactOnFailure  Specification of problems and risks if unfulfilled.
     * @param int    $sortOrder        Display sort order within category.
     * @param bool   $isActive         Whether the check is currently active.
     */
    public function __construct(
        public int    $id,
        public string $category,
        public string $requirementKey,
        public string $label,
        public string $recommendedValue,
        public string $minimumValue,
        public string $severity,
        public string $description,
        public string $impactOnFailure,
        public int    $sortOrder = 10,
        public bool   $isActive = true
    ) {
    }

    /**
     * Creates instance from raw database array.
     *
     * @param array<string, mixed> $row Raw database row.
     * @return self New instance.
     */
    public static function fromArray(array $row): self
    {
        return new self(
            id: (int)($row['id'] ?? 0),
            category: (string)($row['category'] ?? 'server'),
            requirementKey: (string)($row['requirement_key'] ?? ''),
            label: (string)($row['label'] ?? ''),
            recommendedValue: (string)($row['recommended_value'] ?? ''),
            minimumValue: (string)($row['minimum_value'] ?? ''),
            severity: (string)($row['severity'] ?? 'recommended'),
            description: (string)($row['description'] ?? ''),
            impactOnFailure: (string)($row['impact_on_failure'] ?? ''),
            sortOrder: (int) ($row['sort_order'] ?? 10),
            isActive: array_key_exists('special_access', $row)
                ? ((int) $row['special_access']) === 1
                : (bool) ($row['is_active'] ?? true)
        );
    }
}
