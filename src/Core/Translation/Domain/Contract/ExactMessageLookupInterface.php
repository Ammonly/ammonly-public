<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Finds a message stored under exactly this key in exactly this category (and its alias).
 *
 * Regular translation lookups also try other letter cases and the shared `app` catalogue, which is right for UI text
 * but wrong for stored option values: the SMTP mechanism `LOGIN` was shown as the "Sign in" button text.
 *
 * @package App\Core\Translation\Domain\Contract
 */
interface ExactMessageLookupInterface
{
    /** Returns the raw message for the key in the category, following the locale fallback chain, or null. */
    public function findExactMessage(string $id, string $category, string $locale): ?string;
}
