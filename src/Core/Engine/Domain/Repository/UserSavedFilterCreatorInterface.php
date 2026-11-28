<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for persisting user-created module list filter views from active column filters.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface UserSavedFilterCreatorInterface
{
    /**
     * Inserts a new saved filter record into the active tier's `{prefix}core_filter_records` table.
     *
     * @param int                         $moduleId      Target module ID.
     * @param string                      $label         Human-readable filter label.
     * @param list<string>                $visibleFields Ordered list of visible column keys.
     * @param list<array<string, string>> $conditions    Structured filter condition rules.
     * @param array<string, mixed>        $options       Sort, scope (`private`|`public`), and actor metadata.
     * @return int Newly created filter ID.
     */
    public function createSavedFilter(
        int $moduleId,
        string $label,
        array $visibleFields,
        array $conditions,
        array $options,
    ): int;
}
