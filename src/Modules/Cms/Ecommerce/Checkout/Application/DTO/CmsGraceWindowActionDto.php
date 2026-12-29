<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Hydrated DTO for Checkout 2.0 NIP lookup, Order Tracking, and self-service Grace Window actions.
 */
final class CmsGraceWindowActionDto
{
    private const string KEY_ORDER_NUMBER = 'order_number';
    private const string KEY_POSTAL_CODE = 'postal_code';
    private const string KEY_LOCKER_CODE = 'locker_code';
    private const string KEY_PARCEL_LOCKER_CODE = 'parcel_locker_code';
    private const string KEY_VAT_ID = 'vat_id';
    private const string KEY_COMPANY_NAME = 'company_name';
    private const string KEY_PRODUCT_ID = 'product_id';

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
        return match ($name) {
            self::KEY_ORDER_NUMBER       => $this->orderNumber,
            self::KEY_POSTAL_CODE        => $this->postalCode,
            self::KEY_LOCKER_CODE,
            self::KEY_PARCEL_LOCKER_CODE => $this->lockerCode,
            self::KEY_VAT_ID             => $this->vatId,
            self::KEY_COMPANY_NAME       => $this->companyName,
            self::KEY_PRODUCT_ID         => $this->productId,
            default                      => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        $str = is_scalar($value) ? trim((string) $value) : '';
        match ($name) {
            self::KEY_ORDER_NUMBER       => $this->orderNumber = $str,
            self::KEY_POSTAL_CODE        => $this->postalCode = $str,
            self::KEY_LOCKER_CODE,
            self::KEY_PARCEL_LOCKER_CODE => $this->lockerCode = $str,
            self::KEY_VAT_ID             => $this->vatId = $str,
            self::KEY_COMPANY_NAME       => $this->companyName = $str,
            self::KEY_PRODUCT_ID         => $this->productId = is_numeric($value) ? (int) $value : 0,
            default                      => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array(
            $name,
            [
                self::KEY_ORDER_NUMBER,
                self::KEY_POSTAL_CODE,
                self::KEY_LOCKER_CODE,
                self::KEY_PARCEL_LOCKER_CODE,
                self::KEY_VAT_ID,
                self::KEY_COMPANY_NAME,
                self::KEY_PRODUCT_ID,
            ],
            true
        );
    }
}
