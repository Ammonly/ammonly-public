<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Read-model query repository contract for profile permission matrix compilation.
 *
 * @package App\Modules\Panel\Identity\Profiles\Domain\Repository
 * @phpstan-type BatchFieldItem array{id: int, field_key: string, label: string, uitype_name: string, is_system: bool}
 */
interface ProfileMetadataQueryRepositoryInterface
{
    /**
     * Fetches core user summary attributes required to build a user permission matrix.
     *
     * @return array<string, mixed>|null
     */
    public function findUserSummaryById(int $userId): ?array;

    /**
     * Fetches all field definitions joined with UIType names grouped by integer `module_id`.
     *
     * @return array<int, list<BatchFieldItem>>
     */
    public function fetchAllFieldsGroupedByModule(): array;

    /**
     * Fetches active registered action definitions keyed by tier prefix and `'default'`.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function fetchRegisteredActions(): array;

    /**
     * Returns a stable runtime identity token for cache scoping.
     */
    public function cacheIdentityKey(): string;
}
