<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\Each;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request payload for assigning one or more Documents to a Folder (or clearing assignment).
 */
final readonly class AssignDocumentsFolderDto
{
    /**
     * @param list<int> $documentIds
     */
    public function __construct(
        #[Required]
        #[Count(min: 1, max: 200, skipOnEmpty: true)]
        #[Each([new Integer(min: 1, max: 2147483647)], skipOnEmpty: true)]
        #[Data('document_ids')]
        public array $documentIds = [],
        #[Integer(min: 1, max: 2147483647, skipOnEmpty: true)]
        #[Data('folder_id')]
        public ?int $folderId = null,
    ) {
    }
}
