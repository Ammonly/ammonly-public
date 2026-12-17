<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated request DTO for `POST /api/v1/engine/{module}/{id}/mark-timeline-read`.
 */
final readonly class MarkTimelineReadRequestDto
{
    public const string SAFE_ISO_TIMESTAMP_PATTERN =
        '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d{1,6})?(?:Z|[+-]\d{2}:?\d{2})?)?$/';

    public function __construct(
        #[Trim]
        #[Data('up_to_timestamp')]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex(
            pattern: self::SAFE_ISO_TIMESTAMP_PATTERN,
            message: 'Invalid up_to_timestamp format.',
            skipOnEmpty: true
        )]
        public ?string $upToTimestamp = null,
    ) {
    }
}
