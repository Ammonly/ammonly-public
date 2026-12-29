<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for persisting a Webmail Quick Response into `#22 mail_templates`.
 */
final readonly class WebmailQuickTemplateSaveDto
{
    public function __construct(
        #[Trim]
        #[Required]
        #[Length(min: 1, max: 128)]
        public string $name = '',
        #[Trim]
        #[Length(max: 255)]
        public string $subject = '',
        #[Trim]
        #[Required]
        #[Length(min: 1, max: 65535)]
        public string $bodyHtml = '',
    ) {
    }
}
