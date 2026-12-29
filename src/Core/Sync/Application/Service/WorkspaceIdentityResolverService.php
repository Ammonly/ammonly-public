<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Infrastructure\Client\WorkspaceIdentityRemoteClient;
use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;
use App\Core\Sync\Infrastructure\Repository\WorkspaceIdentityPdoStore;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Canonical CRM Contact & Company Identity Resolver for Shop <-> CRM Synchronization.
 *
 * Coordinates normalized exact matching, SQLSTATE 23000 race recovery, configurable default
 * Workspace owner resolution (`sync.default_workspace_owner_id`), sensitive token stripping (`session_token`),
 * and persistent `p_core_sync_identity_map` linkage (`cms_contacts <-> contacts`, `cms_companies <-> companies`).
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class WorkspaceIdentityResolverService
{
    private const array SENSITIVE_KEYS = [
        'session_token',
        'recovery_token',
        'password_hash',
        'activation_token',
        'reset_token',
    ];

    private ?WorkspaceIdentityPdoStore $pdoStore;
    private ?WorkspaceIdentityRemoteClient $remoteClient;

    public function __construct(
        ?PDO $pdo = null,
        ?TierRestApiClientInterface $crmClient = null,
        private ?SyncIdentityMapRepositoryInterface $identityMap = null,
        private int $fallbackOwnerId = 1,
        private int $defaultProfileId = 2,
    ) {
        $this->pdoStore = $pdo !== null ? new WorkspaceIdentityPdoStore($pdo, $fallbackOwnerId) : null;
        $this->remoteClient = $crmClient !== null ? new WorkspaceIdentityRemoteClient($crmClient) : null;
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public static function normalizeVat(string $vat): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($vat)));
    }

    public static function normalizeCompanyName(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function stripSensitiveKeys(array $payload): array
    {
        foreach (self::SENSITIVE_KEYS as $key) {
            unset($payload[$key]);
        }

        return $payload;
    }

    public function resolveDefaultOwnerId(): int
    {
        return $this->pdoStore !== null
            ? $this->pdoStore->resolveDefaultOwnerId()
            : max(1, $this->fallbackOwnerId);
    }

    public function findMappedCrmCompanyId(int $shopCompanyId): ?int
    {
        return $this->resolveMappedCrmId(
            'cms_companies',
            $shopCompanyId,
            AppTier::workspace()->moduleTable('companies'),
            'companies'
        );
    }

    public function findExistingCompanyId(string $name, string $vatId): ?int
    {
        $cleanName = trim($name);
        $normVat = self::normalizeVat($vatId);
        $noInput = $cleanName === '' && $normVat === '';
        if ($noInput || $this->pdoStore === null || !$this->pdoStore->canResolveCompanies()) {
            return null;
        }

        return $this->pdoStore->findExistingCompanyId($cleanName, $normVat);
    }

    /** @param array<string, mixed> $cleanData */
    public function resolveOrCreateCompany(
        string $name,
        string $vatId,
        array $cleanData = [],
        ?int $shopCompanyId = null,
        bool $isSharedOnCreate = true,
    ): ?int {
        $crmCompaniesTable = AppTier::workspace()->moduleTable('companies');
        $mapped = $this->resolveMappedCrmId('cms_companies', $shopCompanyId, $crmCompaniesTable, 'companies');
        if ($mapped !== null) {
            return $mapped;
        }

        $cleanName = trim($name);
        $normVat = self::normalizeVat($vatId);
        if ($cleanName === '' && $normVat === '') {
            return null;
        }

        $sanitized = self::stripSensitiveKeys($cleanData);
        $crmId = $this->pdoStore !== null && $this->pdoStore->canResolveCompanies()
            ? $this->pdoStore->resolveOrCreateCompany($cleanName, $vatId, $normVat, $sanitized, $isSharedOnCreate)
            : $this->remoteClient?->resolveOrCreateCompany(
                $cleanName,
                $vatId,
                $normVat,
                $this->resolveDefaultOwnerId(),
                $sanitized
            );

        if ($crmId !== null && $shopCompanyId !== null && $shopCompanyId > 0) {
            $this->persistMapping('cms_companies', $shopCompanyId, 'companies', $crmId);
        }

        return $crmId;
    }

    /** @param array<string, mixed> $cleanData */
    public function resolveOrCreateContact(
        string $firstName,
        string $lastName,
        string $email,
        ?string $phone = null,
        ?int $crmCompanyId = null,
        array $cleanData = [],
        ?int $shopContactId = null
    ): ?int {
        $crmContactsTable = AppTier::workspace()->moduleTable('contacts');
        $mapped = $this->resolveMappedCrmId('cms_contacts', $shopContactId, $crmContactsTable, 'contacts');
        if ($mapped !== null) {
            $this->pdoStore?->linkCompanyAndContact($crmCompanyId, $mapped);
            return $mapped;
        }

        $normEmail = self::normalizeEmail($email);
        if ($normEmail === '') {
            return null;
        }

        $sanitized = self::stripSensitiveKeys($cleanData);
        $crmId = $this->pdoStore !== null && $this->pdoStore->canResolveContacts()
            ? $this->pdoStore->resolveOrCreateContact(
                $firstName,
                $lastName,
                $normEmail,
                $phone,
                $crmCompanyId,
                $sanitized
            )
            : $this->remoteClient?->resolveOrCreateContact(
                $firstName,
                $lastName,
                $normEmail,
                $phone,
                $crmCompanyId,
                $this->resolveDefaultOwnerId(),
                $sanitized
            );

        if ($crmId !== null) {
            $this->pdoStore?->linkCompanyAndContact($crmCompanyId, $crmId);
            if ($shopContactId !== null && $shopContactId > 0) {
                $this->persistMapping('cms_contacts', $shopContactId, 'contacts', $crmId);
            }
        }

        return $crmId;
    }

    private function resolveMappedCrmId(
        string $shopModule,
        ?int $shopRecordId,
        string $crmTable,
        string $crmModule
    ): ?int {
        if ($shopRecordId === null || $shopRecordId <= 0 || $this->identityMap === null) {
            return null;
        }
        $mapped = $this->identityMap->resolveTargetId('cms', $shopModule, $shopRecordId, 'workspace', $crmModule);
        $valid = $mapped !== null && $mapped > 0
            && ($this->pdoStore === null || $this->pdoStore->recordExists($crmTable, $mapped));

        return $valid ? $mapped : null;
    }

    private function persistMapping(string $shopModule, int $shopId, string $crmModule, int $crmId): void
    {
        if ($this->identityMap === null || $shopId <= 0 || $crmId <= 0) {
            return;
        }
        $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
            profileId: $this->defaultProfileId,
            sourceTier: 'cms',
            sourceModule: $shopModule,
            sourceRecordId: $shopId,
            targetTier: 'workspace',
            targetModule: $crmModule,
            targetRecordId: $crmId,
        ));
    }
}
