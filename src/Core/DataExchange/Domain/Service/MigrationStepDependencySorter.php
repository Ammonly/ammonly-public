<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Contract\ExternalMigrationStepInterface;
use InvalidArgumentException;

/**
 * Deterministic topological sorter and cycle detector for external migration step DAGs.
 */
final readonly class MigrationStepDependencySorter
{
    private const int STATE_VISITING = 1;
    private const int STATE_VISITED = 2;

    /**
     * Resolves topological execution order across all steps, or isolates a single `--only=<step>` target.
     *
     * @param list<ExternalMigrationStepInterface> $steps
     * @return list<ExternalMigrationStepInterface>
     */
    public function sort(array $steps, ?string $onlyStep = null): array
    {
        $indexed = $this->indexAndValidateSteps($steps);
        $ordered = $this->topologicalSort($indexed);
        if ($onlyStep === null || trim($onlyStep) === '') {
            return $ordered;
        }

        $targetKey = strtolower(trim($onlyStep));
        if (!isset($indexed[$targetKey])) {
            $available = implode(', ', array_keys($indexed));
            throw new InvalidArgumentException(
                sprintf("Unknown migration step '%s'. Available steps: %s", $onlyStep, $available ?: 'none')
            );
        }

        return [$indexed[$targetKey]];
    }

    /**
     * @param list<ExternalMigrationStepInterface> $steps
     * @return array<string, ExternalMigrationStepInterface>
     */
    private function indexAndValidateSteps(array $steps): array
    {
        $indexed = [];
        foreach ($steps as $step) {
            $key = strtolower(trim($step->getStepKey()));
            if ($key === '' || preg_match('/\A[a-z0-9_-]{2,64}\z/', $key) !== 1) {
                throw new InvalidArgumentException(sprintf("Invalid migration step key '%s'.", $step->getStepKey()));
            }
            if (isset($indexed[$key])) {
                throw new InvalidArgumentException(sprintf("Duplicate migration step key '%s'.", $key));
            }
            $indexed[$key] = $step;
        }

        foreach ($indexed as $key => $step) {
            foreach ($step->dependsOn() as $rawDep) {
                $depKey = strtolower(trim($rawDep));
                if (!isset($indexed[$depKey])) {
                    throw new InvalidArgumentException(
                        sprintf("Migration step '%s' depends on unknown step '%s'.", $key, $rawDep)
                    );
                }
            }
        }

        return $indexed;
    }

    /**
     * @param array<string, ExternalMigrationStepInterface> $indexed
     * @return list<ExternalMigrationStepInterface>
     */
    private function topologicalSort(array $indexed): array
    {
        /** @var array<string, int> $state */
        $state = [];
        /** @var list<ExternalMigrationStepInterface> $sorted */
        $sorted = [];

        foreach (array_keys($indexed) as $key) {
            if (!isset($state[$key])) {
                $this->visitNode($key, $indexed, $state, $sorted);
            }
        }

        return $sorted;
    }

    /**
     * @param array<string, ExternalMigrationStepInterface> $indexed
     * @param array<string, int>                            $state
     * @param list<ExternalMigrationStepInterface>          $sorted
     */
    private function visitNode(
        string $key,
        array $indexed,
        array &$state,
        array &$sorted,
    ): void {
        $currentState = $state[$key] ?? 0;
        if ($currentState === self::STATE_VISITED) {
            return;
        }
        if ($currentState === self::STATE_VISITING) {
            throw new InvalidArgumentException(sprintf("Circular dependency detected at migration step '%s'.", $key));
        }

        $state[$key] = self::STATE_VISITING;
        foreach ($indexed[$key]->dependsOn() as $dep) {
            $this->visitNode(strtolower(trim($dep)), $indexed, $state, $sorted);
        }
        $state[$key] = self::STATE_VISITED;
        $sorted[] = $indexed[$key];
    }
}
