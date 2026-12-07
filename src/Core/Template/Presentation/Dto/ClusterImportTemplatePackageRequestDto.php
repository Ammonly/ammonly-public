<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for signed `POST /api/v1/cluster/view-templates/import` peer calls.
 */
final readonly class ClusterImportTemplatePackageRequestDto
{
    public function __construct(
        #[Required(message: 'Encoded template archive is required.')]
        #[Length(min: 16, max: 35_000_000)]
        public string $archiveBase64 = '',
        #[Regex('/^[a-z0-9_-]{2,48}$/i', message: 'Invalid template slug format.', skipOnEmpty: true)]
        public ?string $slug = null,
    ) {
    }
}
