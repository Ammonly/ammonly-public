<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Application\Service\StorefrontConfigService;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for customer checkout and order placement.
 *
 * Validated strictly via Yii3 Validator and Hydrator pipeline.
 *
 * @package App\Modules\Shop\Checkout\Application\DTO
 */
#[Callback(method: 'validateShippingCompatibility')]
final readonly class ShopOrderRequestDto
{
    /** @var list<string> */
    public const array DEFAULT_SHIPPABLE_COUNTRIES = StorefrontConfigService::DEFAULT_SHIPPABLE_COUNTRIES;

    public function __construct(
        #[Required(message: 'Customer type selection is required.')]
        #[In(values: ['b2c', 'b2b'], message: 'Customer type must be b2c or b2b.')]
        public string $orderType = 'b2c',

        #[Required(message: 'Email address is required.')]
        #[Email(message: 'Invalid email address format provided.')]
        public string $email = '',

        #[Required(message: 'First name is required.')]
        #[Length(min: 2, max: 64, lessThanMinMessage: 'First name must contain at least 2 characters.')]
        public string $firstName = '',

        #[Required(message: 'Last name is required.')]
        #[Length(min: 2, max: 64, lessThanMinMessage: 'Last name must contain at least 2 characters.')]
        public string $lastName = '',

        #[Required(message: 'Phone number is required.')]
        #[Length(min: 7, max: 32, lessThanMinMessage: 'Phone number is too short.')]
        public string $phone = '',

        #[Length(max: 128, skipOnEmpty: true)]
        public string $street = '',

        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $buildingNumber = null,

        #[Length(max: 10, skipOnEmpty: true)]
        public string $postalCode = '',

        #[Length(max: 64, skipOnEmpty: true)]
        public string $city = '',

        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $vatId = null,

        #[Length(max: 255, skipOnEmpty: true)]
        public ?string $companyName = null,

        #[Regex('/^[a-z0-9_-]{2,32}$/', message: 'Invalid shipping method identifier.')]
        public string $shippingMethod = 'courier',

        #[Regex('/^[a-z0-9_-]{2,32}$/', message: 'Invalid payment method identifier.')]
        public string $paymentMethod = 'transfer',

        #[Length(max: 1000, skipOnEmpty: true)]
        public ?string $customerNote = null,

        #[Required(message: 'Country code is required.')]
        #[Regex('/^[A-Z]{2}$/', message: 'Country code must be a valid uppercase ISO-3166-1 alpha-2 code.')]
        public string $country = '',

        public bool $termsAccepted = false,

        public bool $newsletterOptIn = false,

        public bool $requiresPhysicalShipping = true,

        #[Regex('/^\d{4}-\d{2}-\d{2}$/', skipOnEmpty: true, message: 'Invalid delivery date format.')]
        public ?string $requestedDeliveryDate = null,

        #[In(values: ['complete', 'partial_as_available'])]
        public string $splitShipmentMode = 'complete',

        public bool $useEwallet = false,

        public bool $digitalConsentAccepted = false,
    ) {
    }

    public function validateShippingCompatibility(): Result
    {
        $result = new Result();
        if ($this->requiresPhysicalShipping) {
            if ($this->shippingMethod === 'electronic') {
                $result->addError(
                    'Electronic delivery is only available for virtual service orders.',
                    valuePath: ['shippingMethod']
                );
            }
            if (mb_strlen(trim($this->street)) < 2) {
                $result->addError('Street and number are required.', valuePath: ['street']);
            }
            if (mb_strlen(trim($this->postalCode)) < 4) {
                $result->addError('Invalid postal code.', valuePath: ['postalCode']);
            }
            if (mb_strlen(trim($this->city)) < 2) {
                $result->addError('City is required.', valuePath: ['city']);
            }
        }

        return $result;
    }

    /**
     * Normalizes both snake_case and customer_ / shipping_ form aliases into an explicit whitelist of known keys.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function normalizeRequestData(array $data): array
    {
        $dto = self::fromArray($data);
        $normalized = [
            'orderType'                  => $dto->orderType,
            'order_type'                 => $dto->orderType,
            'email'                      => $dto->email,
            'firstName'                  => $dto->firstName,
            'first_name'                 => $dto->firstName,
            'lastName'                   => $dto->lastName,
            'last_name'                  => $dto->lastName,
            'phone'                      => $dto->phone,
            'street'                     => $dto->street,
            'buildingNumber'             => $dto->buildingNumber,
            'building_number'            => $dto->buildingNumber,
            'postalCode'                 => $dto->postalCode,
            'postal_code'                => $dto->postalCode,
            'city'                       => $dto->city,
            'country'                    => $dto->country,
            'vatId'                      => $dto->vatId,
            'vat_id'                     => $dto->vatId,
            'companyName'                => $dto->companyName,
            'company_name'               => $dto->companyName,
            'shippingMethod'             => $dto->shippingMethod,
            'shipping_method'            => $dto->shippingMethod,
            'paymentMethod'              => $dto->paymentMethod,
            'payment_method'             => $dto->paymentMethod,
            'customerNote'               => $dto->customerNote,
            'customer_note'              => $dto->customerNote,
            'termsAccepted'              => $dto->termsAccepted,
            'terms_accepted'             => $dto->termsAccepted,
            'newsletterOptIn'            => $dto->newsletterOptIn,
            'newsletter_opt_in'          => $dto->newsletterOptIn,
            'requiresPhysicalShipping'   => $dto->requiresPhysicalShipping,
            'requires_physical_shipping' => $dto->requiresPhysicalShipping,
            'requestedDeliveryDate'      => $dto->requestedDeliveryDate,
            'requested_delivery_date'    => $dto->requestedDeliveryDate,
            'splitShipmentMode'          => $dto->splitShipmentMode,
            'split_shipment_mode'        => $dto->splitShipmentMode,
            'useEwallet'                 => $dto->useEwallet,
            'use_ewallet'                => $dto->useEwallet,
            'digitalConsentAccepted'     => $dto->digitalConsentAccepted,
            'digital_consent_accepted'   => $dto->digitalConsentAccepted,
        ];

        return self::appendOptionalWhitelistedCheckoutFields($normalized, $data);
    }

    /**
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function appendOptionalWhitelistedCheckoutFields(array $normalized, array $data): array
    {
        $legacyLockerKey = 'paczkomat' . '_code';
        $data['locker_code'] ??= $data[$legacyLockerKey] ?? null;
        $optionalStrings = [
            'apartment_number', 'locker_code', 'coupon_code', 'cart_hash', 'company_country',
            'company_street', 'company_building_number', 'company_apartment_number', 'company_postal_code',
            'company_city', 'buyer_order_reference', 'appointment_slot_start', 'account_password', 'currency',
        ];
        foreach ($optionalStrings as $key) {
            $val = self::extractNonEmptyOptionalString($data[$key] ?? null, $key === 'account_password');
            if ($val !== null) {
                $normalized[$key] = $val;
            }
        }
        if (isset($normalized['locker_code'])) {
            $normalized['lockerCode'] = $normalized['locker_code'];
        }
        foreach (['jst_flag', 'gv_flag', 'save_address_to_book', 'create_account'] as $boolKey) {
            if (array_key_exists($boolKey, $data)) {
                $normalized[$boolKey] = self::parseBool($data[$boolKey]);
            }
        }

        return $normalized;
    }

    private static function extractNonEmptyOptionalString(mixed $rawVal, bool $preserveSpaces): ?string
    {
        if (!is_scalar($rawVal)) {
            return null;
        }
        $val = $preserveSpaces ? (string) $rawVal : trim((string) $rawVal);

        return $val !== '' ? $val : null;
    }

    /**
     * Alias for fromArray() supporting both form naming conventions.
     *
     * @param array<string, mixed> $data
     */
    public static function fromRequestBody(array $data): self
    {
        return self::fromArray($data);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $firstName = trim((string) ($data['first_name'] ?? $data['customer_first_name'] ?? $data['firstName'] ?? ''));
        $lastName = trim((string) ($data['last_name'] ?? $data['customer_last_name'] ?? $data['lastName'] ?? ''));
        if ($firstName === '' && !empty($data['name'])) {
            $parts = preg_split('/\s+/', trim((string) $data['name']), 2);
            $firstName = $parts[0] ?? '';
            $lastName = $parts[1] ?? ($parts[0] ?? '');
        }

        $fallbackCountry = trim((string) ($data['default_country'] ?? ''));
        $rawCountryInput = trim((string) ($data['country'] ?? $data['shipping_country'] ?? $fallbackCountry));
        $rawCountry = strtoupper($rawCountryInput);
        $postalCode = self::resolveFormattedPostalCode($data, $rawCountry);
        $orderType = self::resolveOrderType($data);

        $rawEmail = (string) ($data['email'] ?? $data['customer_email'] ?? '');
        $rawPhone = (string) ($data['phone'] ?? $data['customer_phone'] ?? '');
        $rawStreet = (string) ($data['street'] ?? $data['shipping_street'] ?? '');
        $rawCity = (string) ($data['city'] ?? $data['shipping_city'] ?? '');
        $rawBuilding = $data['building_number'] ?? $data['shipping_building_number'] ?? $data['buildingNumber'] ?? null;
        $requiresPhys = self::parseBool(
            $data['requires_physical_shipping'] ?? $data['requiresPhysicalShipping'] ?? true
        );
        $defaultShip = $requiresPhys ? 'courier' : 'electronic';
        $rawReqDate = trim((string) ($data['requested_delivery_date'] ?? $data['requestedDeliveryDate'] ?? ''));
        $rawSplit = strtolower(trim((string) ($data['split_shipment_mode'] ?? $data['splitShipmentMode'] ?? '')));
        $splitMode = in_array($rawSplit, ['complete', 'partial_as_available'], true) ? $rawSplit : 'complete';

        return new self(
            orderType: $orderType,
            email: strtolower(trim($rawEmail)),
            firstName: $firstName,
            lastName: $lastName,
            phone: trim($rawPhone),
            street: trim($rawStreet),
            buildingNumber: !empty($rawBuilding) ? trim((string) $rawBuilding) : null,
            postalCode: $postalCode,
            city: trim($rawCity),
            vatId: !empty($data['vat_id']) ? preg_replace('/[^0-9A-Za-z]/', '', (string) $data['vat_id']) : null,
            companyName: !empty($data['company_name']) ? trim((string) $data['company_name']) : null,
            shippingMethod: (string) ($data['shipping_method'] ?? $data['shippingMethod'] ?? $defaultShip),
            paymentMethod: (string) ($data['payment_method'] ?? $data['paymentMethod'] ?? 'transfer'),
            customerNote: !empty($data['customer_note']) ? trim((string) $data['customer_note']) : null,
            country: $rawCountry,
            termsAccepted: self::parseBool($data['terms_accepted'] ?? $data['termsAccepted'] ?? false),
            newsletterOptIn: self::parseBool($data['newsletter_opt_in'] ?? $data['newsletterOptIn'] ?? false),
            requiresPhysicalShipping: $requiresPhys,
            requestedDeliveryDate: $rawReqDate !== '' ? $rawReqDate : null,
            splitShipmentMode: $splitMode,
            useEwallet: self::parseBool($data['use_ewallet'] ?? $data['useEwallet'] ?? false),
            digitalConsentAccepted: self::parseBool(
                $data['digital_consent_accepted'] ?? $data['digitalConsentAccepted'] ?? false
            )
        );
    }

    /** @param array<string, mixed> $data */
    private static function resolveFormattedPostalCode(array $data, string $country): string
    {
        $rawPostal = $data['postal_code'] ?? $data['shipping_postal_code'] ?? $data['postalCode'] ?? '';
        $postalCode = trim((string) $rawPostal);
        $digitsOnly = (string) preg_replace('/\D/', '', $postalCode);
        if ($country === 'PL' && strlen($digitsOnly) === 5 && !str_contains($postalCode, '-')) {
            return substr($digitsOnly, 0, 2) . '-' . substr($digitsOnly, 2, 3);
        }

        return $postalCode;
    }

    /** @param array<string, mixed> $data */
    private static function resolveOrderType(array $data): string
    {
        $rawOrderType = strtolower(trim((string) ($data['order_type'] ?? $data['orderType'] ?? '')));
        if (in_array($rawOrderType, ['b2c', 'b2b'], true)) {
            return $rawOrderType;
        }

        $isB2b = !empty($data['is_b2b']) || !empty($data['vat_id']) || !empty($data['want_invoice']);

        return $isB2b ? 'b2b' : 'b2c';
    }

    private static function parseBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    }
}
