<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Shared\Domain\Security\SafeStorefrontUrlSanitizer;

/**
 * Presentation facade delegating Storefront URL whitelisting to `SafeStorefrontUrlSanitizer`.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class SafeStorefrontUrlFilter
{
    public static function sanitize(string $url, string $fallback = '#'): string
    {
        return SafeStorefrontUrlSanitizer::sanitize($url, $fallback);
    }
}
