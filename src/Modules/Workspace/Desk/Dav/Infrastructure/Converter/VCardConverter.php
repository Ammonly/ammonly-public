<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Infrastructure\Converter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Sabre\VObject\Component\VCard;
use Sabre\VObject\Reader;

/**
 * vCard RFC 6350 Domain Model Converter.
 *
 * Bi-directionally maps CRM contact records to standard vCard 4.0 (.vcf) VCARD components.
 * Delegates property extraction from vCard trees to VCardPropertyExtractor.
 *
 * @package App\Modules\Workspace\Desk\Dav\Infrastructure\Converter
 */
final class VCardConverter
{
    private const string PRODID = '-//Ammonly//Ammonly CRM Groupware 1.0//EN';

    private VCardPropertyExtractor $propertyExtractor;

    /**
     * VCardConverter constructor.
     *
     * @param VCardPropertyExtractor|null $propertyExtractor Optional extractor helper.
     */
    public function __construct(?VCardPropertyExtractor $propertyExtractor = null)
    {
        $this->propertyExtractor = $propertyExtractor ?? new VCardPropertyExtractor();
    }

    /**
     * Converts an Ammonly CRM contact database record into an RFC 6350 vCard string.
     *
     * @param array<string, mixed> $record Contact record database attributes.
     * @return string Serialized VCARD (.vcf) content.
     */
    public function toVcf(array $record): string
    {
        $uid = (string) ($record['c_name'] ?? '');
        if ($uid === '') {
            $uid = sprintf('urn:uuid:%s', bin2hex(random_bytes(16)));
        }

        $vcard = new VCard([
            'VERSION' => '4.0',
            'PRODID' => self::PRODID,
            'UID' => $uid,
        ]);

        $firstName = (string) ($record['first_name'] ?? '');
        $lastName = (string) ($record['last_name'] ?? '');
        $formattedName = $this->resolveFormattedName($record, $firstName, $lastName);

        $vcard->add('FN', $formattedName);
        $vcard->add('N', [$lastName, $firstName, '', '', '']);

        $this->appendEmailsToVCard($vcard, $record);
        $this->appendPhonesToVCard($vcard, $record);
        $this->appendOrganizationAndTitle($vcard, $record);
        $this->appendAddressToVCard($vcard, $record);
        $this->appendMetadataToVCard($vcard, $record);

        return $vcard->serialize();
    }

    /**
     * Converts raw RFC 6350 vCard content into an Ammonly CRM record array.
     *
     * @param string $vcfContent Raw vCard text string.
     * @param string $defaultEtag Optional ETag to assign to the record.
     * @return array<string, mixed> Mapped contact database columns.
     */
    public function toRecord(string $vcfContent, string $defaultEtag = ''): array
    {
        $vcard = Reader::read($vcfContent);
        if (!($vcard instanceof VCard)) {
            return [];
        }

        $uid = (string) ($vcard->UID ?? '');
        $formattedName = (string) ($vcard->FN ?? '');
        [$firstName, $lastName] = $this->propertyExtractor->extractNameParts($vcard);
        [$email, $secondaryEmail] = $this->propertyExtractor->extractEmails($vcard);
        [$phone, $secondaryPhone] = $this->propertyExtractor->extractPhones($vcard);
        $organization = $this->propertyExtractor->extractOrganization($vcard);
        $address = $this->propertyExtractor->extractAddress($vcard);
        [$lat, $lng] = $this->propertyExtractor->extractGeo($vcard);

        $jobTitle = isset($vcard->TITLE) ? trim(strip_tags((string) $vcard->TITLE)) : '';
        $rawWebsite = isset($vcard->URL) ? trim((string) $vcard->URL) : '';
        $website = (bool) preg_match('/^https?:\/\//i', $rawWebsite) ? $rawWebsite : '';
        $birthday = isset($vcard->BDAY) ? (string) $vcard->BDAY : null;
        $description = isset($vcard->NOTE)
            ? \App\Core\Security\Sanitizer\HtmlSanitizerService::sanitize((string) $vcard->NOTE)
            : '';

        return [
            'c_name' => $uid,
            'c_etag' => $defaultEtag,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'formatted_name' => $formattedName,
            'job_title' => $jobTitle,
            'email' => $email,
            'secondary_email' => $secondaryEmail,
            'phone' => $phone,
            'secondary_phone' => $secondaryPhone,
            'website' => $website,
            'c_o' => $organization,
            'birthday' => $birthday,
            'address_street' => $address['street'],
            'address_city' => $address['city'],
            'address_postal_code' => $address['postal_code'],
            'address_country' => $address['country'],
            'address_latitude' => $lat,
            'address_longitude' => $lng,
            'description' => $description,
        ];
    }

    /**
     * Resolves the contact formatted name.
     *
     * @param array<string, mixed> $record Source record.
     * @param string $firstName First name.
     * @param string $lastName Last name.
     * @return string Formatted name string.
     */
    private function resolveFormattedName(array $record, string $firstName, string $lastName): string
    {
        $fn = (string) ($record['formatted_name'] ?? '');
        if ($fn === '') {
            $fn = trim(sprintf('%s %s', $firstName, $lastName));
        }
        if ($fn === '') {
            $fn = (string) ($record['email'] ?? 'Unnamed Contact');
        }
        return $fn;
    }

    /**
     * Appends email addresses to the vCard.
     *
     * @param VCard $vcard Target vCard component.
     * @param array<string, mixed> $record Source contact record.
     */
    private function appendEmailsToVCard(VCard $vcard, array $record): void
    {
        $email = (string) ($record['email'] ?? '');
        if ($email !== '') {
            $vcard->add('EMAIL', $email, ['type' => 'work']);
        }
        $secondaryEmail = (string) ($record['secondary_email'] ?? '');
        if ($secondaryEmail !== '') {
            $vcard->add('EMAIL', $secondaryEmail, ['type' => 'home']);
        }
    }

    /**
     * Appends phone numbers to the vCard.
     *
     * @param VCard $vcard Target vCard component.
     * @param array<string, mixed> $record Source contact record.
     */
    private function appendPhonesToVCard(VCard $vcard, array $record): void
    {
        $phone = (string) ($record['phone'] ?? '');
        if ($phone !== '') {
            $vcard->add('TEL', $phone, ['type' => 'work']);
        }
        $secondaryPhone = (string) ($record['secondary_phone'] ?? '');
        if ($secondaryPhone !== '') {
            $vcard->add('TEL', $secondaryPhone, ['type' => 'home']);
        }
    }

    /**
     * Appends organization, title and website.
     *
     * @param VCard $vcard Target vCard component.
     * @param array<string, mixed> $record Source contact record.
     */
    private function appendOrganizationAndTitle(VCard $vcard, array $record): void
    {
        $organization = (string) ($record['c_o'] ?? '');
        if ($organization !== '') {
            $vcard->add('ORG', [$organization]);
        }
        $jobTitle = (string) ($record['job_title'] ?? '');
        if ($jobTitle !== '') {
            $vcard->add('TITLE', $jobTitle);
        }
        $website = (string) ($record['website'] ?? '');
        if ($website !== '') {
            $vcard->add('URL', $website);
        }
    }

    /**
     * Appends postal address and geo coordinates to vCard.
     *
     * @param VCard $vcard Target vCard component.
     * @param array<string, mixed> $record Source contact record.
     */
    private function appendAddressToVCard(VCard $vcard, array $record): void
    {
        $street = (string) ($record['address_street'] ?? '');
        $building = (string) ($record['address_building_number'] ?? '');
        $apt = (string) ($record['address_apartment_number'] ?? '');
        $city = (string) ($record['address_city'] ?? '');
        $postalCode = (string) ($record['address_postal_code'] ?? '');
        $country = (string) ($record['address_country'] ?? '');

        $fullStreet = trim($street . ($building !== '' ? ' ' . $building : ''));
        if ($fullStreet !== '' || $city !== '' || $postalCode !== '' || $country !== '') {
            $vcard->add('ADR', ['', $apt, $fullStreet, $city, '', $postalCode, $country], ['type' => 'work']);
        }

        $lat = $record['address_latitude'] ?? null;
        $lng = $record['address_longitude'] ?? null;
        if ($lat !== null && $lng !== null && (string) $lat !== '' && (string) $lng !== '') {
            $vcard->add('GEO', sprintf('geo:%s,%s', (string) $lat, (string) $lng));
        }
    }

    /**
     * Appends birthday and description metadata.
     *
     * @param VCard $vcard Target vCard component.
     * @param array<string, mixed> $record Source contact record.
     */
    private function appendMetadataToVCard(VCard $vcard, array $record): void
    {
        $birthday = (string) ($record['birthday'] ?? '');
        if ($birthday !== '') {
            $vcard->add('BDAY', $birthday);
        }
        $description = (string) ($record['description'] ?? '');
        if ($description !== '') {
            $vcard->add('NOTE', $description);
        }
    }
}
