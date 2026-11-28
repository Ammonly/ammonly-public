<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

use App\Core\Engine\Infrastructure\Repository\SqlNestedSetTreeRepository;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Coalesces O(N^2) NestedSet tree rebuilds during bulk seeding, demo generation, and imports
 * so coordinates are recomputed once per unique (table, scope) after the batch completes.
 */
final class NestedSetBatchDeferralContext implements ResettableCacheInterface
{
    private static int $deferralDepth = 0;

    /**
     * @var array<string, array{
     *     repository: SqlNestedSetTreeRepository,
     *     table: string,
     *     scope: array<string, mixed>,
     *     slug: string
     * }>
     */
    private static array $pendingRebuilds = [];

    /**
     * Enters deferred NestedSet mode (supports nested scopes).
     */
    public static function begin(): void
    {
        self::$deferralDepth++;
        RuntimeMemoryRegistry::register(self::class);
    }

    /**
     * Returns true when NestedSet rebuilds should be queued rather than executed per row.
     */
    public static function isDeferred(): bool
    {
        return self::$deferralDepth > 0;
    }

    /**
     * Queues a unique (repository, table, scope) tree rebuild for deferred execution.
     *
     * @param array<string, mixed> $scope
     */
    public static function defer(
        SqlNestedSetTreeRepository $repository,
        string $safeTable,
        array $scope,
        string $slugColumn
    ): void {
        ksort($scope);
        $scopeSignature = json_encode($scope) ?: '';
        $key = spl_object_id($repository) . ':' . $safeTable . ':' . $scopeSignature . ':' . $slugColumn;
        self::$pendingRebuilds[$key] = [
            'repository' => $repository,
            'table'      => $safeTable,
            'scope'      => $scope,
            'slug'       => $slugColumn,
        ];
        RuntimeMemoryRegistry::register(self::class);
    }

    /**
     * Exits one deferral scope and flushes queued rebuilds once the outermost scope completes.
     */
    public static function commitAndFlush(): int
    {
        if (self::$deferralDepth > 0) {
            self::$deferralDepth--;
        }
        if (self::$deferralDepth > 0 || self::$pendingRebuilds === []) {
            return 0;
        }

        $queued = self::$pendingRebuilds;
        self::$pendingRebuilds = [];

        $rebuiltNodes = 0;
        foreach ($queued as $item) {
            $service = new NestedSetTreeService($item['repository']);
            $rebuiltNodes += $service->rebuildTree($item['table'], $item['scope'], $item['slug']);
        }
        unset($queued);

        return $rebuiltNodes;
    }

    /**
     * Executes a callback inside a deferred NestedSet scope and guarantees flush/cleanup.
     *
     * @template TResult
     * @param callable(): TResult $callback
     * @return TResult
     */
    public static function runDeferred(callable $callback): mixed
    {
        self::begin();
        try {
            return $callback();
        } finally {
            self::commitAndFlush();
        }
    }

    /** {@inheritdoc} */
    public static function resetMemoryState(): void
    {
        self::$deferralDepth = 0;
        self::$pendingRebuilds = [];
    }
}
