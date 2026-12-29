<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Logs\LogsApi\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;

/**
 * Validated request DTO for browser JavaScript error reports.
 *
 * @package App\Modules\Panel\Logs\LogsApi\Application\DTO
 */
final readonly class JsErrorLogRequestDto
{
    public function __construct(
        #[Length(max: 2000)]
        public string $message = 'Unknown JavaScript Error',
        #[Length(max: 1000)]
        public string $url = 'Unknown URL',
        #[Number(min: 0, max: 10000000)]
        public int $line = 0,
        #[Number(min: 0, max: 10000000)]
        public int $column = 0,
        #[Length(max: 10000)]
        public string $stack = '',
        #[Length(max: 512)]
        public string $userAgent = '',
    ) {
    }
}
