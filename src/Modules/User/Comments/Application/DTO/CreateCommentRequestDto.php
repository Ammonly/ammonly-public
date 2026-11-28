<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Validator\Attribute\Validate;
use Yiisoft\Hydrator\Validator\ValidatedInputInterface;
use Yiisoft\Hydrator\Validator\ValidatedInputTrait;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;
use Yiisoft\Validator\Rule\StringValue;

/**
 * Validated HTTP request payload DTO for comment creation on API and HTMX endpoints.
 *
 * Uses pre-hydration `#[Validate]` rules so malformed types (arrays, booleans, non-numeric parent IDs)
 * and empty/oversized content fail deterministically with HTTP 422 while allowing empty string
 * `parent_id=""` from HTML hidden form inputs.
 *
 * @package App\Modules\Comments\Application\DTO
 */
final class CreateCommentRequestDto implements ValidatedInputInterface
{
    use ValidatedInputTrait;

    public function __construct(
        #[Validate(
            new Required(message: 'Comment content cannot be empty.'),
            new StringValue(message: 'Comment content must be a string.'),
            new Length(min: 1, max: CreateCommentDto::MAX_CONTENT_LENGTH),
            new Regex(pattern: '/\S/u', message: 'Comment content cannot be empty.')
        )]
        public readonly string $content = '',
        #[Validate(new Integer(min: 1, max: 2147483647, skipOnEmpty: true))]
        public readonly ?int $parentId = null,
        public readonly bool $isPinned = false,
        public readonly bool $isVerified = false,
        public readonly bool $isInternal = false,
        public readonly bool $isSyncEnabled = false,
    ) {
    }

    /**
     * Normalizes optional parent ID (maps hydrated empty-string 0 to null).
     */
    public function resolvedParentId(): ?int
    {
        return ($this->parentId !== null && $this->parentId > 0) ? $this->parentId : null;
    }

    /**
     * Builds a CreateCommentDto combining route target identifiers with authorized moderation flags.
     *
     * @param array<int, array<string, mixed>> $attachments
     */
    public function toCreateCommentDto(
        string $targetModule,
        int $targetRecordId,
        bool $allowPin,
        bool $allowVerify,
        array $attachments = []
    ): CreateCommentDto {
        return new CreateCommentDto(
            targetModule:   $targetModule,
            targetRecordId: $targetRecordId,
            content:        $this->content,
            parentId:       $this->resolvedParentId(),
            isPinned:       $this->isPinned && $allowPin,
            isVerified:     $this->isVerified && $allowVerify,
            attachments:    $attachments
        );
    }

    /**
     * Exports ticket side-effect flags for TicketCommentLifecycleCoordinator.
     *
     * @return array{is_internal: bool, is_sync_enabled: bool}
     */
    public function toLifecycleFlags(): array
    {
        return [
            'is_internal'     => $this->isInternal,
            'is_sync_enabled' => $this->isSyncEnabled,
        ];
    }
}
