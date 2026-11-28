<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Updates\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\In;

/**
 * Validated DTO for Step 1 manual ZIP package inspection (`POST /api/v1/system/updates/inspect`).
 *
 * @package App\Modules\Admin\Updates\Presentation\Dto
 */
final readonly class InspectUpdatePackageRequestDto
{
    public function __construct(
        #[Trim]
        #[In(['panel', 'helpdesk', 'crm', 'shop'], skipOnEmpty: true)]
        public ?string $targetTier = null,
    ) {
    }
}
