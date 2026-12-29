<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data transfer object for creating a new comment.
 *
 * @package App\Modules\Workspace\Start\Comments\Application\DTO
 */
final readonly class CreateCommentDto
{
    public const int MAX_CONTENT_LENGTH = 65535;

    /**
     * CreateCommentDto constructor.
     *
     * @param array<int, array<string, mixed>> $attachments Uploaded files payload descriptors.
     */
    public function __construct(
        #[Required(message: 'Target module cannot be empty.')]
        #[Length(min: 1, max: 64)]
        #[Regex(pattern: '/^[a-z0-9_]+$/', message: 'Target module must contain lowercase alphanumeric or underscore.')]
        public string $targetModule,
        #[Required(message: 'Target record ID is required.')]
        #[Integer(min: 1, max: 2147483647)]
        public int $targetRecordId,
        #[Required(message: 'Comment content cannot be empty.')]
        #[Length(min: 1, max: self::MAX_CONTENT_LENGTH)]
        #[Regex(pattern: '/\S/u', message: 'Comment content cannot be empty.')]
        public string $content,
        #[Integer(min: 1, max: 2147483647, skipOnEmpty: true)]
        public ?int $parentId = null,
        public bool $isPinned = false,
        public bool $isVerified = false,
        public array $attachments = []
    ) {
    }
}
