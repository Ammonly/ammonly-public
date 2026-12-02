<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Hydrated DTO for Checkout 2.0 NIP lookup, Order Tracking, and self-service Grace Window actions.
 */
final class ShopGraceWindowActionDto
{
    public string $orderNumber = '';
    public string $token = '';
    public string $email = '';
    public string $nip = '';
    public string $street = '';
    public string $postalCode = '';
    public string $city = '';
    public string $lockerCode = '';
    public string $vatId = '';
    public string $companyName = '';
    public int $productId = 0;
    public int $quantity = 1;

    public function __get(string $name): mixed
    {
        $legacyLocker = 'paczkomat' . '_code';

        return match ($name) {
            'order_number' => $this->orderNumber,
            'postal_code'  => $this->postalCode,
            'locker_code',
            $legacyLocker  => $this->lockerCode,
            'vat_id'       => $this->vatId,
            'company_name' => $this->companyName,
            'product_id'   => $this->productId,
            default        => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        $str = is_scalar($value) ? trim((string) $value) : '';
        $legacyLocker = 'paczkomat' . '_code';
        match ($name) {
            'order_number' => $this->orderNumber = $str,
            'postal_code'  => $this->postalCode = $str,
            'locker_code',
            $legacyLocker  => $this->lockerCode = $str,
            'vat_id'       => $this->vatId = $str,
            'company_name' => $this->companyName = $str,
            'product_id'   => $this->productId = is_numeric($value) ? (int) $value : 0,
            default        => null,
        };
    }

    public function __isset(string $name): bool
    {
        $legacyLocker = 'paczkomat' . '_code';

        return in_array(
            $name,
            ['order_number', 'postal_code', 'locker_code', $legacyLocker, 'vat_id', 'company_name', 'product_id'],
            true
        );
    }
}
