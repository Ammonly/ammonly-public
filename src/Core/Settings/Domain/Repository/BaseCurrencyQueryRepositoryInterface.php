<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for reading the active tier's base currency code from its Currencies module table.
 *
 * @package App\Core\Settings\Domain\Repository
 */
interface BaseCurrencyQueryRepositoryInterface
{
    /**
     * Resolves the uppercase ISO currency code marked `is_base = 1` in `{prefix}mod_currencies_records`, or `null`.
     */
    public function findActiveBaseCurrencyCode(string $tablePrefix): ?string;
}
