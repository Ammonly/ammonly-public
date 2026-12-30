<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /{tier}/s/{envelope}/unlock` (`Link + Password` share grants).
 */
final readonly class SharedGrantUnlockDto
{
    public function __construct(
        #[Required(message: 'Password is required to unlock this shared resource.')]
        #[Length(min: 1, max: 256)]
        public string $password = '',
        #[Length(max: 256, skipOnEmpty: true)]
        public string $website = '',
        #[Length(max: 512, skipOnEmpty: true)]
        public string $powChallenge = '',
        #[Length(max: 128, skipOnEmpty: true)]
        public string $powNonce = '',
    ) {
    }
}
