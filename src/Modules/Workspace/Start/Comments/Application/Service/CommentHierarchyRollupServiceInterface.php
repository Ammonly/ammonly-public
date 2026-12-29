<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Interface for CommentHierarchyRollupService.
 *
 * @package App\Modules\Workspace\Start\Comments\Application\Service
 */
interface CommentHierarchyRollupServiceInterface
{
    /**
     * Resolves upward hierarchy references based on target module and record ID.
     *
     * @param string $module   Target module name.
     * @param int    $recordId Target record ID.
     * @return array{
     *     related_party_ref: string|null,
     *     company_id: int|null,
     *     partner_id: int|null,
     *     contact_id: int|null,
     *     process_ref: string|null,
     *     project_id: int|null,
     *     contract_id: int|null,
     *     subprocess_ref: string|null,
     *     ticket_id: int|null,
     *     task_id: int|null,
     *     stage_id: int|null
     * }
     */
    public function resolveHierarchy(string $module, int $recordId): array;
}
