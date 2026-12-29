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
 * Enforces module membership, direction, declarative filter criteria, and internal-comment privacy gates
 * before cross-tier synchronization.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncEligibilityGuard
{
    public function __construct(
        ?TierRestApiClientInterface $crmApiClient = null
    ) {
        unset($crmApiClient);
    }

    /**
     * Determines whether a source entity qualifies for synchronization under the active SyncProfile
     * across any source/target tier pair (enforcing module membership, direction, filter criteria, and privacy).
     *
     * @param string               $sourceTier Source tier code ('workspace' or 'cms').
     * @param string               $targetTier Target tier code ('cms' or 'workspace').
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

        return $this->matchesProfileAndCriteria($sourceTier, $targetTier, $moduleName, $payload, $profile);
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
        $modConfig = $profile->getModuleConfig($moduleName);
        $modDir = strtolower(trim((string) ($modConfig['direction'] ?? 'bidirectional')));
        $expectedForward = "{$sourceTier}_to_{$targetTier}";

        return match ($modDir) {
            'bidirectional', 'source_to_target', '' => true,
            'workspace_to_cms', 'crm_to_shop' => in_array($sourceTier, ['workspace', 'crm'], true)
                && in_array($targetTier, ['cms', 'shop'], true),
            'cms_to_workspace', 'shop_to_crm' => in_array($sourceTier, ['cms', 'shop'], true)
                && in_array($targetTier, ['workspace', 'crm'], true),
            default => $modDir === $expectedForward,
        };
    }

    private function isExcludedByModuleRule(string $moduleName, array $payload): bool
    {
        if ($moduleName === 'products' && array_key_exists('is_for_sale', $payload) && empty($payload['is_for_sale'])) {
            return true;
        }

        return $moduleName === 'comments' && $this->isInternalComment($payload);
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
}
