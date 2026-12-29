<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request payload for creating or updating a Document Folder.
 */
final readonly class DocumentFolderSaveDto
{
    public const array ALLOWED_COLORS = [
        'blue', 'azure', 'indigo', 'purple', 'pink', 'red', 'orange',
        'yellow', 'lime', 'green', 'teal', 'cyan', 'secondary',
    ];

    public function __construct(
        #[Required]
        #[Length(min: 1, max: 191, skipOnEmpty: true)]
        #[Data('folder_name')]
        public string $folderName = '',
        #[Integer(min: 1, max: 2147483647, skipOnEmpty: true)]
        #[Data('parent_id')]
        public ?int $parentId = null,
        #[In(self::ALLOWED_COLORS, skipOnEmpty: true)]
        public string $color = 'blue',
        #[Regex(pattern: '/^bi bi-[a-z0-9-]+$/', skipOnEmpty: true)]
        #[Data('icon_class')]
        public string $iconClass = 'bi bi-folder2',
        #[Integer(min: 0, max: 99999, skipOnEmpty: true)]
        #[Data('sort_order')]
        public int $sortOrder = 10,
    ) {
    }
}
