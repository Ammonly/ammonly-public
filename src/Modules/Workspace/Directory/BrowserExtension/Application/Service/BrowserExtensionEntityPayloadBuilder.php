<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Normalizes and bounds multi-entity payloads (`contacts`, `companies`, `opportunities`, `tickets`)
 * imported from the Ammonly Browser Extension across Workspace (`t2_`) and company-isolated tiers.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Application\Service
 */
final readonly class BrowserExtensionEntityPayloadBuilder
{
    public const array SUPPORTED_ENTITIES = ['contacts', 'companies', 'opportunities', 'tickets'];

    private const array CONTACT_STRING_FIELDS = [
        'first_name'               => 100,
        'last_name'                => 100,
        'c_o'                      => 255,
        'job_title'                => 128,
        'email'                    => 128,
        'secondary_email'          => 128,
        'phone'                    => 64,
        'secondary_phone'          => 64,
        'website'                  => 255,
        'address_street'           => 255,
        'address_building_number'  => 32,
        'address_apartment_number' => 32,
        'address_postal_code'      => 32,
        'address_city'             => 128,
        'address_country'          => 64,
        'description'              => 4000,
    ];

    private const array COMPANY_STRING_FIELDS = [
        'address_street'           => 255,
        'address_building_number'  => 32,
        'address_apartment_number' => 32,
        'address_postal_code'      => 32,
        'address_city'             => 128,
        'address_country'          => 64,
        'phone'                    => 64,
        'secondary_phone'          => 64,
        'email'                    => 128,
        'secondary_email'          => 128,
        'website'                  => 255,
        'description'              => 4000,
    ];

    public function resolveTargetEntity(array $rawRow, int $actorTierId): string
    {
        $raw = strtolower(trim((string) ($rawRow['target_entity'] ?? '')));
        $actorTier = AppTier::tryFromTierId($actorTierId);
        if ($actorTier !== null && $actorTier->hasCapability('company_isolation')) {
            return 'tickets';
        }

        return in_array($raw, self::SUPPORTED_ENTITIES, true) ? $raw : 'contacts';
    }

    /**
     * @param array<string, mixed> $rawRow
     * @return array<string, mixed>
     */
    public function buildContactPayload(array $rawRow, ?string $verifiedCompanyRel = null): array
    {
        $payload = $this->copyBoundedStrings($rawRow, self::CONTACT_STRING_FIELDS);
        $payload['first_name'] = $payload['first_name'] ?? 'Contact';
        $payload['last_name'] = $payload['last_name'] ?? '-';
        $payload['formatted_name'] = trim($payload['first_name'] . ' ' . $payload['last_name']);

        $gender = strtolower(trim((string) ($rawRow['gender'] ?? '')));
        if (in_array($gender, ['female', 'male', 'other'], true)) {
            $payload['gender'] = $gender;
        }
        if ($verifiedCompanyRel !== null && $verifiedCompanyRel !== '') {
            $payload['organizations'] = $verifiedCompanyRel;
        }
        $payload['tags'] = $this->normalizeTagsJson((string) ($rawRow['tags'] ?? 'browser-capture'));

        return $payload;
    }

    /**
     * @param array<string, mixed> $rawRow
     * @return array<string, mixed>
     */
    public function buildCompanyPayload(array $rawRow): array
    {
        $payload = $this->copyBoundedStrings($rawRow, self::COMPANY_STRING_FIELDS);
        $companyName = trim((string) ($rawRow['company_name'] ?? $rawRow['c_o'] ?? $rawRow['name'] ?? ''));
        $payload['name'] = mb_substr($companyName !== '' ? $companyName : 'Captured Company', 0, 255);

        $nipInput = (string) ($rawRow['tax_identifier'] ?? $rawRow['detected_nip'] ?? '');
        $rawNip = preg_replace('/\D+/', '', $nipInput) ?? '';
        if ($rawNip !== '') {
            $payload['tax_identifier'] = mb_substr($rawNip, 0, 32);
        }
        $payload['status'] = 'active';
        $payload['tags'] = $this->normalizeTagsJson((string) ($rawRow['tags'] ?? 'browser-capture'));

        return $payload;
    }

    /**
     * @param array<string, mixed> $rawRow
     * @return array<string, mixed>
     */
    public function buildOpportunityPayload(array $rawRow, ?int $verifiedCompanyId = null): array
    {
        $subject = trim((string) (
            $rawRow['opportunity_title'] ?? $rawRow['subject'] ?? $rawRow['c_o'] ?? ''
        ));
        if ($subject === '') {
            $fullName = trim(((string) ($rawRow['first_name'] ?? '')) . ' ' . ((string) ($rawRow['last_name'] ?? '')));
            $subject = $fullName !== '' ? "Lead: {$fullName}" : 'Browser Captured Opportunity';
        }
        $rawCurrency = strtoupper(trim((string) (
            $rawRow['currency'] ?? \App\Core\Settings\Application\Service\DefaultCurrencyResolver::resolve()
        )));
        $payload = [
            'subject'            => mb_substr($subject, 0, 255),
            'opportunity_status' => 'new',
            'tags'               => $this->normalizeTagsJson((string) ($rawRow['tags'] ?? 'browser-capture')),
        ];
        if ($rawCurrency !== '') {
            $payload['currency'] = $rawCurrency;
        }
        if ($verifiedCompanyId !== null && $verifiedCompanyId > 0) {
            $payload['company_id'] = $verifiedCompanyId;
        }
        $rawVal = $rawRow['opportunity_amount'] ?? $rawRow['value'] ?? null;
        if (is_numeric($rawVal) && (float) $rawVal >= 0) {
            $payload['value'] = round((float) $rawVal, 2);
        }
        $desc = $this->composeContextualDescription($rawRow);
        if ($desc !== '') {
            $payload['description'] = $desc;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $rawRow
     * @return array<string, mixed>
     */
    public function buildTicketPayload(array $rawRow, PermissionContext $context): array
    {
        $subject = trim((string) (
            $rawRow['ticket_subject'] ?? $rawRow['subject'] ?? $rawRow['c_o'] ?? ''
        ));
        if ($subject === '') {
            $email = trim((string) ($rawRow['email'] ?? ''));
            $subject = $email !== '' ? "Support request ({$email})" : 'Browser Captured Ticket';
        }
        $priority = strtolower(trim((string) ($rawRow['ticket_priority'] ?? $rawRow['priority'] ?? 'normal')));
        $safePriority = in_array($priority, ['low', 'normal', 'high', 'urgent'], true) ? $priority : 'normal';

        $payload = [
            'subject'       => mb_substr($subject, 0, 255),
            'ticket_status' => 'new',
            'priority'      => $safePriority,
            'channel'       => 'portal',
            'tags'          => $this->normalizeTagsJson((string) ($rawRow['tags'] ?? 'browser-capture')),
        ];
        if ($context->actorCompanyId !== null && $context->actorCompanyId > 0) {
            $payload['company_id'] = $context->actorCompanyId;
        }
        $desc = $this->composeContextualDescription($rawRow);
        $payload['description'] = $desc !== '' ? $desc : $payload['subject'];

        return $payload;
    }

    public function normalizeTagsJson(string $rawTags): string
    {
        $parts = array_values(array_unique(array_filter(
            array_map(static fn(string $t): string => mb_substr(trim($t), 0, 48), explode(',', $rawTags)),
            static fn(string $t): bool => $t !== ''
        )));

        return (string) json_encode(array_slice($parts !== [] ? $parts : ['browser-capture'], 0, 10));
    }

    /**
     * @param array<string, mixed> $rawRow
     * @param array<string, int>   $limits
     * @return array<string, mixed>
     */
    private function copyBoundedStrings(array $rawRow, array $limits): array
    {
        $out = [];
        foreach ($limits as $field => $maxLen) {
            $val = trim((string) ($rawRow[$field] ?? ''));
            if ($val !== '') {
                $out[$field] = mb_substr($val, 0, $maxLen);
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $rawRow
     */
    private function composeContextualDescription(array $rawRow): string
    {
        $lines = [];
        $baseDesc = trim((string) ($rawRow['description'] ?? ''));
        if ($baseDesc !== '') {
            $lines[] = $baseDesc;
        }
        $contactMeta = array_filter([
            trim(((string) ($rawRow['first_name'] ?? '')) . ' ' . ((string) ($rawRow['last_name'] ?? ''))),
            trim((string) ($rawRow['c_o'] ?? '')),
            trim((string) ($rawRow['email'] ?? '')),
            trim((string) ($rawRow['phone'] ?? '')),
            trim((string) ($rawRow['source_url'] ?? '')),
        ], static fn(string $s): bool => $s !== '');
        if ($contactMeta !== []) {
            $lines[] = 'Captured source: ' . implode(' | ', $contactMeta);
        }

        return mb_substr(implode("\n\n", $lines), 0, 4000);
    }
}
