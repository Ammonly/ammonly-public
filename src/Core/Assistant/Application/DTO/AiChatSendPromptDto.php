<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Security\AiChatAttachmentSanitizer;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for `POST /api/v1/ai/chat/messages` supporting multimodal file/screenshot attachments.
 *
 * @package App\Core\Assistant\Application\DTO
 */
#[Callback(method: 'validatePromptOrAttachments')]
final readonly class AiChatSendPromptDto
{
    public function __construct(
        #[Length(max: 32000, skipOnEmpty: true)]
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
        /** @var list<array<string, mixed>>|null */
        #[Count(max: AiChatAttachmentSanitizer::MAX_ATTACHMENTS, skipOnEmpty: true)]
        #[Callback(method: 'validateAttachmentsShape', skipOnEmpty: true)]
        public ?array $attachments = null,
        #[Length(max: 12, skipOnEmpty: true)]
        public string $locale = 'pl',
    ) {
    }

    public function validatePromptOrAttachments(): Result
    {
        $result = new Result();
        $hasPrompt = trim($this->prompt) !== '';
        $hasAttachments = is_array($this->attachments) && $this->attachments !== [];
        if (!$hasPrompt && !$hasAttachments) {
            $result->addError('Prompt message or at least one attachment is required.', valuePath: ['prompt']);
        }

        return $result;
    }

    public function validateAttachmentsShape(mixed $value): Result
    {
        $result = new Result();
        if ($value === null) {
            return $result;
        }
        if (!is_array($value)) {
            $result->addError('Attachments must be an array.');

            return $result;
        }
        foreach ($value as $idx => $item) {
            if (!is_array($item)) {
                $result->addError('Each attachment must be an object.', valuePath: [(string) $idx]);
            }
        }

        return $result;
    }
}
