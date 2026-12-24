<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Repository\SqlCrmLeadSyncTargetRepository;
use PDO;

/**
 * CRM Inbox Target Handler for Storefront B2B Lead & Partner Inquiry submissions (`shop_leads`).
 *
 * Executes strictly inside `SyncExecutionContext` on the CRM tier:
 * 1. Deduplicates/creates `Contact` (`contacts`) via `CrmIdentityResolverService`.
 * 2. Deduplicates/creates `Partner` (`partners`, `status = 'lead'`) + `partners_contacts` M:M link
 *    when `lead_type = 'partner'`, or `Company` (`companies`) when `lead_type = 'company'`.
 * 3. Matches active `Campaign` (`campaigns`) by `campaign_public_name` and links `campaigns_contacts`.
 * 4. Delegates `Inquiry` (`inquiries` + initial `inquiry_messages`) persistence to `SqlCrmLeadSyncTargetRepository`.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class ShopLeadSubmissionSyncTargetHandler
{
    private CrmIdentityResolverService $identityResolver;
    private SqlCrmLeadSyncTargetRepository $targetRepository;

    public function __construct(
        PDO $crmPdo,
        ?CrmIdentityResolverService $identityResolver = null,
        ?SqlCrmLeadSyncTargetRepository $targetRepository = null,
    ) {
        $this->identityResolver = $identityResolver ?? new CrmIdentityResolverService($crmPdo);
        $this->targetRepository = $targetRepository ?? new SqlCrmLeadSyncTargetRepository($crmPdo);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{inquiry_id: int, contact_id: ?int, partner_id: ?int, company_id: ?int, campaign_id: ?int}
     */
    public function applyLeadPayload(
        array $payload,
        string $eventUuid = '',
        ?int $existingInquiryId = null,
    ): array {
        $companyName = trim((string) ($payload['company_name'] ?? ''));
        $fullName = trim((string) ($payload['full_name'] ?? ''));
        $email = CrmIdentityResolverService::normalizeEmail((string) ($payload['email'] ?? ''));
        $phone = trim((string) ($payload['phone'] ?? ''));
        $leadType = strtolower(trim((string) ($payload['lead_type'] ?? 'partner'))) === 'company'
            ? 'company'
            : 'partner';
        $campaignPublicName = trim((string) ($payload['campaign_public_name'] ?? ''));
        $locale = strtolower(substr(trim((string) ($payload['locale'] ?? 'en')), 0, 12)) ?: 'en';
        [$firstName, $lastName] = self::splitFullName($fullName);
        $leadCtx = [
            'existing_id'   => $existingInquiryId,
            'event_uuid'    => $eventUuid !== '' ? $eventUuid : trim((string) ($payload['event_uuid'] ?? '')),
            'lead_type'     => $leadType,
            'form_key'      => trim((string) ($payload['form_key'] ?? 'partner_application')),
            'company_name'  => $companyName,
            'full_name'     => $fullName,
            'first_name'    => $firstName,
            'last_name'     => $lastName,
            'email'         => $email,
            'phone'         => $phone,
            'locale'        => $locale,
            'message'       => trim((string) ($payload['message'] ?? '')),
            'source_url'    => trim((string) ($payload['source_url'] ?? '')),
            'campaign_name' => $campaignPublicName,
            'owner_id'      => $this->identityResolver->resolveDefaultOwnerId(),
        ];

        SyncExecutionContext::enter('contacts', 0);
        try {
            [$partnerId, $companyId, $contactId] = $this->resolveOrganizationAndContact($leadCtx);
            $campaignId = $this->targetRepository->resolveAndLinkCampaign($campaignPublicName, $contactId);
            $leadCtx += [
                'contact_id'  => $contactId,
                'company_id'  => $companyId,
                'partner_id'  => $partnerId,
                'campaign_id' => $campaignId,
            ];
            $inquiryId = $this->targetRepository->upsertInquiryAndInitialMessage($leadCtx);
        } finally {
            SyncExecutionContext::leave('contacts', 0);
        }

        return [
            'inquiry_id'  => $inquiryId,
            'contact_id'  => $contactId,
            'partner_id'  => $partnerId,
            'company_id'  => $companyId,
            'campaign_id' => $campaignId,
        ];
    }

    /**
     * @param array<string, mixed> $leadCtx
     * @return array{0: ?int, 1: ?int, 2: ?int}
     */
    private function resolveOrganizationAndContact(array $leadCtx): array
    {
        $companyName = (string) $leadCtx['company_name'];
        $email = (string) $leadCtx['email'];
        $phone = (string) $leadCtx['phone'];
        $nullablePhone = $phone !== '' ? $phone : null;

        if ($leadCtx['lead_type'] === 'company') {
            $companyId = $companyName !== ''
                ? $this->identityResolver->resolveOrCreateCompany(
                    $companyName,
                    '',
                    ['email' => $email, 'phone' => $phone, 'status' => 'lead'],
                    null,
                    false
                )
                : null;
            $contactId = $this->identityResolver->resolveOrCreateContact(
                (string) $leadCtx['first_name'],
                (string) $leadCtx['last_name'],
                $email,
                $nullablePhone,
                $companyId,
                ['company_name' => $companyName]
            );

            return [null, $companyId, $contactId];
        }

        $contactId = $this->identityResolver->resolveOrCreateContact(
            (string) $leadCtx['first_name'],
            (string) $leadCtx['last_name'],
            $email,
            $nullablePhone,
            null,
            ['company_name' => $companyName]
        );
        $partnerId = $companyName !== ''
            ? $this->targetRepository->resolveOrCreatePartnerLead(
                $companyName,
                $email,
                $phone,
                (string) $leadCtx['locale'],
                (int) $leadCtx['owner_id']
            )
            : null;
        if ($partnerId !== null && $contactId !== null) {
            $this->targetRepository->linkPartnerContact($partnerId, $contactId);
        }

        return [$partnerId, null, $contactId];
    }

    /** @return array{0: string, 1: string} */
    private static function splitFullName(string $fullName): array
    {
        $normalized = trim((string) preg_replace('/\s+/', ' ', $fullName));
        if ($normalized === '') {
            return ['Lead', 'Contact'];
        }
        $parts = explode(' ', $normalized, 2);

        return [
            mb_substr($parts[0], 0, 100),
            isset($parts[1]) && trim($parts[1]) !== '' ? mb_substr(trim($parts[1]), 0, 100) : '',
        ];
    }
}
