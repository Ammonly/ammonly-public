<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for managing supported languages metadata.
 *
 * @package App\Core\Translation\Domain\Repository
 */
interface LanguageRepositoryInterface
{
    /**
     * Retrieves all active languages sorted by sort_order.
     *
     * @return array<string, array<string, mixed>> Map of active languages keyed by language code.
     */
    public function getActiveLanguages(): array;

    /**
     * Finds language metadata by primary key.
     *
     * @param int $id Language primary key.
     * @return array<string, mixed>|null Language row or null.
     */
    public function findLanguage(int $id): ?array;
}
