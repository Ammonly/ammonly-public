<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Validator\TierInputValidator;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for `POST /api/v1/system/view-templates/import`.
 */
final readonly class ImportTemplatePackageRequestDto
{
    public function __construct(
        #[Regex('/^[a-z0-9_-]{2,48}$/i', message: 'Invalid template slug format.', skipOnEmpty: true)]
        public ?string $slug = null,
        #[Callback(callback: [TierInputValidator::class, 'validateCanonicalTier'], skipOnEmpty: true)]
        public ?string $targetTier = null,
    ) {
    }
}
