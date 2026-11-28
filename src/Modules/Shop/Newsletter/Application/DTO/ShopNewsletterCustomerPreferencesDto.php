<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Newsletter\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Validated DTO for authenticated Customer newsletter preference updates (`POST /shop/account/privacy/newsletter`).
 *
 * @package App\Modules\Shop\Newsletter\Application\DTO
 */
final class ShopNewsletterCustomerPreferencesDto
{
    /** @var list<string> */
    public array $categories = [];

    public bool $unsubscribeAll = false;

    /**
     * @param array<int, mixed>|null $categories
     */
    public function __construct(
        ?array $categories = null,
        mixed $unsubscribeAll = false
    ) {
        $this->categories = self::parseCategories($categories ?? []);
        $this->unsubscribeAll = self::parseBool($unsubscribeAll);
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'categories' => $this->categories = self::parseCategories($value),
            'unsubscribe_all', 'unsubscribeAll' => $this->unsubscribeAll = self::parseBool($value),
            default      => null,
        };
    }

    /**
     * @return list<string>
     */
    private static function parseCategories(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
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

    private static function parseBool(mixed $value): bool
    {
        if (is_bool($value) || is_int($value)) {
            return $value === true || $value === 1;
        }

        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}
