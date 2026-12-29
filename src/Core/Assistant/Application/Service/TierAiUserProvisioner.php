<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Repository\AssistantWorkspaceRepositoryInterface;
use App\Core\Assistant\Infrastructure\Repository\SqlAssistantWorkspaceRepository;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Provisions and links non-interactive system AI users (`is_ai_agent = 1`) inside `$currentTier->usersTable()`.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class TierAiUserProvisioner
{
    public const string AI_EMAIL_DOMAIN = 'ai.internal.invalid';

    private AssistantWorkspaceRepositoryInterface $repository;

    public function __construct(
        PDO|AssistantWorkspaceRepositoryInterface $pdo,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->repository = $pdo instanceof PDO ? new SqlAssistantWorkspaceRepository($pdo) : $pdo;
    }

    /**
     * @param array<string, mixed> $spec
     * @return array{ai_user_id: int, username: string, email: string, visibility_scope: string}
     */
    public function provisionLinkedAiUser(
        AppTier $currentTier,
        int $integrationId,
        array $spec,
        int $actorUserId,
        ?PermissionContext $actorContext = null,
    ): array {
        $integRow = $this->repository->findAiLlmIntegration($currentTier, $integrationId);
        if ($integRow === null) {
            throw new AiCopilotException('Target AI LLM integration was not found on this tier.', 'ai_not_found', 404);
        }

        $username = $this->sanitizeUsername((string) ($spec['username'] ?? ''));
        $profileId = max(1, (int) ($spec['profile_id'] ?? 1));
        $visibility = $this->resolveVisibilityScope($currentTier, $spec);
        $email = sprintf('%s.t%d.i%d@%s', $username, $currentTier->tierId(), $integrationId, self::AI_EMAIL_DOMAIN);
        $normalized = $this->buildNormalizedUserFields($spec, $integRow, $username, $email, $profileId, $visibility);
        $enableChat = !empty($spec['enable_chat_on_profile']);
        $this->assertActorPrivilegeCeiling(
            $currentTier,
            $actorContext,
            $profileId,
            (int) $normalized['access_id'],
            $enableChat
        );

        try {
            $existingUserId = isset($integRow['ai_user_id']) ? (int) $integRow['ai_user_id'] : 0;
            $aiUserId = $this->repository->provisionAndLinkAiUser(
                $currentTier,
                $integrationId,
                $existingUserId,
                $actorUserId,
                $normalized,
                $enableChat
            );

            return [
                'ai_user_id'       => $aiUserId,
                'username'         => $username,
                'email'            => $email,
                'visibility_scope' => $visibility,
            ];
        } catch (AiCopilotException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AiCopilotException(
                'Failed to provision AI system user: ' . $e->getMessage(),
                'ai_user_error',
                422
            );
        }
    }

    /** @param array<string, mixed> $spec */
    private function resolveVisibilityScope(AppTier $currentTier, array $spec): string
    {
        $raw = (string) ($spec['visibility_scope'] ?? '');
        if (in_array($raw, ['follow_acl', 'tier_authenticated'], true)) {
            return $raw;
        }

        return $currentTier->hasCapability('cms') ? 'tier_authenticated' : 'follow_acl';
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $integRow
     * @return array<string, mixed>
     */
    private function buildNormalizedUserFields(
        array $spec,
        array $integRow,
        string $username,
        string $email,
        int $profileId,
        string $visibility,
    ): array {
        $defaultLast = (string) ($integRow['name'] ?? 'Copilot');
        $rawAccess = isset($spec['access_id']) ? (int) $spec['access_id'] : 0;

        return [
            'username'   => $username,
            'email'      => $email,
            'first_name' => trim((string) ($spec['first_name'] ?? 'AI')) ?: 'AI',
            'last_name'  => trim((string) ($spec['last_name'] ?? $defaultLast)) ?: 'Copilot',
            'profile_id' => $profileId,
            'access_id'  => $rawAccess > 0 ? $rawAccess : 1,
            'structure'  => self::positiveIntOrNull($spec['structure_id'] ?? null),
            'company_id' => self::positiveIntOrNull($spec['company_id'] ?? null),
            'visibility' => $visibility,
        ];
    }

    private static function positiveIntOrNull(mixed $val): ?int
    {
        return is_numeric($val) && (int) $val > 0 ? (int) $val : null;
    }

    private function assertActorPrivilegeCeiling(
        AppTier $currentTier,
        ?PermissionContext $actorContext,
        int $profileId,
        int $accessId,
        bool $enableChatOnProfile,
    ): void {
        if ($actorContext === null) {
            return;
        }
        if ($this->permissionGuard === null) {
            throw new AiCopilotException(
                'Forbidden: Missing authorization guard for AI user provisioning.',
                'ai_privilege_ceiling',
                403
            );
        }
        try {
            $this->permissionGuard->assertDelegatedIdentityCeiling(
                'integrations',
                $actorContext,
                $currentTier->tierId(),
                $profileId,
                $accessId,
                [],
                $enableChatOnProfile
            );
        } catch (PermissionDeniedException) {
            throw new AiCopilotException(
                'Forbidden: Requested AI user profile or access rule exceeds actor privilege ceiling.',
                'ai_privilege_ceiling',
                403
            );
        }
    }

    private function sanitizeUsername(string $raw): string
    {
        $clean = preg_replace('/[^\w.\-]/', '_', strtolower(trim($raw))) ?? '';
        $clean = trim($clean, '._-');
        if ($clean === '' || $clean === 'system') {
            $clean = 'ai_copilot_' . substr(bin2hex(random_bytes(3)), 0, 6);
        }

        return substr($clean, 0, 44);
    }
}
