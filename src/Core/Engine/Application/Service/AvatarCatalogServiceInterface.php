<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Avatar Catalog Service Contract.
 *
 * @package App\Core\Engine\Application\Service
 */
interface AvatarCatalogServiceInterface
{
    /**
     * Retrieves all categories and their available avatar SVG URLs along with taken avatars.
     *
     * @param int|null $moduleId Active module ID for uniqueness checking.
     * @param int|null $recordId Current record ID being edited.
     * @return array{
     *     catalog: array<string, array<string, mixed>>,
     *     taken_avatars: list<string>,
     *     total_count: int
     * }
     */
    public function getCatalog(?int $moduleId = null, ?int $recordId = null): array;

    /**
     * Generates a new unique DiceBear SVG avatar and persists it locally.
     *
     * @param string      $avatarStyle DiceBear style name.
     * @param string|null $seed        Optional seed string.
     * @param int|null    $moduleId    Active module ID for uniqueness checking.
     * @param int|null    $recordId    Current record ID being edited.
     * @return array{avatar_url: string, style: string, seed: string}
     */
    public function generateAvatar(
        string $avatarStyle,
        ?string $seed = null,
        ?int $moduleId = null,
        ?int $recordId = null
    ): array;
}
