<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Core\Sync\Vault\Domain\Model\OnDemandLeaseContext;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterCustomerPreferencesDto;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterSubscribeDto;
use App\Modules\Cms\Start\Forms\Domain\Repository\CmsNewsletterRepositoryInterface;
use App\Modules\Cms\Start\Forms\Domain\Service\CampaignPublicNameListParser;
use Yiisoft\Session\SessionInterface;

/**
 * Per-user `owner` BOLA-isolated Customer Newsletter preference service for `/cms/account/privacy`
 * and customer profile email-change transitions.
 *
 * Strictly operates only on the server-authenticated `CmsCustomer` (`$customer->id` & `$customer->email`).
 *
 * @package App\Modules\Cms\Start\Forms\Application\Service
 */
final readonly class CmsNewsletterCustomerPreferenceService
{
    private const string TS_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(
        private CmsNewsletterRepositoryInterface $repository,
        private CmsNewsletterService $newsletterService,
        ?CmsNewsletterTokenService $tokenService = null,
        private ?CmsSyncOutboxService $outboxService = null,
        private ?OnDemandVaultReadService $vaultReadService = null,
        private ?SessionInterface $session = null,
    ) {
        unset($tokenService);
    }

    /**
     * Builds the authenticated customer's newsletter campaign snapshot for `/cms/account/privacy`.
     *
     * @return array{
     *     status: string, active_categories: list<string>, pending_categories: list<string>,
     *     confirmed_at: string|null, unsubscribed_at: string|null,
     *     available_categories: list<array{
     *         code: string, label: string, icon_class: string, is_active: bool, is_pending: bool
     *     }>
     * }
     */
    public function buildCustomerSnapshot(
        string $customerEmail,
        string $locale = 'en',
        ?int $customerUserId = null,
    ): array {
        $cleanEmail = strtolower(trim($customerEmail));
        $latestEvents = $cleanEmail !== ''
            ? $this->loadLeaseScopedLatestEvents($cleanEmail, $customerUserId)
            : [];
        [$active, $pending, $confirmedAt, $unsubscribedAt] = $this->classifyCustomerEvents($latestEvents);

        $status = 'unsubscribed';
        if ($active !== []) {
            $status = 'confirmed';
        } elseif ($pending !== []) {
            $status = 'subscribed';
        }

        return [
            'status'               => $status,
            'active_categories'    => $active,
            'pending_categories'   => $pending,
            'confirmed_at'         => $confirmedAt,
            'unsubscribed_at'      => $active === [] ? $unsubscribedAt : null,
            'available_categories' => $this->buildAvailableCategoryRows($locale, $active, $pending),
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $latestEvents
     * @return array{0: list<string>, 1: list<string>, 2: ?string, 3: ?string}
     */
    private function classifyCustomerEvents(array $latestEvents): array
    {
        $active = [];
        $pending = [];
        $confirmedAt = null;
        $unsubscribedAt = null;
        foreach ($latestEvents as $campaignName => $ev) {
            $st = (string) ($ev['newsletter_status'] ?? '');
            $occ = isset($ev['occurred_at']) ? (string) $ev['occurred_at'] : null;
            if ($st === 'confirmed') {
                $active[] = $campaignName;
                $confirmedAt = self::pickLaterTimestamp($confirmedAt, $occ);
            } elseif ($st === 'subscribed') {
                $pending[] = $campaignName;
            } elseif ($st === 'unsubscribed') {
                $unsubscribedAt = self::pickLaterTimestamp($unsubscribedAt, $occ);
            }
        }

        return [$active, $pending, $confirmedAt, $unsubscribedAt];
    }

    private static function pickLaterTimestamp(?string $current, ?string $candidate): ?string
    {
        if ($candidate === null) {
            return $current;
        }

        return ($current === null || $candidate > $current) ? $candidate : $current;
    }

    /**
     * @param list<string> $active
     * @param list<string> $pending
     * @return list<array{code: string, label: string, icon_class: string, is_active: bool, is_pending: bool}>
     */
    private function buildAvailableCategoryRows(string $locale, array $active, array $pending): array
    {
        $activeLower = array_map(static fn(string $s): string => mb_strtolower($s, 'UTF-8'), $active);
        $pendingLower = array_map(static fn(string $s): string => mb_strtolower($s, 'UTF-8'), $pending);
        $available = [];
        foreach ($this->newsletterService->getAvailableCategories($locale) as $cat) {
            $code = $cat['code'];
            $lower = mb_strtolower($code, 'UTF-8');
            $isActive = in_array($lower, $activeLower, true);
            $available[] = [
                'code'       => $code,
                'label'      => $cat['label'],
                'icon_class' => $cat['icon_class'],
                'is_active'  => $isActive,
                'is_pending' => !$isActive && in_array($lower, $pendingLower, true),
            ];
        }

        return $available;
    }

    /**
     * Applies campaign preference changes for the authenticated `CmsCustomer`:
     * - Unchecking campaigns or opting out appends immediate `unsubscribed` events owned by `$customer->id`.
     * - Checking newly added campaigns initiates a 24h Double Opt-In verification for those new campaigns.
     *
     * @return array{status: string, doi_sent: bool, active_categories: list<string>, pending_categories: list<string>}
     */
    public function updatePreferences(
        CmsCustomer $customer,
        CmsNewsletterCustomerPreferencesDto $dto,
        string $locale = 'en',
        ?string $clientIp = null,
        ?string $requestHost = null,
    ): array {
        $email = strtolower(trim($customer->email));
        if ($customer->id > 1) {
            $this->repository->claimUnlinkedEventsForUser($email, $customer->id);
        }

        $latestEvents = $this->repository->findLatestEffectiveEventsByEmail($email, $customer->id);
        [$currentConfirmed, $currentSubscribed] = $this->classifyCustomerEvents($latestEvents);
        $currentEngaged = array_values(array_unique(array_merge($currentConfirmed, $currentSubscribed)));
        $selected = $this->resolveSelectedCustomerCampaigns($dto, $locale);

        $this->processCustomerUnsubscriptions($customer, $dto, $email, $currentEngaged, $selected, $clientIp);
        $doiSent = $this->dispatchNewCustomerDoiIfNeeded(
            $customer, $dto, $selected, $currentConfirmed, $locale, ['ip' => $clientIp, 'host' => $requestHost]
        );

        $updatedSnap = $this->buildCustomerSnapshot($email, $locale, $customer->id);

        return [
            'status'             => $updatedSnap['status'],
            'doi_sent'           => $doiSent,
            'active_categories'  => $updatedSnap['active_categories'],
            'pending_categories' => $updatedSnap['pending_categories'],
        ];
    }

    /** @return list<string> */
    private function resolveSelectedCustomerCampaigns(
        CmsNewsletterCustomerPreferencesDto $dto,
        string $locale,
    ): array {
        if ($dto->unsubscribeAll) {
            return [];
        }
        $availableCodes = array_column($this->newsletterService->getAvailableCategories($locale), 'code');
        $selected = CampaignPublicNameListParser::intersectAllowed($dto->sanitizedCampaigns(), $availableCodes);
        if ($dto->quickSubscribeDefault && $selected === []) {
            return [$this->resolveDefaultCampaignName($locale)];
        }

        return $selected;
    }

    /**
     * @param list<string> $currentEngaged
     * @param list<string> $selected
     */
    private function processCustomerUnsubscriptions(
        CmsCustomer $customer,
        CmsNewsletterCustomerPreferencesDto $dto,
        string $email,
        array $currentEngaged,
        array $selected,
        ?string $clientIp,
    ): void {
        $keptEngaged = CampaignPublicNameListParser::intersectAllowed($selected, $currentEngaged);
        $removed = $this->excludeCaseInsensitive($currentEngaged, $keptEngaged);
        if ($removed === [] && (!$dto->unsubscribeAll || $currentEngaged === [])) {
            return;
        }
        $toUnsub = $dto->unsubscribeAll ? $currentEngaged : $removed;
        $this->appendCustomerUnsubscribeEvents($customer, $email, $toUnsub, 'account_privacy', $clientIp);
        if ($dto->unsubscribeAll) {
            $this->repository->revokeActiveTokensByEmail(
                $email, CmsNewsletterService::PURPOSE_DOI, gmdate(self::TS_FORMAT)
            );
        }
    }

    /**
     * @param list<string>                       $selected
     * @param list<string>                       $currentConfirmed
     * @param array{ip: ?string, host: ?string}  $httpMeta
     */
    private function dispatchNewCustomerDoiIfNeeded(
        CmsCustomer $customer,
        CmsNewsletterCustomerPreferencesDto $dto,
        array $selected,
        array $currentConfirmed,
        string $locale,
        array $httpMeta,
    ): bool {
        $newlyRequested = $this->excludeCaseInsensitive($selected, $currentConfirmed);
        if ($newlyRequested === [] || $dto->unsubscribeAll) {
            return false;
        }
        $subDto = new CmsNewsletterSubscribeDto(
            email: strtolower(trim($customer->email)),
            firstName: $customer->firstName ?? '',
            lastName: $customer->lastName,
            categories: $newlyRequested,
            source: 'account_privacy'
        );
        $this->newsletterService->requestSubscription(
            $subDto, $locale, $httpMeta['ip'], $httpMeta['host'], $customer->id
        );

        return true;
    }

    /**
     * Safely transitions newsletter opt-in when a customer changes their account email address:
     * appends `unsubscribed` events on the old address and sends a fresh 24h Double Opt-In to the new email.
     */
    public function handleCustomerEmailChanged(
        string $oldEmail,
        CmsCustomer $updatedCustomer,
        string $locale = 'en',
        ?string $clientIp = null,
        ?string $requestHost = null,
    ): void {
        $cleanOld = strtolower(trim($oldEmail));
        $cleanNew = strtolower(trim($updatedCustomer->email));
        if ($cleanOld === '' || $cleanNew === '' || $cleanOld === $cleanNew) {
            return;
        }

        $oldEvents = $this->repository->findLatestEffectiveEventsByEmail($cleanOld, $updatedCustomer->id);
        $previousActive = [];
        foreach ($oldEvents as $cmp => $ev) {
            if (in_array((string) ($ev['newsletter_status'] ?? ''), ['confirmed', 'subscribed'], true)) {
                $previousActive[] = $cmp;
            }
        }
        if ($previousActive === []) {
            return;
        }

        $this->appendCustomerUnsubscribeEvents(
            $updatedCustomer,
            $cleanOld,
            $previousActive,
            'account_email_changed',
            $clientIp
        );
        $this->repository->revokeActiveTokensByEmail(
            $cleanOld,
            CmsNewsletterService::PURPOSE_DOI,
            gmdate(self::TS_FORMAT)
        );

        $subDto = new CmsNewsletterSubscribeDto(
            email: $cleanNew,
            firstName: $updatedCustomer->firstName ?? '',
            lastName: $updatedCustomer->lastName,
            categories: $previousActive,
            source: 'account_email_changed'
        );
        $this->newsletterService->requestSubscription(
            $subDto, $locale, $clientIp, $requestHost, $updatedCustomer->id
        );
    }

    /** @param list<string> $campaignsToRemove */
    private function appendCustomerUnsubscribeEvents(
        CmsCustomer $customer, string $email, array $campaignsToRemove, string $source, ?string $clientIp,
    ): void {
        $now = gmdate(self::TS_FORMAT);
        $ownerId = $customer->id > 0 ? $customer->id : 1;
        foreach ($campaignsToRemove as $campaignName) {
            $eventId = $this->repository->appendEvent([
                'campaign_public_name' => $campaignName, 'email' => $email,
                'first_name' => $customer->firstName ?? '', 'last_name' => $customer->lastName,
                'newsletter_status' => 'unsubscribed', 'requested_action' => 'unsubscribe',
                'occurred_at' => $now, 'ip_address' => $clientIp, 'source' => $source,
                'consent_version' => CmsNewsletterService::CONSENT_VERSION,
                'created_by' => $ownerId, 'owner' => $ownerId,
            ]);
            $this->outboxService?->enqueueImmediateSync('cms_newsletter', $eventId, 'create');
        }
    }

    /**
     * @param list<string> $candidates
     * @param list<string> $excluded
     * @return list<string>
     */
    private function excludeCaseInsensitive(array $candidates, array $excluded): array
    {
        $excludedLower = [];
        foreach ($excluded as $item) {
            $excludedLower[mb_strtolower($item, 'UTF-8')] = true;
        }

        $out = [];
        foreach ($candidates as $cand) {
            if (!isset($excludedLower[mb_strtolower($cand, 'UTF-8')])) {
                $out[] = $cand;
            }
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function loadLeaseScopedLatestEvents(string $cleanEmail, ?int $customerUserId): array
    {
        $events = $this->repository->findLatestEffectiveEventsByEmail($cleanEmail, $customerUserId);
        if ($this->vaultReadService === null || !$this->vaultReadService->isOnDemandActive(CmsTierContext::tier())) {
            return $events;
        }
        $cmsTier = CmsTierContext::tier();
        $state = $this->vaultReadService->inspectSessionHydration($cmsTier, $this->session, $customerUserId);
        if (!$state['allowed'] || !$state['lease'] instanceof OnDemandLeaseContext) {
            return [];
        }
        $allowedIds = array_flip(array_map(
            static fn(array $r): int => (int) ($r['id'] ?? 0),
            $this->vaultReadService->filterLeasedRecords($state['lease'], 'newsletter', array_values($events))
        ));

        return array_filter($events, static fn(array $ev): bool => isset($allowedIds[(int) ($ev['id'] ?? 0)]));
    }

    private function resolveDefaultCampaignName(string $locale): string
    {
        $available = $this->newsletterService->getAvailableCategories($locale);
        foreach ($available as $item) {
            if (!empty($item['is_default'])) {
                return $item['code'];
            }
        }

        return $available[0]['code'] ?? 'Store News';
    }
}
