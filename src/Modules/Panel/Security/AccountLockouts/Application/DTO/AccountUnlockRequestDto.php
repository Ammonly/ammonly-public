<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for unlocking account via single-use cryptographic token.
 *
 * @package App\Modules\Security\Application\DTO
 */
final class AccountUnlockRequestDto
{
    #[Required(message: 'Unlock token is required.')]
    #[Regex(
        pattern: '/^[a-fA-F0-9]{64}$/',
        message: 'Unlock token must be a 64-character hexadecimal string.'
    )]
    public string $token = '';

    /**
     * AccountUnlockRequestDto constructor.
     *
     * @param string $token Raw unlock token string.
     */
    public function __construct(string $token = '')
    {
        $this->token = trim($token);
    }
}
