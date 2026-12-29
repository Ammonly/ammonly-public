<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Infrastructure\Converter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Sabre\VObject\Component\VCard;
use Sabre\VObject\Property;

/**
 * Extracts and normalizes structured properties from RFC 6350 vCard components.
 *
 * @package App\Modules\Workspace\Desk\Dav\Infrastructure\Converter
 */
final readonly class VCardPropertyExtractor
{
    /**
     * Extracts first and last name from VCard N property.
     *
     * @param VCard $vcard Source vCard.
     * @return array{0: string, 1: string} [firstName, lastName]
     */
    public function extractNameParts(VCard $vcard): array
    {
        if (!isset($vcard->N)) {
            return ['', ''];
        }
        $parts = $vcard->N->getParts();
        return [
            (string) ($parts[1] ?? ''),
            (string) ($parts[0] ?? ''),
        ];
    }

    /**
     * Extracts phone numbers with smart type resolution (WORK, CELL, HOME).
     *
     * @param VCard $vcard Source vCard.
     * @return array{0: string, 1: string} [workPhone, secondaryPhone]
     */
    public function extractPhones(VCard $vcard): array
    {
        $workProp = $vcard->getByTypes('TEL', ['WORK']);
        $cellProp = $vcard->getByTypes('TEL', ['CELL']);
        $homeProp = $vcard->getByTypes('TEL', ['HOME']);

        $primary = $this->propertyToString($workProp);
        $secondary = $cellProp !== null ? $this->propertyToString($cellProp) : $this->propertyToString($homeProp);

        if ($primary === '' && $secondary === '') {
            return $this->extractPrimaryAndSecondary($vcard, 'TEL');
        }
        if ($primary === '') {
            $primary = $secondary;
            $secondary = '';
        }

        return [$primary, $secondary];
    }

    /**
     * Extracts email addresses with smart type resolution (WORK, HOME).
     *
     * @param VCard $vcard Source vCard.
     * @return array{0: string, 1: string} [workEmail, secondaryEmail]
     */
    public function extractEmails(VCard $vcard): array
    {
        $workProp = $vcard->getByTypes('EMAIL', ['WORK']);
        $homeProp = $vcard->getByTypes('EMAIL', ['HOME']);

        $primary = $this->propertyToString($workProp);
        $secondary = $this->propertyToString($homeProp);

        if ($primary === '' && $secondary === '') {
            return $this->extractPrimaryAndSecondary($vcard, 'EMAIL');
        }
        if ($primary === '') {
            $primary = $secondary;
            $secondary = '';
        }

        return [$primary, $secondary];
    }

    /**
     * Converts a VObject property or node into a clean string value.
     *
     * @param mixed $property Property node.
     * @return string Extracted string.
     */
    public function propertyToString(mixed $property): string
    {
        if ($property instanceof Property) {
            $val = $property->getValue();
            if (is_string($val)) {
                return $val;
            }
            return is_scalar($val) ? (string) $val : '';
        }
        return '';
    }

    /**
     * Extracts postal address components from VCard ADR property.
     *
     * @param VCard $vcard Source vCard.
     * @return array{street: string, city: string, postal_code: string, country: string}
     */
    public function extractAddress(VCard $vcard): array
    {
        /** @var Property|null $adr */
        $adr = $vcard->getByTypes('ADR', ['WORK']) ?? ($vcard->ADR ?? null);
        if ($adr === null) {
            return ['street' => '', 'city' => '', 'postal_code' => '', 'country' => ''];
        }

        $parts = $adr->getParts();
        return [
            'street'      => (string) ($parts[2] ?? ''),
            'city'        => (string) ($parts[3] ?? ''),
            'postal_code' => (string) ($parts[5] ?? ''),
            'country'     => (string) ($parts[6] ?? ''),
        ];
    }

    /**
     * Extracts latitude and longitude from VCard GEO property.
     *
     * @param VCard $vcard Source vCard.
     * @return array{0: ?string, 1: ?string} [latitude, longitude]
     */
    public function extractGeo(VCard $vcard): array
    {
        if (!isset($vcard->GEO)) {
            return [null, null];
        }
        $geoStr = (string) $vcard->GEO;
        if (str_starts_with($geoStr, 'geo:')) {
            $geoStr = substr($geoStr, 4);
        }
        $coords = explode(',', $geoStr);
        if (count($coords) === 2 && is_numeric(trim($coords[0])) && is_numeric(trim($coords[1]))) {
            return [trim($coords[0]), trim($coords[1])];
        }
        return [null, null];
    }

    /**
     * Extracts up to two string values from repeated VCard properties (e.g. EMAIL, TEL).
     *
     * @param VCard $vcard Source vCard.
     * @param string $property Property name.
     * @return array{0: string, 1: string} [primary, secondary]
     */
    public function extractPrimaryAndSecondary(VCard $vcard, string $property): array
    {
        if (!isset($vcard->{$property})) {
            return ['', ''];
        }

        $first = '';
        $second = '';
        foreach ($vcard->{$property} as $item) {
            $val = (string) $item;
            if ($first === '') {
                $first = $val;
            } elseif ($second === '') {
                $second = $val;
            }
        }

        return [$first, $second];
    }

    /**
     * Extracts organization name from VCard ORG property.
     */
    public function extractOrganization(VCard $vcard): string
    {
        if (!isset($vcard->ORG)) {
            return '';
        }
        $parts = $vcard->ORG->getParts();
        return (string) ($parts[0] ?? '');
    }
}
