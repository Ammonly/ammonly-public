<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dav\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Dav\Domain\Model\DavAccount;
use App\Modules\Mail\Application\Service\Security\MailboxSecretCipher;
use Exception;
use PDO;

/**
 * DAV Account Resolver Application Service across tiers (p_, h_, c_, s_).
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

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        private string $baseUrl = self::DEFAULT_BASE_URL,
        private string $defaultSecret = ''
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Resolves a DavAccount for a given user ID.
     */
    public function resolveByUserId(int $userId): ?DavAccount
    {
        $effectiveBaseUrl = $this->isDavAllowedOnActiveTier() ? $this->resolveEffectiveBaseUrl() : '';
        $davAccount = $effectiveBaseUrl !== '' ? $this->fetchExplicitUserDavAccount($userId) : null;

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

        $rawTable = $this->tablePrefix . 'mod_users_records';
        $table = SqlIdentifierValidator::quote($rawTable);
        $aiFilter = SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'is_ai_agent')
            ? ' AND `is_ai_agent` = 0'
            : '';
        $sql = sprintf(
            "SELECT `id`, `dav_account` FROM %s "
            . "WHERE `status` = 'active' AND `special_access` = 1 AND `has_dav_account` = 1%s",
            $table,
            $aiFilter
        );

        $accounts = [];
        try {
            $stmt = $this->pdo->query($sql);
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

            foreach ($rows as $row) {
                $account = $this->buildAccountForUser(
                    (int) $row['id'],
                    trim((string) ($row['dav_account'] ?? '')),
                    $effectiveBaseUrl
                );
                if ($account !== null) {
                    $accounts[] = $account;
                }
            }
        } catch (Exception $e) {
            error_log('[DavAccountResolver] listActiveAccounts failed: ' . $e->getMessage());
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

        $integTable = $this->tablePrefix . 'mod_integrations_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $integTable, 'driver')) {
            return '';
        }

        $resolvedUrl = '';
        try {
            $quoted = SqlIdentifierValidator::quote($integTable);
            $sql = "SELECT `api_url` FROM {$quoted}
                    WHERE `driver` = :driver AND `status` = 'active' AND `special_access` = 1
                    ORDER BY `id` ASC LIMIT 1";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':driver' => self::INTEGRATION_DRIVER]);
            $url = $stmt->fetchColumn();
            $resolvedUrl = is_string($url) ? trim($url) : '';
        } catch (Exception) {
            $resolvedUrl = '';
        }

        return $resolvedUrl;
    }

    private function fetchExplicitUserDavAccount(int $userId): ?string
    {
        $table = $this->tablePrefix . 'mod_users_records';
        $quotedTable = SqlIdentifierValidator::quote($table);
        $accessSql = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access')
            ? ' AND `special_access` = 1'
            : '';
        $statusSql = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'status')
            ? " AND `status` = 'active'"
            : '';
        $aiSql = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'is_ai_agent')
            ? ' AND `is_ai_agent` = 0'
            : '';
        $sql = sprintf(
            'SELECT `id`, `dav_account`, `has_dav_account` FROM %s WHERE `id` = :id%s%s%s LIMIT 1',
            $quotedTable,
            $accessSql,
            $statusSql,
            $aiSql
        );

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || ((int) ($row['has_dav_account'] ?? 0)) !== 1) {
                return null;
            }

            return trim((string) ($row['dav_account'] ?? ''));
        } catch (Exception $e) {
            error_log('[DavAccountResolver] resolveByUserId failed: ' . $e->getMessage());
            return null;
        }
    }

    private function buildAccountForUser(int $userId, string $explicitDavAccount, string $effectiveBaseUrl): ?DavAccount
    {
        $mailboxTable = $this->tablePrefix . 'mod_user_mailboxes_records';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $mailboxTable, 'owner')) {
            $mailboxAuth = $this->resolveOwnedMailboxCredentials($mailboxTable, $userId, $explicitDavAccount);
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
     * @return array{principal: string, password: string}|null
     */
    private function resolveOwnedMailboxCredentials(
        string $mailboxTable,
        int $userId,
        string $explicitDavAccount
    ): ?array {
        $result = null;
        try {
            $quoted = SqlIdentifierValidator::quote($mailboxTable);
            $params = [':uid' => $userId];
            $accountFilter = '';
            if ($explicitDavAccount !== '') {
                $accountFilter = ' AND `email` = :dav_email';
                $params[':dav_email'] = $explicitDavAccount;
            }
            $sql = "SELECT `id`, `email`, `password` FROM {$quoted}
                    WHERE `owner` = :uid AND `status` = 'active' AND `special_access` = 1{$accountFilter}
                    ORDER BY `id` ASC LIMIT 1";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $principal = is_array($row) ? trim((string) ($row['email'] ?? '')) : '';
            $cipherText = is_array($row) ? (string) ($row['password'] ?? '') : '';
            if ($principal !== '' && $cipherText !== '') {
                $decrypted = MailboxSecretCipher::decrypt(
                    new AesGcmEncryptionService(),
                    $cipherText,
                    $this->tablePrefix,
                    (int) ($row['id'] ?? 0)
                );
                if ($decrypted !== '') {
                    $result = ['principal' => $principal, 'password' => $decrypted];
                }
            }
        } catch (EncryptionException | Exception) {
            $result = null;
        }

        return $result;
    }
}
