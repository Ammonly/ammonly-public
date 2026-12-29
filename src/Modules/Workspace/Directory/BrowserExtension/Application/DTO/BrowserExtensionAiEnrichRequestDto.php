<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/user/browser-extension/ai-enrich`.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Application\DTO
 */
final readonly class BrowserExtensionAiEnrichRequestDto
{
    /**
     * @param list<array<string, mixed>> $items
     */
    public function __construct(
        #[Required]
        #[Regex(pattern: '/^bext_[a-f\d]{24}$/', message: 'Invalid pairing identifier format.')]
        public string $pairing_id = '',
        #[Required]
        #[Count(
            min: 1,
            max: 20,
            lessThanMinMessage: 'Provide at least one captured item to enrich.',
            greaterThanMaxMessage: 'Cannot enrich more than 20 items in a single AI batch.'
        )]
        public array $items = [],
        #[Length(max: 12, skipOnEmpty: true)]
        public string $locale = 'pl',
        public ?int $ai_user_id = null,
    ) {
    }
}
