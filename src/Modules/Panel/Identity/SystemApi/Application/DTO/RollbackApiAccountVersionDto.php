<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Hydrated rollback request payload for `POST /api/v1/system/api-accounts/{id}/rollback`.
 */
final class RollbackApiAccountVersionDto
{
    public int $versionNo = 0;
}
