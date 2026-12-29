<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Settings\Domain\Security\SafeCmsUrlSanitizer;

/**
 * Presentation facade delegating Storefront URL whitelisting to `SafeCmsUrlSanitizer`.
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class SafeCmsUrlFilter
{
    public static function sanitize(string $url, string $fallback = '#'): string
    {
        return SafeCmsUrlSanitizer::sanitize($url, $fallback);
    }
}
