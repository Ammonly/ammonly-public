<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Policy\SharedRecordPolicy;
use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;

/**
 * Synchronization Eligibility Guard.
 *
 * Enforces company-level enablement and privacy gates before syncing to Helpdesk:
 * 1. Only records belonging to companies with `is_helpdesk_enabled = 1` are synchronized.
 * 2. Internal notes and agent-private comments (`is_internal = true`) are strictly filtered out.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncEligibilityGuard
{
    public function __construct(
        private TierRestApiClientInterface $crmApiClient
    ) {
    }

    /**
     * Determines whether a source entity qualifies for synchronization under the active SyncProfile
     * across any source/target tier pair (enforcing module membership, direction, filter criteria, and privacy).
     *
     * @param string               $sourceTier Source tier code ('crm' or 'helpdesk').
     * @param string               $targetTier Target tier code ('helpdesk' or 'crm').
     * @param string               $moduleName Source module machine name.
     * @param array<string, mixed> $payload    Entity data dictionary.
     * @param SyncProfile          $profile    Active sync profile.
     * @return bool True if eligible for replication.
     */
    public function isEligibleForProfile(
        string $sourceTier,
        string $targetTier,
        string $moduleName,
        array $payload,
        SyncProfile $profile
    ): bool {
        if (!SharedRecordPolicy::passesModuleSyncGate($moduleName, $payload)) {
            return false;
        }
        if (!$this->matchesProfileAndCriteria($sourceTier, $targetTier, $moduleName, $payload, $profile)) {
            return false;
        }

        return $targetTier === 'helpdesk'
            ? $this->passesHelpdeskCompanyGate($moduleName, $payload)
            : true;
    }

    /**
     * Determines whether a source entity qualifies for Helpdesk replication.
     *
     * @param string               $moduleName Source module (e.g. 'tickets', 'comments', 'documents').
     * @param array<string, mixed> $payload    Entity data dictionary.
     * @param SyncProfile          $profile    Active sync profile.
     * @return bool True if eligible for replication.
     */
    public function isEligibleForHelpdesk(string $moduleName, array $payload, SyncProfile $profile): bool
    {
        return $this->isEligibleForProfile('crm', 'helpdesk', $moduleName, $payload, $profile);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function matchesProfileAndCriteria(
        string $sourceTier,
        string $targetTier,
        string $moduleName,
        array $payload,
        SyncProfile $profile
    ): bool {
        if (!$profile->hasModule($moduleName) || $this->isExcludedByModuleRule($moduleName, $payload)) {
            return false;
        }
        if (!$this->isDirectionAllowed($sourceTier, $targetTier, $moduleName, $profile)) {
            return false;
        }
        $modConfig = $profile->getModuleConfig($moduleName);
        $criteria = is_array($modConfig) ? ($modConfig['filter_criteria'] ?? null) : null;

        return (new SyncConditionEvaluator())->evaluate($payload, $criteria);
    }

    private function isDirectionAllowed(
        string $sourceTier,
        string $targetTier,
        string $moduleName,
        SyncProfile $profile
    ): bool {
        if ($sourceTier === 'crm' && $targetTier === 'helpdesk' && !$profile->direction->allowsCrmToHelpdesk()) {
            return false;
        }
        if ($sourceTier === 'helpdesk' && $targetTier === 'crm' && !$profile->direction->allowsHelpdeskToCrm()) {
            return false;
        }
        $modConfig = $profile->getModuleConfig($moduleName);
        $modDir = strtolower(trim((string) ($modConfig['direction'] ?? 'bidirectional')));

        return match ($modDir) {
            'crm_to_helpdesk' => $sourceTier === 'crm' && $targetTier === 'helpdesk',
            'helpdesk_to_crm' => $sourceTier === 'helpdesk' && $targetTier === 'crm',
            default           => true,
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function passesHelpdeskCompanyGate(string $moduleName, array $payload): bool
    {
        if ($moduleName === 'companies') {
            return !empty($payload['is_helpdesk_enabled']);
        }

        $companyId = $this->resolveEntityCompanyId($payload);
        return $companyId !== null && $companyId > 0 && $this->isCompanyHelpdeskEnabled($companyId);
    }

    private function isExcludedByModuleRule(string $moduleName, array $payload): bool
    {
        return $moduleName === 'comments' && $this->isInternalComment($payload);
    }

    private function resolveEntityCompanyId(array $payload): ?int
    {
        $companyId = $this->extractCompanyId($payload);
        if ($companyId === null && isset($payload['ticket_id']) && is_numeric($payload['ticket_id'])) {
            return $this->resolveTicketCompanyId((int) $payload['ticket_id']);
        }

        return $companyId;
    }

    /**
     * Inspects whether entity payload represents an internal or agent-only note.
     *
     * @param array<string, mixed> $payload
     */
    public function isInternalComment(array $payload): bool
    {
        $visibility = strtolower((string) ($payload['visibility'] ?? ''));
        $commentType = strtolower((string) ($payload['comment_type'] ?? ''));
        $type = strtolower((string) ($payload['type'] ?? ''));

        return !empty($payload['is_internal'])
            || !empty($payload['is_private'])
            || !empty($payload['private'])
            || !empty($payload['agent_only'])
            || in_array($visibility, ['internal', 'private'], true)
            || in_array($commentType, ['internal', 'private', 'agent'], true)
            || in_array($type, ['internal', 'private'], true);
    }

    /**
     * Resolves parent company ID from related ticket in CRM.
     */
    private function resolveTicketCompanyId(int $ticketId): ?int
    {
        $res = $this->crmApiClient->get('/api/v1/engine/tickets/' . $ticketId);
        if (!$res->isSuccess()) {
            return null;
        }

        $ticketData = $res->data['data'] ?? $res->data;
        return is_array($ticketData) ? $this->extractCompanyId($ticketData) : null;
    }

    /**
     * Resolves whether the company has an active Helpdesk portal subscription.
     * Fetches company record via REST API.
     *
     * @param int $companyId Company record ID in CRM.
     * @return bool
     */
    public function isCompanyHelpdeskEnabled(int $companyId): bool
    {
        $response = $this->crmApiClient->get('/api/v1/engine/companies/' . $companyId);
        if (!$response->isSuccess()) {
            return false;
        }

        $companyData = $response->data['data'] ?? $response->data;
        return !empty($companyData['is_helpdesk_enabled']);
    }

    /**
     * Extracts company_id from entity payload.
     *
     * @param array<string, mixed> $payload
     * @return int|null
     */
    private function extractCompanyId(array $payload): ?int
    {
        $candidate = $payload['company_id']
            ?? $payload['company']
            ?? $payload['parent_company_id']
            ?? null;

        return is_numeric($candidate) ? (int) $candidate : null;
    }
}
