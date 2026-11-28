<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/ai/chat/messages`.
 *
 * @package App\Core\Assistant\Application\DTO
 */
final readonly class AiChatSendPromptDto
{
    public function __construct(
        #[Required]
        #[Length(min: 1, max: 32000)]
        public string $prompt = '',
        public ?int $aiUserId = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $threadUuid = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $contextModule = null,
        public ?int $contextRecordId = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $openFormModule = null,
        #[Length(max: 16, skipOnEmpty: true)]
        public ?string $openFormMode = null,
        public ?int $openFormRecordId = null,
        /** @var array<string, mixed>|null */
        public ?array $openFormValues = null,
        #[Length(max: 12000, skipOnEmpty: true)]
        public ?string $externalClip = null,
        #[Length(max: 2048, skipOnEmpty: true)]
        public ?string $externalClipUrl = null,
        #[Length(max: 12, skipOnEmpty: true)]
        public string $locale = 'pl',
    ) {
    }
}
