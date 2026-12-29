<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for restoring a CMS page content version snapshot.
 *
 * @package App\Modules\Cms\Start\Pages\Application\DTO
 */
final readonly class RestoreContentVersionDto
{
    public function __construct(
        #[Required]
        #[Number(min: 1)]
        public int $versionId = 0,
        #[Length(max: 255)]
        public string $versionNote = '',
    ) {
    }
}
