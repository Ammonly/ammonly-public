<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Application contract resolving @mention and #record autocomplete suggestions for comment inputs.
 *
 * @package App\Modules\Comments\Application\Service
 */
interface CommentAutocompleteServiceInterface
{
    /**
     * Resolves matching users/structure nodes for @mentions or records for #references.
     *
     * @param string            $type  Suggestion type ('mention', 'record', 'hash').
     * @param string            $query Search string.
     * @param int               $limit Maximum suggestions to return.
     * @param PermissionContext $ctx   Authenticated actor permission context.
     * @return array<int, array<string, mixed>>
     */
    public function resolve(string $type, string $query, int $limit, PermissionContext $ctx): array;
}
