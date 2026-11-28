<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Virtual Composite Field UiType Transformer.
 *
 * Handles UiType: virtual_composite (1010).
 * Read: normalizes concatenated or composed representation for presentation.
 * Write: produces null / passthrough since virtual composite fields do not persist to physical columns.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class VirtualCompositeTransformer implements UiTypeTransformerInterface
{
    /** Supported UiType machine names. */
    private const array SUPPORTED_TYPES = [
        'virtual_composite',
        'composite_field',
        '1010',
    ];

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED_TYPES, true);
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null) {
            return '';
        }

        if (is_array($rawValue)) {
            return self::formatCompositeRecord($rawValue, $field);
        }

        return (string) $rawValue;
    }

    /**
     * Formats composite field value from a record array.
     *
     * Supports structured address formatting (e.g. "ul. Szkolna 20/13B, 00-254 Kocowo, Polska")
     * when address subfields are present, or standard separator concatenation otherwise.
     *
     * @param array<string, mixed> $record Raw or enriched record data.
     * @param FieldMetadata        $field  Virtual composite field metadata.
     * @return string Formatted display value.
     */
    public static function formatCompositeRecord(array $record, FieldMetadata $field): string
    {
        $compositeKeys = $field->getCompositeFields();
        if ($compositeKeys === []) {
            return '';
        }

        if (self::isAddressComposite($compositeKeys, $field)) {
            return self::formatAddressComposite($record, $compositeKeys);
        }

        $parts = [];
        foreach ($compositeKeys as $key) {
            if (isset($record[$key]) && trim((string) $record[$key]) !== '') {
                $parts[] = trim((string) $record[$key]);
            }
        }
        $separator = (string) ($field->validationRules['separator'] ?? ' ');

        return implode($separator, $parts);
    }

    /**
     * @param array<int, string> $compositeKeys
     */
    private static function isAddressComposite(array $compositeKeys, FieldMetadata $field): bool
    {
        if (($field->validationRules['format'] ?? '') === 'address') {
            return true;
        }

        return in_array('address_building_number', $compositeKeys, true)
            && (
                in_array('address_postal_code', $compositeKeys, true)
                || in_array('address_city', $compositeKeys, true)
            );
    }

    /**
     * @param array<string, mixed> $record
     * @param array<int, string>   $compositeKeys
     */
    private static function formatAddressComposite(array $record, array $compositeKeys): string
    {
        $val = static fn(string $k): string => in_array($k, $compositeKeys, true)
            ? trim((string) ($record[$k] ?? ''))
            : '';

        $street    = $val('address_street');
        $building  = $val('address_building_number');
        $apartment = $val('address_apartment_number');
        $postal    = $val('address_postal_code');
        $city      = $val('address_city');
        $country   = $val('address_country');

        $fallbackNumber = $building !== '' ? $building : $apartment;
        $numberPart = ($building !== '' && $apartment !== '')
            ? ($building . '/' . $apartment)
            : $fallbackNumber;

        $streetSegment = implode(' ', array_filter([$street, $numberPart], static fn(string $v): bool => $v !== ''));
        $citySegment   = implode(' ', array_filter([$postal, $city], static fn(string $v): bool => $v !== ''));

        $segments = array_filter(
            [$streetSegment, $citySegment, $country],
            static fn(string $v): bool => $v !== ''
        );

        return implode(', ', $segments);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        return $inputValue !== null ? (string) $inputValue : null;
    }
}
