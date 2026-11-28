<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request payload for self-service account unlock link requests (`POST /auth/request-unlock`).
 *
 * @package App\Core\Bootstrap\Dto
 */
final readonly class RequestUnlockRequestDto
{
    private const string MSG_EMPTY_LOGIN = 'Login identifier cannot be empty.';

    public function __construct(
        #[Required(message: self::MSG_EMPTY_LOGIN)]
        #[Length(min: 1, max: 255, lessThanMinMessage: self::MSG_EMPTY_LOGIN)]
        #[Regex(pattern: '/\S/', message: self::MSG_EMPTY_LOGIN)]
        public string $login = '',
    ) {
    }
}
