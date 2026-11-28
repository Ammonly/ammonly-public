<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Newsletter\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for public unauthenticated unsubscribe link request (`POST /shop/newsletter/unsubscribe`).
 *
 * @package App\Modules\Shop\Newsletter\Application\DTO
 */
final class ShopNewsletterUnsubscribeRequestDto
{
    #[Required(message: 'Please provide an email address.')]
    #[Email(message: 'Please provide a valid email address.')]
    #[Length(max: 191, greaterThanMaxMessage: 'Email address is too long.')]
    public string $email = '';

    public string $powPayload = '';
    public string $honeypot = '';

    public function __construct(
        string $email = '',
        string $powPayload = '',
        string $honeypot = ''
    ) {
        $this->email = strtolower(trim($email));
        $this->powPayload = trim($powPayload);
        $this->honeypot = trim($honeypot);
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'email' => $this->email = is_scalar($value) ? strtolower(trim((string) $value)) : '',
            'pow_payload', 'powPayload' => $this->powPayload = is_scalar($value) ? trim((string) $value) : '',
            'website_url', 'honeypot'   => $this->honeypot = is_scalar($value) ? trim((string) $value) : '',
            default => null,
        };
    }
}
