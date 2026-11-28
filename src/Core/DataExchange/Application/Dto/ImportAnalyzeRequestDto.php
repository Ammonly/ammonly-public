<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/engine/{module}/import/analyze`.
 *
 * @package App\Core\DataExchange\Application\Dto
 */
final readonly class ImportAnalyzeRequestDto
{
    public function __construct(
        #[Trim]
        #[Required(message: 'Valid file_path is required.')]
        #[Length(min: 1, max: 500, lessThanMinMessage: 'Valid file_path is required.')]
        #[Data('file_path')]
        public string $filePath = '',
    ) {
    }
}
