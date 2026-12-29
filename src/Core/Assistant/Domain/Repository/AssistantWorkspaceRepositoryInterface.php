<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Pure domain contract for AI Copilot picklist catalog inspection, preflight field similarity checks,
 * fallback chat quota aggregation, and system AI user provisioning.
 */
interface AssistantWorkspaceRepositoryInterface
{
    /**
     * Checks whether the picklist catalog table is available on the given tier prefix.
     */
    public function hasPicklistCatalog(string $prefix): bool;

    /**
     * Lists picklist definitions (`id`, `name`, `label`, `is_system`) ordered by primary ID.
     *
     * @return list<array<string, mixed>>
     */
    public function listPicklists(string $prefix, int $limit = 300): array;

    /**
     * Lists existing values for a target picklist ID.
     *
     * @return list<array<string, mixed>>
     */
    public function listPicklistValues(string $prefix, int $picklistId, int $limit = 120): array;

    /**
     * Lists module field definitions (`field_key`, `label`, `uitype_id`) for duplicate preflight detection.
     *
     * @return list<array<string, mixed>>
     */
    public function listModuleFieldsForSimilarity(string $prefix, int $moduleId = 0, int $limit = 150): array;

    /**
     * Counts AI chat log rows matching `$column = $id` within `$windowSeconds`.
     */
    public function countRecentChatLogs(AppTier $tier, string $column, int $id, int $windowSeconds): int;

    /**
     * Sums `total_tokens` across AI chat log rows for `$integrationId` within `$windowSeconds`.
     */
    public function sumRecentChatTokens(AppTier $tier, int $integrationId, int $windowSeconds): int;

    /**
     * Finds an active `ai_llm` integration record on `$tier`.
     *
     * @return array<string, mixed>|null
     */
    public function findAiLlmIntegration(AppTier $tier, int $integrationId): ?array;

    /**
     * Atomically creates or updates the linked `is_ai_agent = 1` user, binds `ai_user_id` on the
     * integration row, and optionally enables `ai_chat` on the target profile.
     *
     * @param array<string, mixed> $normalizedFields
     */
    public function provisionAndLinkAiUser(
        AppTier $tier,
        int $integrationId,
        int $existingUserId,
        int $actorUserId,
        array $normalizedFields,
        bool $enableChatOnProfile,
    ): int;
}
