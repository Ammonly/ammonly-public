<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Validator\TierInputValidator;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for Phase B isolated schema/cache finalization (`POST /api/v1/system/updates/finalize`).
 *
 * @package App\Modules\Panel\Server\Updates\Presentation\Dto
 */
final readonly class FinalizeStagedUpdateRequestDto
{
    public function __construct(
        #[Trim]
        #[Required]
        #[Regex('/\A[a-fA-F0-9]{32}\z/', message: 'Finalize token must be a 32-character hexadecimal identifier.')]
        public string $finalizeToken = '',
        #[Trim]
        #[Callback(callback: [TierInputValidator::class, 'validateCanonicalTier'], skipOnEmpty: true)]
        public ?string $targetTier = null,
    ) {
    }
}
