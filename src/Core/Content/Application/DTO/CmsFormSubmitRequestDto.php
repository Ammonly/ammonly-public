<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for CMS Interactive Form (`cms_form`) submissions across REST and HTMX endpoints.
 *
 * Hydrated exclusively via `RequestValidationService` (`InputSanitizerMiddleware` + `yiisoft/hydrator-validator`).
 *
 * @package App\Core\Content\Application\DTO
 */
final readonly class CmsFormSubmitRequestDto
{
    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $consents
     * @param array<string, mixed> $utm
     */
    public function __construct(
        #[Data('fields')]
        public array $fields = [],
        #[Data('consents')]
        public array $consents = [],
        #[Data('utm')]
        public array $utm = [],
        #[Data('source_url')]
        #[Length(max: 512, skipOnEmpty: true)]
        public string $sourceUrl = '',
        #[Data('language_code')]
        #[Length(max: 12, skipOnEmpty: true)]
        public string $languageCode = '',
        #[Data('website_url')]
        #[Length(max: 255, skipOnEmpty: true)]
        public string $websiteUrl = '',
        #[Data('pow_payload')]
        #[Length(max: 2048, skipOnEmpty: true)]
        public string $powPayload = '',
    ) {
    }
}
