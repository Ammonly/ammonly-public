<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Newsletter\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Domain\Service\NewsletterCategoryMergeEngine;
use App\Modules\Shop\Customer\Domain\Model\ShopCustomer;
use App\Modules\Shop\Newsletter\Application\DTO\ShopNewsletterCustomerPreferencesDto;
use App\Modules\Shop\Newsletter\Application\DTO\ShopNewsletterSubscribeDto;
use App\Modules\Shop\Newsletter\Domain\Repository\ShopNewsletterRepositoryInterface;

/**
 * BOLA-isolated Customer Newsletter preference service for `/shop/account/privacy`
 * and customer profile email-change transitions.
 *
 * Strictly operates only on the server-authenticated `ShopCustomer::$email`.
 *
 * @package App\Modules\Shop\Newsletter\Application\Service
 */
final readonly class ShopNewsletterCustomerPreferenceService
{
    public function __construct(
        private ShopNewsletterRepositoryInterface $repository,
        private ShopNewsletterService $newsletterService,
        private ShopNewsletterTokenService $tokenService,
        private NewsletterCategoryMergeEngine $mergeEngine = new NewsletterCategoryMergeEngine(),
        private ?ShopSyncOutboxService $outboxService = null
    ) {
    }

    /**
     * Builds the authenticated customer's newsletter category snapshot for `/shop/account/privacy`.
     *
     * @return array{
     *     status: string,
     *     active_categories: list<string>,
     *     pending_categories: list<string>,
     *     confirmed_at: string|null,
     *     unsubscribed_at: string|null,
     *     available_categories: list<array{
     *         code: string,
     *         label: string,
     *         icon_class: string,
     *         is_active: bool,
     *         is_pending: bool
     *     }>
     * }
     */
    public function buildCustomerSnapshot(string $customerEmail, string $locale = 'en'): array
    {
        $cleanEmail = strtolower(trim($customerEmail));
        $row = $cleanEmail !== '' ? $this->repository->findByEmail($cleanEmail) : null;
        $active = $row !== null ? $this->decodeList($row['categories'] ?? '[]') : [];
        $pending = $row !== null ? $this->decodeList($row['pending_categories'] ?? '[]') : [];
        $status = $row !== null
            ? (string) ($row['status'] ?? NewsletterCategoryMergeEngine::STATUS_UNSUBSCRIBED)
            : NewsletterCategoryMergeEngine::STATUS_UNSUBSCRIBED;

        $available = [];
        foreach ($this->newsletterService->getAvailableCategories($locale) as $cat) {
            $code = $cat['code'];
            $available[] = [
                'code'       => $code,
                'label'      => $cat['label'],
                'icon_class' => $cat['icon_class'],
                'is_active'  => in_array($code, $active, true),
                'is_pending' => in_array($code, $pending, true) && !in_array($code, $active, true),
            ];
        }

        return [
            'status'               => $status,
            'active_categories'    => $active,
            'pending_categories'   => $pending,
            'confirmed_at'         => isset($row['confirmed_at']) ? (string) $row['confirmed_at'] : null,
            'unsubscribed_at'      => isset($row['unsubscribed_at']) ? (string) $row['unsubscribed_at'] : null,
            'available_categories' => $available,
        ];
    }

    /**
     * Applies category preference changes for the authenticated `ShopCustomer`:
     * - Unchecking categories or opting out takes effect immediately.
     * - Checking newly added categories initiates a 24h Double Opt-In verification for those new categories.
     *
     * @return array{status: string, doi_sent: bool, active_categories: list<string>, pending_categories: list<string>}
     */
    public function updatePreferences(
        ShopCustomer $customer,
        ShopNewsletterCustomerPreferencesDto $dto,
        string $locale = 'en',
        ?string $clientIp = null,
        ?string $requestHost = null
    ): array {
        $email = strtolower(trim($customer->email));
        $existing = $this->repository->findByEmail($email);
        $currentActive = $existing !== null ? $this->decodeList($existing['categories'] ?? '[]') : [];
        $selected = $dto->unsubscribeAll ? [] : $dto->categories;
        if ($dto->quickSubscribeDefault && !$dto->unsubscribeAll && $selected === []) {
            $selected = [$this->resolveDefaultCategoryCode($locale)];
        }

        $keptActive = array_values(array_intersect($currentActive, $selected));
        $newlyRequested = array_values(array_diff($selected, $currentActive));

        if ($existing !== null && ($dto->unsubscribeAll || count($keptActive) !== count($currentActive))) {
            $this->applyImmediateRemoval($existing, $keptActive, $dto->unsubscribeAll, 'account_privacy', $clientIp);
        }

        $doiSent = false;
        if ($newlyRequested !== [] && !$dto->unsubscribeAll) {
            $subDto = new ShopNewsletterSubscribeDto(
                email: $email,
                firstName: $customer->firstName ?? '',
                lastName: $customer->lastName,
                categories: $newlyRequested,
                source: 'account_privacy'
            );
            $this->newsletterService->requestSubscription($subDto, $locale, $clientIp, $requestHost);
            if ($existing !== null) {
                $validCodes = array_column($this->newsletterService->getAvailableCategories($locale), 'code');
                $mergedPending = array_values(array_unique(array_merge(
                    $this->decodeList($existing['pending_categories'] ?? '[]'),
                    array_values(array_intersect($newlyRequested, $validCodes))
                )));
                $this->repository->updateSubscription((int) $existing['id'], ['pending_categories' => $mergedPending]);
            }
            $doiSent = true;
        }

        $updatedSnap = $this->buildCustomerSnapshot($email, $locale);

        return [
            'status'             => $updatedSnap['status'],
            'doi_sent'           => $doiSent,
            'active_categories'  => $updatedSnap['active_categories'],
            'pending_categories' => $updatedSnap['pending_categories'],
        ];
    }

    /**
     * Safely transitions newsletter opt-in when a customer changes their account email address:
     * unsubscribes the old address and sends a fresh 24h Double Opt-In verification to the new email.
     */
    public function handleCustomerEmailChanged(
        string $oldEmail,
        ShopCustomer $updatedCustomer,
        string $locale = 'en',
        ?string $clientIp = null,
        ?string $requestHost = null
    ): void {
        $cleanOld = strtolower(trim($oldEmail));
        $cleanNew = strtolower(trim($updatedCustomer->email));
        if ($cleanOld === '' || $cleanNew === '' || $cleanOld === $cleanNew) {
            return;
        }

        $oldRow = $this->repository->findByEmail($cleanOld);
        $previousActive = $oldRow !== null ? $this->decodeList($oldRow['categories'] ?? '[]') : [];
        if ($oldRow === null || $previousActive === []) {
            return;
        }

        $this->applyImmediateRemoval($oldRow, [], true, 'account_email_changed', $clientIp);

        $subDto = new ShopNewsletterSubscribeDto(
            email: $cleanNew,
            firstName: $updatedCustomer->firstName ?? '',
            lastName: $updatedCustomer->lastName,
            categories: $previousActive,
            source: 'account_email_changed'
        );
        $this->newsletterService->requestSubscription($subDto, $locale, $clientIp, $requestHost);
    }

    /**
     * @param array<string, mixed> $existing
     * @param list<string>         $keptActive
     */
    private function applyImmediateRemoval(
        array $existing,
        array $keptActive,
        bool $clearPending,
        string $source,
        ?string $clientIp
    ): void {
        $subId = (int) $existing['id'];
        $now = gmdate('Y-m-d H:i:s.u');
        $currentActive = $this->decodeList($existing['categories'] ?? '[]');
        $removed = array_values(array_diff($currentActive, $keptActive));
        $states = $this->mergeEngine->parseCategoryStates($existing['category_states_json'] ?? null);

        $newStates = $keptActive === []
            ? $this->mergeEngine->markAllUnsubscribed($states, $currentActive, $now, $source)
            : $this->mergeEngine->applyExplicitSelection($states, $keptActive, $now, $source, true);
        $newStatus = $keptActive !== []
            ? NewsletterCategoryMergeEngine::STATUS_SUBSCRIBED
            : NewsletterCategoryMergeEngine::STATUS_UNSUBSCRIBED;

        $this->repository->updateSubscription($subId, [
            'categories'           => $keptActive,
            'pending_categories'   => $clearPending ? [] : $this->decodeList($existing['pending_categories'] ?? '[]'),
            'category_states_json' => $newStates,
            'status'               => $newStatus,
            'unsubscribed_at'      => $keptActive === [] ? $now : null,
            'updated_at'           => $now,
        ]);

        $emailHash = $this->tokenService->hashIdentifierForAudit((string) $existing['email']);
        $ipHash = ($clientIp !== null && trim($clientIp) !== '')
            ? $this->tokenService->hashIdentifierForAudit($clientIp)
            : null;
        $action = $keptActive === [] ? 'global_unsubscribed' : 'category_unsubscribed';
        foreach (($removed !== [] ? $removed : ['*']) as $code) {
            $this->repository->appendConsentLog([
                'subscription_id' => $subId,
                'email_hash'      => $emailHash,
                'category_code'   => $code,
                'action'          => $action,
                'source'          => $source,
                'consent_version' => ShopNewsletterService::CONSENT_VERSION,
                'ip_hash'         => $ipHash,
            ]);
        }

        $this->outboxService?->enqueueImmediateSync('shop_newsletter', $subId, 'update');
    }

    /** @return list<string> */
    private function decodeList(mixed $raw): array
    {
        $arr = [];
        if (is_array($raw)) {
            $arr = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $arr = is_array($decoded) ? $decoded : [];
        }

        return $this->mergeEngine->sanitizeCategoryList(array_values($arr));
    }

    private function resolveDefaultCategoryCode(string $locale): string
    {
        $available = $this->newsletterService->getAvailableCategories($locale);
        foreach ($available as $item) {
            if (!empty($item['is_default'])) {
                return $item['code'];
            }
        }

        return $available[0]['code'] ?? 'shop_news';
    }
}
