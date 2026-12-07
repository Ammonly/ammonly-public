<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Request-scoped PSR-7 `ServerRequestInterface` holder cleared at the end of every dispatch cycle.
 *
 * Ensures layout blocks (`NavigationMenuBlock`, `SidebarMenuBlock`) rendered through `PositionManager`
 * always observe the active rewritten PSR-7 request (including subdomain `/` -> `/dashboard` rewrites
 * and request cookies) even when individual controllers omit `'request'` from Twig template context.
 */
final class ActiveHttpRequestContext implements ResettableCacheInterface
{
    private static ?ServerRequestInterface $currentRequest = null;

    public static function set(?ServerRequestInterface $request): void
    {
        self::$currentRequest = $request;
    }

    public static function current(): ?ServerRequestInterface
    {
        return self::$currentRequest;
    }

    public static function clear(): void
    {
        self::$currentRequest = null;
    }

    public static function resetMemoryState(): void
    {
        self::clear();
    }
}
