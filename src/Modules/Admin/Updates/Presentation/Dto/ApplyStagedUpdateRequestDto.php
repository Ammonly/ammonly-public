<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Updates\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for Step 2 confirmation and execution of a staged update (`POST /api/v1/system/updates/apply`).
 *
 * @package App\Modules\Admin\Updates\Presentation\Dto
 */
final readonly class ApplyStagedUpdateRequestDto
{
    public function __construct(
        #[Trim]
        #[Required]
        #[Regex('/\A[a-fA-F0-9]{32}\z/', message: 'Staging token must be a 32-character hexadecimal identifier.')]
        public string $stagingToken = '',
        #[Trim]
        #[In(['panel', 'helpdesk', 'crm', 'shop'], skipOnEmpty: true)]
        public ?string $targetTier = null,
        public bool $confirmBackup = false,
        public bool $deferFinalize = false,
    ) {
    }
}
