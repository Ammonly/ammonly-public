<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/user/browser-extension/vision-ocr`.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Application\DTO
 */
final readonly class BrowserExtensionVisionOcrRequestDto
{
    public function __construct(
        #[Required]
        #[Regex(pattern: '/^bext_[a-f\d]{24}$/', message: 'Invalid pairing identifier format.')]
        public string $pairing_id = '',
        #[Required]
        #[Length(min: 32, max: 760000)]
        public string $image_base64 = '',
        #[Length(max: 64, skipOnEmpty: true)]
        public string $mime_type = 'image/png',
        #[Length(max: 12, skipOnEmpty: true)]
        public string $locale = 'pl',
        public ?int $ai_user_id = null,
    ) {
    }
}
