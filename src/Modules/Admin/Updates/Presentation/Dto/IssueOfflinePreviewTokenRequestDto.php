<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Updates\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for issuing a short-lived signed Offline Mode preview token
 * (`POST /api/v1/system/updates/offline/preview-token`).
 *
 * @package App\Modules\Admin\Updates\Presentation\Dto
 */
final readonly class IssueOfflinePreviewTokenRequestDto
{
    public function __construct(
        #[Trim]
        #[Required]
        #[Regex(pattern: '/^(panel|helpdesk|crm|shop)$/')]
        public string $tier = 'shop',
        #[Data('ttl_seconds')]
        #[Number(min: 60, max: 3600, skipOnEmpty: true)]
        public int $ttlSeconds = 900,
    ) {
    }
}
