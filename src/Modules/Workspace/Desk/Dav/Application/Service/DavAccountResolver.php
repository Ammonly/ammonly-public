<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Dav\Domain\Model\DavAccount;
use App\Modules\Workspace\Desk\Dav\Domain\Repository\DavAccountAndQueueRepositoryInterface;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Repository\SqlDavAccountAndQueueRepository;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\MailboxSecretCipher;
use Exception;
use PDO;

/**
 * DAV Account Resolver Application Service across tiers.
 *
 * Resolves per-user CalDAV/CardDAV principals and encrypted mailbox credentials
 * when the `caldav_carddav` integration is active, without shared global secrets
 * or fallback to user-editable `users.email`.
 */
final readonly class DavAccountResolver
{
    private const string DEFAULT_BASE_URL = '';
    private const string INTEGRATION_DRIVER = 'caldav_carddav';

    private string $tablePrefix;
    private DavAccountAndQueueRepositoryInterface $repository;

    public function __construct(
        PDO|DavAccountAndQueueRepositoryInterface $source,
        ?string $tablePrefix = null,
        private string $baseUrl = self::DEFAULT_BASE_URL,
        private string $defaultSecret = '',
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = $source instanceof DavAccountAndQueueRepositoryInterface
            ? $source
            : new SqlDavAccountAndQueueRepository($source, $this->tablePrefix);
    }

    /**
     * Resolves a DavAccount for a given user ID.
     */
    public function resolveByUserId(int $userId): ?DavAccount
    {
        $effectiveBaseUrl = $this->isDavAllowedOnActiveTier() ? $this->resolveEffectiveBaseUrl() : '';
        $davAccount = $effectiveBaseUrl !== '' ? $this->repository->findExplicitUserDavAccount($userId) : null;

        return $davAccount !== null
            ? $this->buildAccountForUser($userId, $davAccount, $effectiveBaseUrl)
            : null;
    }

    /**
     * Resolves the configured CalDAV/CardDAV server hostname for onboarding profile generation.
     */
    public function resolveConfiguredHost(): string
    {
        $url = $this->resolveEffectiveBaseUrl();
        $host = $url !== '' ? parse_url($url, PHP_URL_HOST) : null;

        return is_string($host) ? $host : '';
    }

    /**
     * Retrieves all active users configured with an active DAV synchronization account.
     *
     * @return array<int, DavAccount>
     */
    public function listActiveAccounts(): array
    {
        $effectiveBaseUrl = $this->isDavAllowedOnActiveTier() ? $this->resolveEffectiveBaseUrl() : '';
        if ($effectiveBaseUrl === '') {
            return [];
        }

        $accounts = [];
        foreach ($this->repository->listActiveDavUserRows() as $row) {
            $account = $this->buildAccountForUser($row['id'], $row['dav_account'], $effectiveBaseUrl);
            if ($account !== null) {
                $accounts[] = $account;
            }
        }

        return $accounts;
    }

    private function isDavAllowedOnActiveTier(): bool
    {
        $tier = AppTier::tryFromPrefix($this->tablePrefix);

        return $tier === null || TierAccessPolicy::hasCapability($tier, 'dav');
    }

    private function resolveEffectiveBaseUrl(): string
    {
        $configured = trim($this->baseUrl);
        if ($configured !== '') {
            return $configured;
        }

        return $this->repository->findActiveIntegrationApiUrl(self::INTEGRATION_DRIVER);
    }

    private function buildAccountForUser(int $userId, string $explicitDavAccount, string $effectiveBaseUrl): ?DavAccount
    {
        $lookup = $this->repository->findOwnedMailboxCipherLookup($userId, $explicitDavAccount);
        if ($lookup['has_mailbox_schema']) {
            $mailboxAuth = $this->decryptOwnedMailboxRow($lookup['row']);
            if ($mailboxAuth !== null) {
                return new DavAccount($userId, $mailboxAuth['principal'], $mailboxAuth['password'], $effectiveBaseUrl);
            }
            if ($this->defaultSecret === '') {
                return null;
            }
        }

        return $explicitDavAccount !== ''
            ? new DavAccount($userId, $explicitDavAccount, $this->defaultSecret, $effectiveBaseUrl)
            : null;
    }

    /**
     * @param array{id: int, email: string, password: string}|null $row
     * @return array{principal: string, password: string}|null
     */
    private function decryptOwnedMailboxRow(?array $row): ?array
    {
        if ($row === null || $row['email'] === '' || $row['password'] === '') {
            return null;
        }

        try {
            $decrypted = MailboxSecretCipher::decrypt(
                new AesGcmEncryptionService(),
                $row['password'],
                $this->tablePrefix,
                $row['id']
            );

            return $decrypted !== '' ? ['principal' => $row['email'], 'password' => $decrypted] : null;
        } catch (EncryptionException | Exception) {
            return null;
        }
    }
}
