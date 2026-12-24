<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Leads\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Leads\Application\DTO\ShopLeadSubmissionDto;
use App\Modules\Shop\Leads\Domain\Repository\ShopLeadSubmissionRepositoryInterface;
use App\Modules\Shop\Newsletter\Application\DTO\ShopNewsletterSubscribeDto;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterService;
use App\Modules\Shop\Shared\Domain\Security\SafeStorefrontUrlSanitizer;

/**
 * Application Service persisting standalone Storefront B2B Lead & Partner Inquiry submissions
 * (`shop_leads`) and enqueuing local outbox events for Panel-managed CRM synchronization.
 *
 * Zero direct knowledge of CRM schemas or cross-tier database connections.
 *
 * @package App\Modules\Shop\Leads\Application\Service
 */
final readonly class ShopLeadSubmissionService
{
    public function __construct(
        private ShopLeadSubmissionRepositoryInterface $repository,
        private ?ShopNewsletterService $newsletterService = null,
    ) {
    }

    /**
     * @return array{accepted: bool, lead_id: int, event_uuid: string, decoy: bool}
     */
    public function submitLead(
        ShopLeadSubmissionDto $dto,
        string $locale,
        string $clientIp,
        string $host = '',
        ?int $customerId = null,
        ?string $userAgent = null,
    ): array {
        if (trim($dto->websiteUrl) !== '') {
            return ['accepted' => true, 'lead_id' => 0, 'event_uuid' => '', 'decoy' => true];
        }

        $cleanCompany = trim($dto->companyName);
        $cleanFullName = trim($dto->fullName);
        $cleanEmail = mb_strtolower(trim($dto->email));
        $cleanPhone = trim($dto->phone);
        $cleanMessage = trim($dto->message);
        $cleanCampaign = trim($dto->campaignPublicName);
        $rawSourceUrl = trim($dto->sourceUrl);
        $safeSourceUrl = ($rawSourceUrl !== '' && str_starts_with($rawSourceUrl, '/'))
            ? SafeStorefrontUrlSanitizer::sanitize($rawSourceUrl, '')
            : '';

        $persisted = $this->repository->insertSubmissionWithOutbox([
            'form_key'             => $dto->normalizedFormKey(),
            'lead_type'            => $dto->normalizedLeadType(),
            'campaign_public_name' => $cleanCampaign !== '' ? $cleanCampaign : null,
            'company_name'         => $cleanCompany,
            'full_name'            => $cleanFullName,
            'email'                => $cleanEmail,
            'phone'                => $cleanPhone,
            'message'              => $cleanMessage !== '' ? $cleanMessage : null,
            'locale'               => $locale !== '' ? $locale : 'en',
            'source_url'           => $safeSourceUrl !== '' ? $safeSourceUrl : null,
            'newsletter_opt_in'    => $dto->isNewsletterOptedIn() ? 1 : 0,
            'privacy_accepted_at'  => gmdate('Y-m-d H:i:s.u'),
            'owner'                => $customerId !== null && $customerId > 0 ? $customerId : 1,
        ]);

        if ($dto->isNewsletterOptedIn() && $cleanCampaign !== '' && $this->newsletterService !== null) {
            [$firstName, $lastName] = self::splitFullName($cleanFullName);
            $nwlDto = (new ShopNewsletterSubscribeDto(
                email: $cleanEmail,
                firstName: $firstName,
                lastName: $lastName,
                categories: [$cleanCampaign],
                source: 'b2b_lead_modal',
            ))->withLanguage($locale);
            $this->newsletterService->requestSubscription(
                $nwlDto,
                $locale,
                $clientIp,
                $host,
                $customerId,
                $userAgent
            );
        }

        return [
            'accepted'   => true,
            'lead_id'    => $persisted['lead_id'],
            'event_uuid' => $persisted['event_uuid'],
            'decoy'      => false,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function splitFullName(string $fullName): array
    {
        $normalized = trim((string) preg_replace('/\s+/', ' ', $fullName));
        if ($normalized === '') {
            return ['', ''];
        }
        $parts = explode(' ', $normalized, 2);

        return [
            mb_substr($parts[0], 0, 64),
            isset($parts[1]) ? mb_substr(trim($parts[1]), 0, 64) : '',
        ];
    }
}
