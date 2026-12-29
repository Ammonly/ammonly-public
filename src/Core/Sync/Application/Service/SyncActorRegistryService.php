<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncActorPayloadDto;
use App\Core\Sync\Domain\Repository\SyncActorRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Service for registering and querying cross-tier synchronization actors in `t1_core_sync_actors`.
 */
final readonly class SyncActorRegistryService
{
    public function __construct(
        private SyncActorRepositoryInterface $actorRepo,
        ?PDO $pdo = null,
    ) {
        unset($pdo);
    }

    /**
     * Registers or updates a Workspace internal user as a sync actor.
     *
     * @param array<string, mixed> $user
     */
    public function registerWorkspaceUser(array $user): void
    {
        $this->registerTierUser(AppTier::workspace(), $user);
    }

    /**
     * Registers or updates a CMS user (active or virtual) as a sync actor.
     *
     * @param array<string, mixed> $user
     */
    public function registerCmsUser(array $user): void
    {
        $this->registerTierUser(AppTier::cms(), $user);
    }

    /**
     * Registers or updates a user on any declarative workload tier as a sync actor.
     *
     * @param array<string, mixed> $user
     */
    public function registerTierUser(AppTier|string $tier, array $user): void
    {
        $id = (int) ($user['id'] ?? 0);
        $tierObj = $tier instanceof AppTier ? $tier : AppTier::tryFromProfile($tier);
        $tierSlug = $tierObj !== null ? $tierObj->value : strtolower(trim((string) $tier));
        if ($id <= 0 || $tierSlug === '') {
            return;
        }
        $isExternal = self::isExternalUserTier($tierObj);
        $firstName = isset($user['first_name']) ? (string) $user['first_name'] : null;
        $lastName = isset($user['last_name']) ? (string) $user['last_name'] : null;

        $this->actorRepo->upsertActor(new SyncActorPayloadDto(
            tier: $tierSlug,
            entityType: $isExternal ? ($tierSlug . '_user') : 'user',
            entityId: $id,
            fullName: self::resolveActorFullName($user, $id, $isExternal),
            firstName: $firstName,
            lastName: $lastName,
            email: isset($user['email']) ? (string) $user['email'] : null,
            avatarUrl: isset($user['avatar_url']) ? (string) $user['avatar_url'] : null,
            relatedContactId: $isExternal ? self::extractPositiveInt($user['contact_id'] ?? null) : null,
            relatedCompanyId: $isExternal ? self::extractPositiveInt($user['company_id'] ?? null) : null,
        ));
    }

    /**
     * Seeds actors from existing database users across all registered workload tiers.
     */
    public function seedActorsFromDatabase(): void
    {
        foreach (TierRegistry::all() as $desc) {
            $tierObj = AppTier::tryFromProfile($desc->name);
            if ($tierObj === null || $tierObj->isControlPlane()) {
                continue;
            }
            $cols = self::isExternalUserTier($tierObj)
                ? ['id', 'first_name', 'last_name', 'email', 'username', 'contact_id', 'company_id']
                : ['id', 'first_name', 'last_name', 'email', 'avatar_url', 'username'];
            foreach ($this->actorRepo->fetchSeedRowsIfTableExists($tierObj->moduleTable('users'), $cols) as $row) {
                $this->registerTierUser($tierObj, $row);
            }
        }
    }

    private static function isExternalUserTier(?AppTier $tierObj): bool
    {
        return $tierObj !== null && (
            $tierObj->hasCapability('cms')
            || $tierObj->descriptor()->exposesGuestPlane()
            || $tierObj->hasCapability('company_isolation')
        );
    }

    /** @param array<string, mixed> $user */
    private static function resolveActorFullName(array $user, int $id, bool $isExternal): string
    {
        $name = trim(((string) ($user['first_name'] ?? '')) . ' ' . ((string) ($user['last_name'] ?? '')));
        if ($name !== '') {
            return $name;
        }
        $fallback = $isExternal ? ('Customer #' . $id) : ('User #' . $id);
        $candidate = $user['username'] ?? ($isExternal ? ($user['email'] ?? null) : null);

        return is_string($candidate) && trim($candidate) !== '' ? trim($candidate) : $fallback;
    }

    private static function extractPositiveInt(mixed $val): ?int
    {
        return is_numeric($val) && (int) $val > 0 ? (int) $val : null;
    }
}
