<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Model\ExportConfigDto;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated query DTO for `GET /htmx/engine/{module}/export-modal`.
 *
 * @package App\Core\DataExchange\Application\Dto
 */
final readonly class ExportModalQueryDto
{
    public function __construct(
        #[Trim]
        #[In([
            ExportConfigDto::SCOPE_ALL,
            ExportConfigDto::SCOPE_FILTERED,
            ExportConfigDto::SCOPE_SELECTED,
        ])]
        public string $scope = ExportConfigDto::SCOPE_ALL,
        #[Trim]
        #[Length(max: 2000)]
        #[Regex(pattern: '/^(?:\d+(?:\s*,\s*\d+)*)?$/', skipOnEmpty: true)]
        public string $ids = '',
    ) {
    }
}
