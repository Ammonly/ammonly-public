<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Newsletter\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for Storefront Newsletter subscription (`POST /shop/newsletter/subscribe`).
 *
 * @package App\Modules\Shop\Newsletter\Application\DTO
 */
final class ShopNewsletterSubscribeDto
{
    #[Required(message: 'Please provide an email address.')]
    #[Email(message: 'Please provide a valid email address.')]
    #[Length(max: 191, greaterThanMaxMessage: 'Email address is too long.')]
    public string $email = '';

    #[Length(max: 64, skipOnEmpty: true, greaterThanMaxMessage: 'First name is too long.')]
    public string $firstName = '';

    #[Length(max: 64, skipOnEmpty: true, greaterThanMaxMessage: 'Last name is too long.')]
    public ?string $lastName = null;

    /** @var list<string> */
    public array $categories = [];

    #[Length(max: 64, skipOnEmpty: true)]
    public string $source = 'shop_footer';

    #[Length(max: 12, skipOnEmpty: true)]
    public string $languageCode = '';

    public string $powPayload = '';
    public string $honeypot = '';

    /**
     * @param array<int, mixed>|string|null $categories
     */
    public function __construct(
        string $email = '',
        string $firstName = '',
        ?string $lastName = null,
        array|string|null $categories = null,
        string $source = 'shop_footer',
        string $powPayload = '',
        string $honeypot = ''
    ) {
        $this->email = strtolower(trim($email));
        $this->firstName = trim($firstName);
        $this->lastName = self::normalizeNullable($lastName);
        $this->categories = self::parseCategories($categories);
        $this->source = self::sanitizeSource($source);
        $this->powPayload = trim($powPayload);
        $this->honeypot = trim($honeypot);
    }

    public function withLanguage(string $languageCode): self
    {
        $this->languageCode = self::sanitizeLanguage($languageCode);

        return $this;
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'email'         => $this->email = is_scalar($value) ? strtolower(trim((string) $value)) : '',
            'first_name', 'firstName' => $this->firstName = is_scalar($value) ? trim((string) $value) : '',
            'last_name', 'lastName'   => $this->lastName = is_scalar($value)
                ? self::normalizeNullable((string) $value)
                : null,
            'categories', 'category', 'category_code' => $this->appendCategories($value),
            'source'        => $this->source = is_scalar($value)
                ? self::sanitizeSource((string) $value)
                : 'shop_footer',
            'language_code', 'languageCode', 'locale' => $this->languageCode = is_scalar($value)
                ? self::sanitizeLanguage((string) $value)
                : '',
            'pow_payload', 'powPayload' => $this->powPayload = is_scalar($value) ? trim((string) $value) : '',
            'website_url', 'honeypot'   => $this->honeypot = is_scalar($value) ? trim((string) $value) : '',
            default         => null,
        };
    }

    /**
     * Returns deduplicated, format-validated category codes even if Yii3 Hydrator populated `$categories` directly.
     *
     * @return list<string>
     */
    public function sanitizedCategories(): array
    {
        return self::parseCategories($this->categories);
    }

    private function appendCategories(mixed $value): void
    {
        $parsed = self::parseCategories($value);
        if ($parsed !== []) {
            $this->categories = array_values(array_unique(array_merge($this->categories, $parsed)));
        }
    }

    /**
     * @return list<string>
     */
    private static function parseCategories(mixed $raw): array
    {
        $items = [];
        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_scalar($raw)) {
            $items = explode(',', (string) $raw);
        }
        $out = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $code = strtolower(trim((string) $item));
            if ($code !== '' && preg_match('/^[a-z0-9_\-]{1,64}$/', $code) === 1 && !in_array($code, $out, true)) {
                $out[] = $code;
            }
        }

        return $out;
    }

    private static function normalizeNullable(?string $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $trimmed = trim($val);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function sanitizeSource(string $raw): string
    {
        $clean = strtolower(trim($raw));

        return preg_match('/^[a-z0-9_\-]{1,64}$/', $clean) === 1 ? $clean : 'shop_footer';
    }

    private static function sanitizeLanguage(string $raw): string
    {
        $clean = strtolower(substr(trim($raw), 0, 2));

        return preg_match('/^[a-z]{2}$/', $clean) === 1 ? $clean : '';
    }
}
