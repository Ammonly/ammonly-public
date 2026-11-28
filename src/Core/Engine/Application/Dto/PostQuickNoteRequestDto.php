<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/engine/{module}/{id}/quick-note`.
 *
 * Enforces safe relative-path validation (rejecting protocol-relative `//`, `/\`, and schemes)
 * and strict length caps on `targetUrl`.
 *
 * @package App\Core\Engine\Application\Dto
 */
final readonly class PostQuickNoteRequestDto
{
    public const string SAFE_RELATIVE_URL_PATTERN = '#^/(?![/\\\\])[^\x00-\x1f\x7f]*$#D';

    public function __construct(
        #[Trim]
        #[Required]
        #[Length(min: 1, max: 4000)]
        public string $content = '',
        #[Data('target_url')]
        #[Length(max: 2048, skipOnEmpty: true)]
        #[Regex(
            pattern: self::SAFE_RELATIVE_URL_PATTERN,
            message: 'Target URL must be a safe relative path starting with "/".',
            skipOnEmpty: true
        )]
        public ?string $targetUrl = null,
        #[Data('is_pinned')]
        public bool $isPinned = false,
    ) {
    }
}
