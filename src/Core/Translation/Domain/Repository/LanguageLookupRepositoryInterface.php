<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for strict uncached primary-key lookup of language records during translation editing.
 *
 * @package App\Core\Translation\Domain\Repository
 */
interface LanguageLookupRepositoryInterface
{
    /**
     * Loads a single language record row from `{prefix}core_language_records` by primary key.
     *
     * @return array<string, mixed>|null
     */
    public function findLanguageRow(int $id): ?array;
}
