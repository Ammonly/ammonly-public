<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Session\SessionInterface;

/**
 * Reads a session value the same way whether or not the session lock was already released.
 *
 * GET handlers close the session early to avoid lock contention. A plain `get()` on a closed session reopens it and
 * keeps the lock, while skipping closed sessions made the answer depend on whether some earlier call reopened it.
 * A closed session is reopened once per value, read, and released again; later reads use that remembered value.
 *
 * @package App\Core\Engine\Application\Service
 */
final class ReleasedSessionValueReader
{
    private const int MAX_ENTRIES = 64;

    /** @var array<string, mixed> */
    private static array $released = [];

    public static function read(SessionInterface $session, string $key): mixed
    {
        $id = $session->getId();
        if ($session->isActive()) {
            $value = $session->get($key);
            if ($id !== null) {
                self::remember($id . "\0" . $key, $value);
            }

            return $value;
        }
        if ($id === null) {
            return null;
        }
        $slot = $id . "\0" . $key;
        if (!array_key_exists($slot, self::$released)) {
            self::remember($slot, $session->get($key));
            $session->close();
        }

        return self::$released[$slot];
    }

    public static function reset(): void
    {
        self::$released = [];
    }

    private static function remember(string $slot, mixed $value): void
    {
        if (count(self::$released) >= self::MAX_ENTRIES && !array_key_exists($slot, self::$released)) {
            self::$released = [];
        }
        self::$released[$slot] = $value;
    }
}
