<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Memory\Infrastructure;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Application\Service\RuntimeMemoryCleaner;
use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;
use PDO;
use PDOException;
use Psr\Container\ContainerInterface;
use WeakReference;
use Yiisoft\Di\StateResetter;
use Yiisoft\User\CurrentUser;

/**
 * Native Yii3 StateResetter bridge tracking instantiated request-scoped services via WeakReference
 * (zero memory retention leak and zero eager DI instantiation) and triggering RuntimeMemoryCleaner.
 */
final class YiiStateResetterBridge
{
    /** @var array<int, WeakReference<RequestMemoryResettableInterface>> */
    private array $tracked = [];

    /**
     * @param iterable<mixed>  $initialServices Optional already-instantiated services to track.
     * @param CurrentUser|null $currentUser     Optional active user state holder to clear between requests.
     * @param PDO|null         $pdo             Optional active PDO connection to roll back dangling transactions.
     */
    public function __construct(
        iterable $initialServices = [],
        private readonly ?CurrentUser $currentUser = null,
        private readonly ?PDO $pdo = null
    ) {
        foreach ($initialServices as $service) {
            if ($service instanceof RequestMemoryResettableInterface) {
                $this->track($service);
            }
        }
    }

    /**
     * Registers a stateful service via WeakReference so unused instances can still be garbage-collected.
     */
    public function track(RequestMemoryResettableInterface $service): void
    {
        $this->pruneCollectedReferences();
        $this->tracked[spl_object_id($service)] = WeakReference::create($service);
    }

    /**
     * Returns the count of currently live tracked services.
     */
    public function countTrackedLiveServices(): int
    {
        $this->pruneCollectedReferences();

        return count($this->tracked);
    }

    /**
     * Resets all live request-scoped buffers and runs RuntimeMemoryCleaner cycle/slab reclamation.
     *
     * @return array{
     *     tracked_reset: int,
     *     user_reset: bool,
     *     transaction_rolled_back: bool,
     *     reset_classes: int,
     *     callbacks_run: int,
     *     collected_cycles: int,
     *     reclaimed_bytes: int
     * }
     */
    public function resetTrackedState(bool $resetPeakUsage = false): array
    {
        $userReset = $this->resetCurrentUserIdentity();
        $rolledBack = $this->rollbackDanglingTransaction();

        $trackedReset = 0;
        foreach ($this->tracked as $objectId => $ref) {
            $instance = $ref->get();
            if ($instance === null) {
                unset($this->tracked[$objectId]);
                continue;
            }
            $instance->resetRequestMemory();
            $trackedReset++;
        }

        $cleanerStats = RuntimeMemoryCleaner::collectAndReset($resetPeakUsage);

        return [
            'tracked_reset'           => $trackedReset,
            'user_reset'              => $userReset,
            'transaction_rolled_back' => $rolledBack,
            'reset_classes'           => $cleanerStats['reset_classes'],
            'callbacks_run'           => $cleanerStats['callbacks_run'],
            'collected_cycles'        => $cleanerStats['collected_cycles'],
            'reclaimed_bytes'         => $cleanerStats['reclaimed_bytes'],
        ];
    }

    private function resetCurrentUserIdentity(): bool
    {
        if ($this->currentUser === null) {
            return false;
        }

        $this->currentUser->clearIdentityOverride();
        $this->currentUser->clear();

        return true;
    }

    private function rollbackDanglingTransaction(): bool
    {
        if ($this->pdo === null || !$this->pdo->inTransaction()) {
            return false;
        }

        try {
            return $this->pdo->rollBack();
        } catch (PDOException $e) {
            error_log('[YiiStateResetterBridge] Dangling transaction rollback failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Returns a bindable reset closure for Yiisoft\Di\StateResetter.
     */
    public function createResetClosure(): \Closure
    {
        return function (): void {
            $this->resetTrackedState();
        };
    }

    /**
     * Builds a configured Yii3 1.5+ StateResetter bound via constructor resetters (zero deprecated setResetters).
     */
    public static function createStateResetter(ContainerInterface $container): StateResetter
    {
        $resetters = [];
        if ($container->has(self::class)) {
            $bridge = $container->get(self::class);
            if ($bridge instanceof self) {
                $resetters[self::class] = $bridge->createResetClosure();
            }
        }

        return new StateResetter($container, $resetters);
    }

    private function pruneCollectedReferences(): void
    {
        foreach ($this->tracked as $objectId => $ref) {
            if ($ref->get() === null) {
                unset($this->tracked[$objectId]);
            }
        }
    }
}
