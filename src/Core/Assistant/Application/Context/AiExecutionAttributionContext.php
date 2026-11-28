<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Context;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use InvalidArgumentException;

/**
 * Scoped in-process attribution context recording the AI System User ID (`created_by`)
 * during human-confirmed AI mutations while preserving the human user as `owner`.
 *
 * Cannot be spoofed from external HTTP headers; opened strictly inside `runWithAiCreator()`
 * and guaranteed to reset via `finally` and `ResettableCacheInterface`.
 *
 * @package App\Core\Assistant\Application\Context
 */
final class AiExecutionAttributionContext implements ResettableCacheInterface
{
    private static ?int $activeAiCreatorUserId = null;

    /**
     * Executes `$callback` attributing `created_by` of inserted records to `$aiUserId`.
     *
     * @template T
     * @param int           $aiUserId Valid positive AI system user ID in `$currentTier->usersTable()`.
     * @param callable(): T $callback Mutation callback.
     * @return T
     */
    public static function runWithAiCreator(int $aiUserId, callable $callback): mixed
    {
        if ($aiUserId <= 0) {
            throw new InvalidArgumentException('AI creator user ID must be a positive integer.');
        }

        $previous = self::$activeAiCreatorUserId;
        self::$activeAiCreatorUserId = $aiUserId;
        try {
            return $callback();
        } finally {
            self::$activeAiCreatorUserId = $previous;
        }
    }

    public static function currentAiCreatorUserId(): ?int
    {
        return self::$activeAiCreatorUserId;
    }

    public static function resetMemoryState(): void
    {
        self::$activeAiCreatorUserId = null;
    }
}
