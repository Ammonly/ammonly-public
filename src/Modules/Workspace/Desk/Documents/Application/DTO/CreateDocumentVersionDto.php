<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for creating a new document version snapshot.
 */
final readonly class CreateDocumentVersionDto
{
    public function __construct(
        #[In(['major', 'minor', 'patch'], message: 'Invalid version type.')]
        public string $version_type = 'minor',
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $version_tag = null,
        #[Length(max: 2000, skipOnEmpty: true)]
        public ?string $change_summary = null,
    ) {
    }
}
