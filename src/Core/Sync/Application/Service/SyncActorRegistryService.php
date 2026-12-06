<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncActorPayloadDto;
use App\Core\Sync\Domain\Repository\SyncActorRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Service for registering and querying cross-tier synchronization actors.
 *
 * Keeps intermediate identity cache in p_core_sync_actors in sync with CRM and Helpdesk users.
 */
final readonly class SyncActorRegistryService
{
    public function __construct(
        private SyncActorRepositoryInterface $actorRepo,
        ?PDO $pdo = null
    ) {
        unset($pdo);
    }

    /**
     * Registers or updates a CRM internal user as a sync actor.
     *
     * @param array<string, mixed> $user CRM user record row.
     */
    public function registerCrmUser(array $user): void
    {
        $id = (int) ($user['id'] ?? 0);
        if ($id <= 0) {
            return;
        }

        $firstName = isset($user['first_name']) ? (string) $user['first_name'] : null;
        $lastName = isset($user['last_name']) ? (string) $user['last_name'] : null;
        $name = trim(($firstName ?? '') . ' ' . ($lastName ?? ''));
        if ($name === '') {
            $name = (string) ($user['username'] ?? ('User #' . $id));
        }

        $this->actorRepo->upsertActor(new SyncActorPayloadDto(
            tier: 'crm',
            entityType: 'user',
            entityId: $id,
            fullName: $name,
            firstName: $firstName,
            lastName: $lastName,
            email: isset($user['email']) ? (string) $user['email'] : null,
            avatarUrl: isset($user['avatar_url']) ? (string) $user['avatar_url'] : null,
            relatedContactId: null,
            relatedCompanyId: null
        ));
    }

    /**
     * Registers or updates a Customer Helpdesk user as a sync actor.
     *
     * @param array<string, mixed> $user Helpdesk user record row.
     */
    public function registerHelpdeskUser(array $user): void
    {
        $id = (int) ($user['id'] ?? 0);
        if ($id <= 0) {
            return;
        }

        $firstName = isset($user['first_name']) ? (string) $user['first_name'] : null;
        $lastName = isset($user['last_name']) ? (string) $user['last_name'] : null;
        $name = trim(($firstName ?? '') . ' ' . ($lastName ?? ''));
        if ($name === '') {
            $name = (string) ($user['username'] ?? ('Client #' . $id));
        }

        $contactId = isset($user['contact_id']) && is_numeric($user['contact_id'])
            ? (int) $user['contact_id']
            : null;
        $companyId = isset($user['company_id']) && is_numeric($user['company_id'])
            ? (int) $user['company_id']
            : null;

        $this->actorRepo->upsertActor(new SyncActorPayloadDto(
            tier: 'helpdesk',
            entityType: 'helpdesk_user',
            entityId: $id,
            fullName: $name,
            firstName: $firstName,
            lastName: $lastName,
            email: isset($user['email']) ? (string) $user['email'] : null,
            avatarUrl: isset($user['avatar_url']) ? (string) $user['avatar_url'] : null,
            relatedContactId: $contactId,
            relatedCompanyId: $companyId
        ));
    }

    /**
     * Registers or updates a Storefront Shop user (active or virtual) as a sync actor.
     *
     * @param array<string, mixed> $user Shop user record row.
     */
    public function registerShopUser(array $user): void
    {
        $id = (int) ($user['id'] ?? 0);
        if ($id <= 0) {
            return;
        }

        $firstName = isset($user['first_name']) ? (string) $user['first_name'] : null;
        $lastName = isset($user['last_name']) ? (string) $user['last_name'] : null;
        $name = trim(($firstName ?? '') . ' ' . ($lastName ?? ''));
        if ($name === '') {
            $name = (string) ($user['username'] ?? ($user['email'] ?? ('Customer #' . $id)));
        }

        $contactId = isset($user['contact_id']) && is_numeric($user['contact_id']) ? (int) $user['contact_id'] : null;
        $companyId = isset($user['company_id']) && is_numeric($user['company_id']) ? (int) $user['company_id'] : null;

        $this->actorRepo->upsertActor(new SyncActorPayloadDto(
            tier: 'shop',
            entityType: 'shop_user',
            entityId: $id,
            fullName: $name,
            firstName: $firstName,
            lastName: $lastName,
            email: isset($user['email']) ? (string) $user['email'] : null,
            avatarUrl: isset($user['avatar_url']) ? (string) $user['avatar_url'] : null,
            relatedContactId: $contactId,
            relatedCompanyId: $companyId
        ));
    }

    /**
     * Seeds actors from existing database users across CRM, Helpdesk, and Shop into `p_core_sync_actors`.
     */
    public function seedActorsFromDatabase(): void
    {
        $crmRows = $this->actorRepo->fetchSeedRowsIfTableExists(
            AppTier::crm()->moduleTable('users'),
            ['id', 'first_name', 'last_name', 'email', 'avatar_url', 'username']
        );
        foreach ($crmRows as $row) {
            $this->registerCrmUser($row);
        }

        $helpdeskRows = $this->actorRepo->fetchSeedRowsIfTableExists(
            AppTier::helpdesk()->moduleTable('users'),
            ['id', 'first_name', 'last_name', 'full_name', 'email', 'avatar_url', 'contact_id', 'company_id']
        );
        foreach ($helpdeskRows as $row) {
            $this->registerHelpdeskUser($row);
        }

        $shopRows = $this->actorRepo->fetchSeedRowsIfTableExists(
            AppTier::shop()->moduleTable('users'),
            ['id', 'first_name', 'last_name', 'email', 'username', 'contact_id', 'company_id']
        );
        foreach ($shopRows as $row) {
            $this->registerShopUser($row);
        }
    }
}
