<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\FieldMechanism;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\FieldMechanism\Internal\ExtendedPatternFunctionsCatalog;
use App\Core\Engine\Domain\Contract\DuplicateMatcherInterface;
use App\Core\Engine\Domain\Contract\FieldUiWidgetDefinitionInterface;
use App\Core\Engine\Domain\Contract\PatternFunctionInterface;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Shared\Domain\Validation\IbanValidator;
use App\Shared\Domain\Validation\PhoneNumberParserService;
use App\Shared\Domain\Validation\PolishNationalIdValidator;
use App\Shared\Domain\Validation\TaxIdentifierValidator;

/**
 * Canonical catalog of built-in Axis-1 `<:fn:>` smart regex functions, Axis-2 UI/UX widgets,
 * and Axis-3 single-field duplicate matchers across Ammonly's 55 `UITypes`.
 *
 * @package App\Core\Engine\Application\FieldMechanism
 */
final readonly class BuiltInFieldMechanismsCatalog
{
    private const array TEXT_IDENTIFIER_UITYPES = ['string_input', 'encrypted_string'];
    private const array NUMERIC_UITYPES = [
        'integer_number', 'decimal_number', 'bigint_number', 'currency_amount',
    ];
    private const array TEMPORAL_UITYPES = ['date_picker', 'datetime_picker'];

    /**
     * @return list<PatternFunctionInterface>
     */
    public static function createPatternFunctions(): array
    {
        $txt = self::TEXT_IDENTIFIER_UITYPES;

        return [
            new BuiltInPatternFunction(
                'nip',
                'Polish Tax Identifier (NIP mod-11)',
                $txt,
                '(?:[Pp][Ll]\s*)?(?:\d[\s\-]*){9}\d',
                static fn(string $v): bool => TaxIdentifierValidator::isValidPolishNip($v),
                static fn(string $v): string => TaxIdentifierValidator::normalizePolishNip($v) ?? trim($v),
                ['type' => 'groups', 'groups' => [3, 3, 2, 2], 'sep' => '-', 'stripPrefix' => 'PL'],
            ),
            new BuiltInPatternFunction(
                'tax_id',
                'International / EU Tax Identifier',
                $txt,
                '[A-Za-z0-9][A-Za-z0-9\s\-.\/]{4,31}',
                static fn(string $v, array $ctx, ?string $arg): bool =>
                    TaxIdentifierValidator::isValidInternationalTaxId(
                        $v,
                        self::resolveContextCountry($ctx, $arg)
                    ),
                static fn(string $v, array $ctx, ?string $arg): string => self::normalizeTaxIdStorage(
                    $v,
                    self::resolveContextCountry($ctx, $arg)
                ),
                ['type' => 'uppercase_trim'],
            ),
            new BuiltInPatternFunction(
                'pesel',
                'Polish National Number (PESEL mod-10)',
                $txt,
                '(?:\d[\s\-]*){10}\d',
                static fn(string $v): bool => PolishNationalIdValidator::isValidPesel($v),
                static fn(string $v): string => PolishNationalIdValidator::normalizePesel($v) ?? trim($v),
                ['type' => 'digits', 'maxDigits' => 11],
            ),
            new BuiltInPatternFunction(
                'regon',
                'Polish Statistical Number (REGON 9/14 mod-11)',
                $txt,
                '(?:\d[\s\-]*){8}\d(?:(?:\d[\s\-]*){4}\d)?',
                static fn(string $v): bool => PolishNationalIdValidator::isValidRegon($v),
                static fn(string $v): string => PolishNationalIdValidator::normalizeRegon($v) ?? trim($v),
                ['type' => 'digits', 'maxDigits' => 14],
            ),
            new BuiltInPatternFunction(
                'krs',
                'Polish Court Register Number (KRS 10 digits)',
                $txt,
                '(?:[Kk][Rr][Ss]\s*)?(?:\d[\s\-]*){9}\d',
                static fn(string $v): bool => PolishNationalIdValidator::isValidKrs($v),
                static fn(string $v): string => PolishNationalIdValidator::normalizeKrs($v) ?? trim($v),
                ['type' => 'digits', 'maxDigits' => 10],
            ),
            new BuiltInPatternFunction(
                'id_card',
                'Polish Identity Card (3 letters + 6 digits mod-10)',
                $txt,
                '[A-Za-z]{3}[\s\-]?\d{6}',
                static fn(string $v): bool => PolishNationalIdValidator::isValidPolishIdCard($v),
                static fn(string $v): string => PolishNationalIdValidator::normalizePolishIdCard($v) ?? trim($v),
                ['type' => 'id_card'],
            ),
            new BuiltInPatternFunction(
                'iban',
                'Bank Account IBAN / Domestic NRB (ISO 13616 mod-97)',
                $txt,
                '[A-Za-z0-9][\dA-Za-z\s\-]{13,40}',
                static fn(string $v, array $ctx, ?string $arg): bool => IbanValidator::isValid(
                    $v,
                    self::resolveContextCountry($ctx, $arg)
                ),
                static fn(string $v, array $ctx, ?string $arg): string => IbanValidator::normalize(
                    $v,
                    self::resolveContextCountry($ctx, $arg)
                ),
                ['type' => 'iban_blocks', 'blockSize' => 4],
            ),
            new BuiltInPatternFunction(
                'ean13',
                'GS1 Barcode (EAN-13 mod-10)',
                $txt,
                '(?:\d[\s\-]*){12}\d',
                static fn(string $v): bool => PolishNationalIdValidator::isValidEan13($v),
                static fn(string $v): string => PolishNationalIdValidator::normalizeEan13($v) ?? trim($v),
                ['type' => 'digits', 'maxDigits' => 13],
            ),
            new BuiltInPatternFunction(
                'luhn',
                'Luhn Checksum Number (mod-10)',
                $txt,
                '[\d\s\-]{6,38}',
                static fn(string $v): bool => PolishNationalIdValidator::isValidLuhn($v),
                static fn(string $v): string => PolishNationalIdValidator::normalizeLuhn($v) ?? trim($v),
                ['type' => 'digits', 'maxDigits' => 32],
            ),
            new BuiltInPatternFunction(
                'phone',
                'Phone Number (ITU-T E.164 / Google libphonenumber)',
                ['phone_input', ...$txt],
                '\+?[\d\s\-().]{5,32}',
                static fn(string $v, array $ctx, ?string $arg): bool => PhoneNumberParserService::isValid(
                    $v,
                    PhoneNumberParserService::resolveRegion(self::resolveContextCountry($ctx, $arg), $ctx)
                ),
                static fn(string $v, array $ctx, ?string $arg): string => PhoneNumberParserService::normalizeForStorage(
                    $v,
                    PhoneNumberParserService::resolveRegion(self::resolveContextCountry($ctx, $arg), $ctx)
                ),
                ['type' => 'phone_international'],
            ),
            ...ExtendedPatternFunctionsCatalog::create(
                $txt,
                static fn(array $ctx, ?string $arg): ?string => self::resolveContextCountry($ctx, $arg)
            ),
        ];
    }

    /**
     * @return list<FieldUiWidgetDefinitionInterface>
     */
    public static function createUiWidgets(): array
    {
        return [
            new BuiltInUiWidgetDefinition('default', 'Default UIType Control', ['*']),
            new BuiltInUiWidgetDefinition(
                'framer_datetime_picker',
                'Modern Date & Time Card (Scroll)',
                self::TEMPORAL_UITYPES,
            ),
            new BuiltInUiWidgetDefinition(
                'wheel_drum_picker',
                'Mobile Drum Wheel Picker',
                self::TEMPORAL_UITYPES,
            ),
            new BuiltInUiWidgetDefinition(
                'masked_smart_input',
                'Smart Masked Input & Checksum Badge',
                ['string_input', 'encrypted_string', 'phone_input', 'ip_address'],
            ),
            new BuiltInUiWidgetDefinition(
                'smart_numeric_input',
                'Smart Numeric / Money Input',
                self::NUMERIC_UITYPES,
            ),
            new BuiltInUiWidgetDefinition(
                'inline_calculator_input',
                'Inline Formula Calculator (=100*1.2)',
                ['decimal_number', 'currency_amount'],
            ),
            new BuiltInUiWidgetDefinition(
                'touch_stepper_input',
                'Touch Stepper (- / +)',
                ['integer_number', 'decimal_number', 'bigint_number'],
            ),
            new BuiltInUiWidgetDefinition(
                'segmented_pills',
                'Segmented 1-Tap Choice Pills',
                ['single_select'],
            ),
            new BuiltInUiWidgetDefinition(
                'phone_country_input',
                'Phone Input with Country Dial Pill',
                ['phone_input'],
            ),
            new BuiltInUiWidgetDefinition(
                'autogrow_counter_input',
                'Auto-Grow Textarea with Counter',
                ['text_area'],
            ),
            new BuiltInUiWidgetDefinition(
                'email_typo_guard_input',
                'Email Input with Domain Typo Guard',
                ['email_input'],
            ),
            new BuiltInUiWidgetDefinition(
                'password_entropy_input',
                'Secret Input with Offline Entropy Meter',
                ['password_input', 'encrypted_string'],
            ),
            new BuiltInUiWidgetDefinition(
                'json_tree_code_editor',
                'Interactive JSON Code & Tree Editor',
                ['json_display'],
            ),
            new BuiltInUiWidgetDefinition(
                'image_webp_cropper',
                'Image Upload with Cropper & WebP Optimizer',
                ['avatar_picker', 'multi_image'],
            ),
            new BuiltInUiWidgetDefinition(
                'qrcode_live_svg',
                'Live Vector SVG QR Preview & Download',
                ['qrcode'],
            ),
        ];
    }

    /**
     * @return list<DuplicateMatcherInterface>
     */
    public static function createDuplicateMatchers(): array
    {
        $searchableScalars = [
            'string_input', 'email_input', 'ip_address', 'phone_input', 'url_input',
            'integer_number', 'bigint_number', 'date_picker', 'datetime_picker',
            'single_select', 'country_picker', 'entity_reference', 'autocomplete', 'relation_1m',
        ];

        return [
            new BuiltInDuplicateMatcher(
                'exact_normalized',
                'Exact Match (After Canonical Parse)',
                $searchableScalars,
                static fn(mixed $val): array => self::tokenizeExactNormalized($val),
            ),
            new BuiltInDuplicateMatcher(
                'entity_name_fuzzy',
                'Fuzzy Entity Name (Ignore Legal Form)',
                ['string_input'],
                static fn(mixed $val): array => FuzzyEntityNameTokenizer::tokenize($val),
            ),
            new BuiltInDuplicateMatcher(
                'phone_national_digits',
                'Phone Number (E.164 & National Significant Number)',
                ['phone_input', 'string_input'],
                static fn(mixed $val, FieldMetadata $f, array $ctx): array =>
                    PhoneNumberParserService::extractDuplicateTokens(
                        $val,
                        PhoneNumberParserService::resolveRegion(null, $ctx)
                    ),
            ),
            new BuiltInDuplicateMatcher(
                'email_canonical',
                'Canonical Email (Case-Insensitive)',
                ['email_input', 'string_input'],
                static fn(mixed $val): array => self::tokenizeCanonicalEmail($val),
            ),
            new BuiltInDuplicateMatcher(
                'url_domain_root',
                'Website Root Domain (FQDN)',
                ['url_input', 'string_input', 'multi_domain'],
                static fn(mixed $val): array => self::tokenizeRootDomain($val),
            ),
        ];
    }

    /** @param array<string, mixed> $ctx */
    private static function resolveContextCountry(array $ctx, ?string $argField): ?string
    {
        if ($argField !== null && $argField !== '' && isset($ctx[$argField]) && is_scalar($ctx[$argField])) {
            return trim((string) $ctx[$argField]);
        }
        foreach (['country_code', 'billing_country', 'address_country', 'shipping_country', '_tier_country'] as $key) {
            if (isset($ctx[$key]) && is_scalar($ctx[$key]) && trim((string) $ctx[$key]) !== '') {
                return trim((string) $ctx[$key]);
            }
        }

        return null;
    }

    private static function normalizeTaxIdStorage(string $raw, ?string $country): string
    {
        $nip = TaxIdentifierValidator::normalizePolishNip($raw);
        if (
            $nip !== null
            && (
                str_starts_with(strtoupper(trim($raw)), 'PL')
                || TaxIdentifierValidator::isPolishCountryContext($country)
            )
        ) {
            return $nip;
        }

        return strtoupper((string) preg_replace('/[\s\-]/', '', trim($raw)));
    }

    /** @return list<string> */
    private static function tokenizeExactNormalized(mixed $val): array
    {
        if (!is_scalar($val)) {
            return [];
        }
        $clean = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $val)), 'UTF-8');
        if ($clean === '') {
            return [];
        }
        $alnumCompact = (string) preg_replace('/[\s\-]/u', '', $clean);

        return array_values(array_unique(array_filter([$clean, $alnumCompact])));
    }

    /** @return list<string> */
    private static function tokenizeCanonicalEmail(mixed $val): array
    {
        if (!is_scalar($val)) {
            return [];
        }
        $clean = strtolower(trim((string) $val));

        return ($clean !== '' && str_contains($clean, '@')) ? [$clean] : [];
    }

    /** @return list<string> */
    private static function tokenizeRootDomain(mixed $val): array
    {
        if (!is_scalar($val)) {
            return [];
        }
        $raw = strtolower(trim((string) $val));
        if ($raw === '') {
            return [];
        }
        $withScheme = str_contains($raw, '://') ? $raw : 'https://' . $raw;
        $host = (string) parse_url($withScheme, PHP_URL_HOST);
        $cleanHost = preg_replace('/^www\./', '', trim($host, '.')) ?? '';

        return ($cleanHost !== '' && str_contains($cleanHost, '.')) ? [$cleanHost] : [];
    }
}
