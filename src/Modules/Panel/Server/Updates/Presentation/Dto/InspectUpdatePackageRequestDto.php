<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Validator\TierInputValidator;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated DTO for Step 1 manual ZIP package inspection (`POST /api/v1/system/updates/inspect`).
 *
 * @package App\Modules\Panel\Server\Updates\Presentation\Dto
 */
final readonly class InspectUpdatePackageRequestDto
{
    public function __construct(
        #[Trim]
        #[Length(min: 2, max: 32, skipOnEmpty: true)]
        #[Regex(pattern: '/^[a-z][a-z0-9_-]{1,31}$/', skipOnEmpty: true)]
        #[Callback(callback: [TierInputValidator::class, 'validateCanonicalTier'], skipOnEmpty: true)]
        public ?string $targetTier = null,
    ) {
    }
}
