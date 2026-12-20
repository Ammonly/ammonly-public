<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Contract\PostPersistActionHandlerInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use PDO;

/**
 * Extensible registry of post-persist action handlers (zero `App\Modules\*` imports in Core Engine).
 */
final class PostPersistActionRegistry implements ResettableCacheInterface
{
    /** @var array<string, PostPersistActionHandlerInterface> */
    private static array $globalHandlers = [];

    /** @var array<string, PostPersistActionHandlerInterface> */
    private array $handlers = [];

    /** @param iterable<string|int, mixed> $handlers */
    public function __construct(iterable $handlers = [])
    {
        foreach ($handlers as $key => $handler) {
            if ($handler instanceof PostPersistActionHandlerInterface) {
                $this->register($handler, is_string($key) ? $key : null);
            }
        }
    }

    public static function registerGlobal(string $actionType, PostPersistActionHandlerInterface $handler): void
    {
        $key = trim($actionType);
        if ($key !== '') {
            RuntimeMemoryRegistry::register(self::class);
            self::$globalHandlers[$key] = $handler;
        }
    }

    public static function clearGlobalHandlers(): void
    {
        self::$globalHandlers = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearGlobalHandlers();
    }

    public function register(PostPersistActionHandlerInterface $handler, ?string $actionType = null): self
    {
        $key = ($actionType !== null && trim($actionType) !== '') ? trim($actionType) : $handler::class;
        $this->handlers[$key] = $handler;

        return $this;
    }

    public function resolve(string $actionType): ?PostPersistActionHandlerInterface
    {
        return $this->findInMap($this->handlers, $actionType)
            ?? $this->findInMap(self::$globalHandlers, $actionType);
    }

    /** @param array<string, PostPersistActionHandlerInterface> $map */
    private function findInMap(array $map, string $actionType): ?PostPersistActionHandlerInterface
    {
        if (isset($map[$actionType])) {
            return $map[$actionType];
        }
        $seenClasses = [];
        foreach ($map as $handler) {
            $cls = $handler::class;
            if (isset($seenClasses[$cls])) {
                continue;
            }
            $seenClasses[$cls] = true;
            if ($handler->supportsAction($actionType)) {
                return $handler;
            }
        }

        return null;
    }

    /**
     * @param array{data: array<string, mixed>, snapshot: ?array<string, mixed>, actor_user_id: ?int} $eventPayload
     */
    public function dispatch(
        string $actionType,
        PDO $pdo,
        string $tablePrefix,
        ModuleMetadata $module,
        int $recordId,
        array $eventPayload,
    ): bool {
        $handler = $this->resolve($actionType);
        if ($handler === null) {
            return false;
        }
        $handler->handle($actionType, $pdo, $tablePrefix, $module, $recordId, $eventPayload);

        return true;
    }
}
