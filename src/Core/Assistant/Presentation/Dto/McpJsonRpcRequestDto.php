<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Presentation\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated JSON-RPC 2.0 request DTO for `POST /api/v1/mcp`.
 *
 * @package App\Core\Assistant\Presentation\Dto
 */
final readonly class McpJsonRpcRequestDto
{
    /**
     * @param array<string, mixed>|null $params
     */
    public function __construct(
        #[Required]
        #[In(['2.0'])]
        public string $jsonrpc = '',
        #[Required]
        #[Length(min: 1, max: 120)]
        public string $method = '',
        public string|int|null $id = null,
        public ?array $params = null,
    ) {
    }
}
