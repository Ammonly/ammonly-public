<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Resolves the URL path prefix a tier is served under for the current request (`''` or `/<tier folder>`).
 *
 * A tier node behind a shared host keeps its folder in the request path (`/shop/cart`), so links must carry that
 * prefix even when the node runs a single tier profile. Only a request outside the folder on a standalone node is
 * served from the host root.
 *
 * @package App\Core\Tier\Application\Service
 */
final readonly class TierMountPrefixResolver
{
    public static function resolve(AppTier $tier, string $requestUri, bool $isStandaloneNode): string
    {
        $prefix = '/' . trim($tier->folderName(), '/');
        $path = parse_url($requestUri, PHP_URL_PATH);
        $path = is_string($path) ? $path : '';
        if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
            return $prefix;
        }

        return $isStandaloneNode ? '' : $tier->baseUri();
    }
}
