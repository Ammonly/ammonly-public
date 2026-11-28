<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\In;

/**
 * Validated request DTO for `POST /htmx/engine/knowledge_base/{id}/vote`.
 *
 * @package App\Core\Engine\Presentation\Web\Dto
 */
final readonly class KbVoteRequestDto
{
    private const array ALLOWED_HELPFUL_VALUES = [0, 1, '0', '1', true, false];

    public function __construct(
        #[In(
            self::ALLOWED_HELPFUL_VALUES,
            strict: true,
            message: 'Invalid helpful vote value.',
            skipOnEmpty: new WhenNull(),
        )]
        public int|string|bool|null $helpful = null,
    ) {
    }

    /** Resolves whether the vote is positive (`helpful = 1`) or negative (`helpful = 0`). */
    public function isHelpful(): bool
    {
        if ($this->helpful === null) {
            return true;
        }
        if (is_bool($this->helpful)) {
            return $this->helpful;
        }

        return (int) $this->helpful === 1;
    }
}
