<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Relation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\RelationMmLinkHookInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;

/**
 * Registry of module-provided M:M link hooks decoupled from `RelationMmManager`.
 */
final class RelationMmLinkHookRegistry implements ResettableCacheInterface
{
    /** @var array<string, RelationMmLinkHookInterface> */
    private static array $globalHooks = [];

    /** @var array<string, RelationMmLinkHookInterface> */
    private array $hooks = [];

    /** @param iterable<mixed> $hooks */
    public function __construct(iterable $hooks = [])
    {
        foreach ($hooks as $hook) {
            if ($hook instanceof RelationMmLinkHookInterface) {
                $this->register($hook);
            }
        }
    }

    public static function registerGlobal(RelationMmLinkHookInterface $hook): void
    {
        RuntimeMemoryRegistry::register(self::class);
        self::$globalHooks[self::resolveHookKey($hook)] = $hook;
    }

    public static function clearGlobalHooks(): void
    {
        self::$globalHooks = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearGlobalHooks();
    }

    public function register(RelationMmLinkHookInterface $hook): self
    {
        $this->hooks[self::resolveHookKey($hook)] = $hook;

        return $this;
    }

    /**
     * @return list<array{0: RelationMmLinkHookInterface, 1: array<string, mixed>}>
     */
    public function runBeforeLink(
        ModuleMetadata $sourceModule,
        int $sourceRecordId,
        ModuleMetadata $targetModule,
        int $targetRecordId,
        ?PermissionContext $context = null,
    ): array {
        $merged = array_replace(self::$globalHooks, $this->hooks);
        $pending = [];
        foreach ($merged as $hook) {
            $state = $hook->beforeLink($sourceModule, $sourceRecordId, $targetModule, $targetRecordId, $context);
            if ($state !== null) {
                $pending[] = [$hook, $state];
            }
        }

        return $pending;
    }

    /** @param list<array{0: RelationMmLinkHookInterface, 1: array<string, mixed>}> $pending */
    public function runAfterLink(array $pending, ?PermissionContext $context = null): void
    {
        foreach ($pending as [$hook, $state]) {
            $hook->afterLink($state, $context);
        }
    }

    private static function resolveHookKey(RelationMmLinkHookInterface $hook): string
    {
        $cls = $hook::class;

        return str_contains($cls, '@anonymous') ? ('anon:' . spl_object_id($hook)) : $cls;
    }
}
