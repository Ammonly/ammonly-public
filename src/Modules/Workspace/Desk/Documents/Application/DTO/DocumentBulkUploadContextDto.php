<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Number;

/**
 * Validated request DTO for bulk document upload context relations.
 */
final readonly class DocumentBulkUploadContextDto
{
    public function __construct(
        #[Number(min: 1, skipOnEmpty: true)]
        public ?int $company_id = null,
        #[Number(min: 1, skipOnEmpty: true)]
        public ?int $project_id = null,
    ) {
    }
}
