<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Newsletter\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\MultiSelectTransformer;
use App\Core\Engine\Application\Transformer\PolymorphicRelationTransformer;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sync\Domain\Service\NewsletterCategoryMergeEngine;
use App\Modules\User\Newsletter\Domain\Repository\CrmNewsletterPartnerLookupRepositoryInterface;

/**
 * Enforces category-driven status invariants, CRDT state tracking, and CRM entity auto-linking for Newsletter (#95).
 */
final readonly class NewsletterRecordLifecycleEnricher
{
    public function __construct(
        private CrmNewsletterPartnerLookupRepositoryInterface $partnerLookupRepository,
        private NewsletterCategoryMergeEngine $mergeEngine = new NewsletterCategoryMergeEngine(),
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * Prepares and enriches payload before creating a CRM newsletter subscriber record.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function prepareCreate(
        array $data,
        array $input = [],
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null
    ): array {
        $email = strtolower(trim((string) ($data['email'] ?? $input['email'] ?? '')));
        if ($email !== '') {
            $data['email'] = $email;
        }

        $data['first_name'] = trim((string) ($data['first_name'] ?? $input['first_name'] ?? ''));
        $data['last_name'] = trim((string) ($data['last_name'] ?? $input['last_name'] ?? ''));
        $data['source'] = trim((string) ($data['source'] ?? $input['source'] ?? '')) ?: 'crm_manual';
        $data['language_code'] = trim((string) ($data['language_code'] ?? $input['language_code'] ?? '')) ?: 'en';

        $this->syncPolymorphicOrganizationColumns($data);
        $this->autoPopulateCrmRelations($data, null, $context, $permissionGuard);
        $this->synchronizeCategoriesAndStatus($data, null);

        return $data;
    }

    /**
     * Enriches and reconciles write payload before updating an existing CRM newsletter record.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $input
     * @param array<string, mixed> $snapshot
     */
    public function enrichUpdate(
        array &$data,
        array $input,
        array $snapshot,
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null
    ): void {
        unset($input);
        if (array_key_exists('email', $data)) {
            $data['email'] = strtolower(trim((string) $data['email']));
        }
        if (array_key_exists('first_name', $data)) {
            $data['first_name'] = trim((string) $data['first_name']);
        }
        if (array_key_exists('last_name', $data)) {
            $data['last_name'] = trim((string) $data['last_name']);
        }

        if (array_key_exists('related_party_ref', $data)) {
            $this->syncPolymorphicOrganizationColumns($data);
        }

        $this->autoPopulateCrmRelations($data, $snapshot, $context, $permissionGuard);
        $this->synchronizeCategoriesAndStatus($data, $snapshot);
    }

    /** @param array<string, mixed> $data */
    private function syncPolymorphicOrganizationColumns(array &$data): void
    {
        $parsed = PolymorphicRelationTransformer::parse($data['related_party_ref'] ?? null);
        $module = $parsed['module'] ?? null;
        $recordId = (int) ($parsed['id'] ?? 0);

        $data['company_id'] = $module === 'companies' && $recordId > 0 ? $recordId : null;
        $data['partner_id'] = $module === 'partners' && $recordId > 0 ? $recordId : null;
        if ($module !== null && $recordId > 0) {
            $data['related_party_ref'] = $module . ':' . $recordId;
        }
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     */
    private function autoPopulateCrmRelations(
        array &$data,
        ?array $snapshot,
        ?PermissionContext $context,
        ?PermissionGuard $permissionGuard
    ): void {
        $email = strtolower(trim((string) ($data['email'] ?? $snapshot['email'] ?? '')));
        if ($email === '' || $context === null || !$context->isAuthenticated()) {
            return;
        }

        [$contactCleared, $partyCleared] = $this->resolveClearedRelationFlags($data, $snapshot);
        if ($this->hasBothRelationsPopulated($data, $snapshot, $contactCleared, $partyCleared)) {
            return;
        }

        $activeGuard = $permissionGuard ?? $this->permissionGuard;
        if ($activeGuard === null) {
            return;
        }

        $match = $this->partnerLookupRepository->findContactAndOrganizationByEmail($email, $context, $activeGuard);
        $authorizedMatch = $match !== null ? $this->filterMatchByPermissions($match, $context, $activeGuard) : null;
        if ($authorizedMatch !== null) {
            $this->applyMatchedRelations($data, $snapshot, $authorizedMatch, $contactCleared, $partyCleared);
        }
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     * @return array{0: bool, 1: bool}
     */
    private function resolveClearedRelationFlags(array $data, ?array $snapshot): array
    {
        if ($snapshot === null) {
            return [false, false];
        }
        $contactCleared = array_key_exists('contact_id', $data)
            && empty($data['contact_id'])
            && !empty($snapshot['contact_id']);
        $partyCleared = array_key_exists('related_party_ref', $data)
            && empty($data['related_party_ref'])
            && !empty($snapshot['related_party_ref']);

        return [$contactCleared, $partyCleared];
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     */
    private function hasBothRelationsPopulated(
        array $data,
        ?array $snapshot,
        bool $contactCleared,
        bool $partyCleared
    ): bool {
        $fallbackContact = $contactCleared ? 0 : ($snapshot['contact_id'] ?? 0);
        $fallbackParty = $partyCleared ? '' : ($snapshot['related_party_ref'] ?? '');
        $currentContactId = (int) ($data['contact_id'] ?? $fallbackContact);
        $currentPartyRef = trim((string) ($data['related_party_ref'] ?? $fallbackParty));

        return $currentContactId > 0 && $currentPartyRef !== '';
    }

    /**
     * @param array<string, mixed> $match
     * @return array{
     *     contact_id: ?int,
     *     company_id: ?int,
     *     partner_id: ?int,
     *     related_party_ref: ?string,
     *     first_name: string,
     *     last_name: string
     * }|null
     */
    private function filterMatchByPermissions(
        array $match,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): ?array {
        if ($context === null || $guard === null) {
            return null;
        }

        $contactId = isset($match['contact_id']) ? (int) $match['contact_id'] : 0;
        $contactExtra = is_array($match['contact_record'] ?? null) ? $match['contact_record'] : [];
        if ($contactId <= 0 || !$this->isEntityReadable($context, $guard, 'contacts', $contactId, $contactExtra)) {
            $match['contact_id'] = null;
            $match['first_name'] = '';
            $match['last_name'] = '';
        }

        $orgModule = $this->resolveMatchOrganizationModule($match);
        $orgId = (int) ($match['company_id'] ?? $match['partner_id'] ?? 0);
        $orgExtra = is_array($match['organization_record'] ?? null) ? $match['organization_record'] : [];
        if ($orgModule !== null && !$this->isEntityReadable($context, $guard, $orgModule, $orgId, $orgExtra)) {
            $match['company_id'] = null;
            $match['partner_id'] = null;
            $match['related_party_ref'] = null;
        }

        return ($match['contact_id'] === null && $match['related_party_ref'] === null) ? null : $match;
    }

    /** @param array<string, mixed> $match */
    private function resolveMatchOrganizationModule(array $match): ?string
    {
        if ($match['company_id'] !== null) {
            return 'companies';
        }

        return $match['partner_id'] !== null ? 'partners' : null;
    }

    /** @param array<string, mixed> $extra */
    private function isEntityReadable(
        PermissionContext $context,
        PermissionGuard $guard,
        string $module,
        int $recordId,
        array $extra
    ): bool {
        if ($recordId <= 0 || !$guard->canView($context, $module, $module)) {
            return false;
        }
        $subject = ['id' => $recordId, 'module' => $module, 'module_name' => $module] + $extra;

        return $guard->canRecord($context, $subject, 'read');
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     * @param array{
     *     contact_id: ?int,
     *     company_id: ?int,
     *     partner_id: ?int,
     *     related_party_ref: ?string,
     *     first_name: string,
     *     last_name: string
     * } $match
     */
    private function applyMatchedRelations(
        array &$data,
        ?array $snapshot,
        array $match,
        bool $contactCleared,
        bool $partyCleared
    ): void {
        $missingContact = !$contactCleared && empty($data['contact_id']) && empty($snapshot['contact_id']);
        if ($missingContact && $match['contact_id'] !== null) {
            $data['contact_id'] = $match['contact_id'];
        }
        $missingParty = !$partyCleared && empty($data['related_party_ref']) && empty($snapshot['related_party_ref']);
        if ($missingParty && $match['related_party_ref'] !== null) {
            $data['related_party_ref'] = $match['related_party_ref'];
            $data['company_id'] = $match['company_id'];
            $data['partner_id'] = $match['partner_id'];
        }
        if ($snapshot === null && empty($data['first_name']) && $match['first_name'] !== '') {
            $data['first_name'] = $match['first_name'];
        }
        if ($snapshot === null && empty($data['last_name']) && $match['last_name'] !== '') {
            $data['last_name'] = $match['last_name'];
        }
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     */
    private function synchronizeCategoriesAndStatus(array &$data, ?array $snapshot): void
    {
        $now = gmdate('Y-m-d H:i:s.u');
        $source = trim((string) ($data['source'] ?? $snapshot['source'] ?? 'crm_manual')) ?: 'crm_manual';
        $snapshotCategories = MultiSelectTransformer::parseKeys($snapshot['categories'] ?? '[]');
        $existingStates = $this->mergeEngine->parseCategoryStates(
            $data['category_states_json'] ?? $snapshot['category_states_json'] ?? null
        );
        if ($existingStates === [] && $snapshotCategories !== []) {
            $existingStates = $this->mergeEngine->applyExplicitSelection(
                [],
                $snapshotCategories,
                $now,
                $source,
                false
            );
        }
        $categories = array_key_exists('categories', $data)
            ? MultiSelectTransformer::parseKeys($data['categories'])
            : $snapshotCategories;

        $requestedStatus = trim((string) ($data['newsletter_status'] ?? $snapshot['newsletter_status'] ?? ''));
        $previousStatus = trim((string) ($snapshot['newsletter_status'] ?? ''));
        if ($this->isExplicitUnsubscribeTransition($snapshot, $requestedStatus, $previousStatus, $categories)) {
            $states = $this->mergeEngine->markAllUnsubscribed($existingStates, $categories, $now, $source);
            $data['categories'] = '[]';
            $data['newsletter_status'] = NewsletterCategoryMergeEngine::STATUS_UNSUBSCRIBED;
            $data['unsubscribed_at'] = $data['unsubscribed_at'] ?? $now;
            $data['category_states_json'] = $this->mergeEngine->encodeStates($states);
            return;
        }

        if ($requestedStatus === NewsletterCategoryMergeEngine::STATUS_PENDING && $snapshot === null) {
            $data['categories'] = json_encode($categories, JSON_UNESCAPED_UNICODE) ?: '[]';
            $data['newsletter_status'] = NewsletterCategoryMergeEngine::STATUS_PENDING;
            $data['subscribed_at'] = $data['subscribed_at'] ?? $now;
            $data['category_states_json'] = $this->mergeEngine->encodeStates($existingStates);
            return;
        }

        $states = $this->mergeEngine->applyExplicitSelection($existingStates, $categories, $now, $source);
        $activeCategories = $this->mergeEngine->extractActiveCategories($states);
        $fallbackStatus = $previousStatus !== '' ? $previousStatus : NewsletterCategoryMergeEngine::STATUS_UNSUBSCRIBED;
        if ($requestedStatus === NewsletterCategoryMergeEngine::STATUS_BOUNCED) {
            $fallbackStatus = NewsletterCategoryMergeEngine::STATUS_BOUNCED;
        }
        $resolvedStatus = $this->mergeEngine->resolveOverallStatus($activeCategories, $states, $fallbackStatus);

        $data['categories'] = json_encode($activeCategories, JSON_UNESCAPED_UNICODE) ?: '[]';
        $data['newsletter_status'] = $resolvedStatus;
        $data['category_states_json'] = $this->mergeEngine->encodeStates($states);
        $this->applyStatusTimestamps($data, $snapshot, $resolvedStatus, $now);
    }

    /**
     * @param array<string, mixed>|null $snapshot
     * @param list<string>              $categories
     */
    private function isExplicitUnsubscribeTransition(
        ?array $snapshot,
        string $requestedStatus,
        string $previousStatus,
        array $categories
    ): bool {
        if ($requestedStatus !== 'unsubscribed') {
            return false;
        }

        return $snapshot === null ? $categories === [] : $previousStatus !== 'unsubscribed';
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     */
    private function applyStatusTimestamps(
        array &$data,
        ?array $snapshot,
        string $resolvedStatus,
        string $now
    ): void {
        if ($resolvedStatus === 'subscribed') {
            if (empty($data['subscribed_at']) && empty($snapshot['subscribed_at'])) {
                $data['subscribed_at'] = $now;
            }
            if (empty($data['confirmed_at']) && empty($snapshot['confirmed_at'])) {
                $data['confirmed_at'] = $now;
            }
            $data['unsubscribed_at'] = null;
            return;
        }

        $missingUnsubAt = empty($data['unsubscribed_at']) && empty($snapshot['unsubscribed_at']);
        if ($resolvedStatus === 'unsubscribed' && $missingUnsubAt) {
            $data['unsubscribed_at'] = $now;
        }
    }
}
