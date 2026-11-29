<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Contract\AnalyticalReportProviderInterface;
use App\Core\AnalyticalReports\Domain\Exception\AnalyticalReportNotFoundException;
use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportDefinition;

/**
 * Central registry of declarative analytical report definitions registered by core modules,
 * workload tiers, and workspace extensions.
 *
 * @package App\Core\AnalyticalReports\Application\Service
 */
final class AnalyticalReportRegistry
{
    /** @var array<string, AnalyticalReportDefinition> */
    private array $definitions = [];

    /**
     * @param iterable<int|string, mixed> $initial
     */
    public function __construct(iterable $initial = [])
    {
        $this->registerMany($initial);
    }

    /**
     * Registers a single declarative report definition or associative array manifest.
     *
     * @param AnalyticalReportDefinition|array<string, mixed> $report
     */
    public function register(AnalyticalReportDefinition|array $report): void
    {
        $definition = $report instanceof AnalyticalReportDefinition
            ? $report
            : AnalyticalReportDefinition::fromArray($report);
        $this->definitions[$definition->key] = $definition;
    }

    /**
     * Registers all reports yielded by an `AnalyticalReportProviderInterface`.
     */
    public function registerProvider(AnalyticalReportProviderInterface $provider): void
    {
        foreach ($provider->getReports() as $item) {
            $this->register($item);
        }
    }

    /**
     * Registers a batch of definitions, providers, or associative array manifests.
     *
     * @param iterable<int|string, mixed> $items
     */
    public function registerMany(iterable $items): void
    {
        foreach ($items as $item) {
            if ($item instanceof AnalyticalReportProviderInterface) {
                $this->registerProvider($item);
            } elseif ($item instanceof AnalyticalReportDefinition || is_array($item)) {
                $this->register($item);
            }
        }
    }

    public function has(string $reportKey): bool
    {
        return isset($this->definitions[$reportKey]);
    }

    public function find(string $reportKey): ?AnalyticalReportDefinition
    {
        return $this->definitions[$reportKey] ?? null;
    }

    public function get(string $reportKey): AnalyticalReportDefinition
    {
        return $this->definitions[$reportKey] ?? throw AnalyticalReportNotFoundException::forKey($reportKey);
    }

    /**
     * Returns all registered reports, optionally filtered by active tier name.
     *
     * @return list<AnalyticalReportDefinition>
     */
    public function all(?string $tierName = null): array
    {
        $all = array_values($this->definitions);
        if ($tierName === null || trim($tierName) === '') {
            return $all;
        }

        return array_values(array_filter(
            $all,
            static fn(AnalyticalReportDefinition $def): bool => $def->isAvailableForTier($tierName)
        ));
    }
}
