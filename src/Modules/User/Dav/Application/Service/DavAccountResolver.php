<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dav\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Dav\Domain\Model\DavAccount;
use PDO;
use Exception;

/**
 * DAV Account Resolver Application Service across tiers (p_, t_, c_).
 *
 * Resolves user credentials and CalDAV/CardDAV collection parameters from system user records.
 *
 * @package App\Modules\Dav\Application\Service
 */
final readonly class DavAccountResolver
{
    private const string DEFAULT_BASE_URL = '';

    private string $tablePrefix;

    /**
     * DavAccountResolver constructor.
     *
     * @param PDO         $pdo           PDO database connection.
     * @param string|null $tablePrefix   Optional database table prefix (resolves dynamically if null).
     * @param string      $baseUrl       Base DAV endpoint URL.
     * @param string      $defaultSecret Default mailbox authentication credential fallback.
     */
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
     *
     * @param int $userId Local CRM user ID.
     * @return DavAccount|null DavAccount object or null if user has no DAV account.
     */
    public function resolveByUserId(int $userId): ?DavAccount
    {
        $tier = AppTier::tryFromPrefix($this->tablePrefix);
        if (
            $tier !== null
            && !\App\Core\Tier\Application\Policy\TierAccessPolicy::hasCapability($tier, 'dav')
        ) {
            return null;
        }

        $davEmail = $this->fetchUserDavEmail($userId);
        if ($davEmail === null) {
            return null;
        }

        return new DavAccount($userId, $davEmail, $this->resolveCredential(), $this->baseUrl);
    }

    private function fetchUserDavEmail(int $userId): ?string
    {
        $table = $this->tablePrefix . 'mod_users_records';
        $quotedTable = \App\Core\Database\Security\SqlIdentifierValidator::quote($table);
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
            'SELECT `id`, `email`, `dav_account`, `has_dav_account` FROM %s WHERE `id` = :id%s%s%s LIMIT 1',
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

            $davEmail = (string) ($row['dav_account'] ?: $row['email']);
            return $davEmail !== '' ? $davEmail : null;
        } catch (Exception $e) {
            error_log('[DavAccountResolver] resolveByUserId failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Retrieves all active users configured with an active DAV synchronization account.
     *
     * @return array<int, DavAccount> List of active DavAccount profiles.
     */
    public function listActiveAccounts(): array
    {
        $tier = AppTier::tryFromPrefix($this->tablePrefix);
        if (
            $tier !== null
            && !\App\Core\Tier\Application\Policy\TierAccessPolicy::hasCapability($tier, 'dav')
        ) {
            return [];
        }

        $rawTable = $this->tablePrefix . 'mod_users_records';
        $table = \App\Core\Database\Security\SqlIdentifierValidator::quote($rawTable);
        $aiFilter = SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'is_ai_agent')
            ? ' AND `is_ai_agent` = 0'
            : '';
        $sql = sprintf(
            "SELECT `id`, `email`, `dav_account` FROM %s "
            . "WHERE `status` = 'active' AND `special_access` = 1 AND `has_dav_account` = 1%s",
            $table,
            $aiFilter
        );

        try {
            $stmt = $this->pdo->query($sql);
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

            $accounts = [];
            foreach ($rows as $row) {
                $userId = (int) $row['id'];
                $email = (string) ($row['dav_account'] ?: $row['email']);
                if ($email !== '') {
                    $accounts[] = new DavAccount($userId, $email, $this->resolveCredential(), $this->baseUrl);
                }
            }

            return $accounts;
        } catch (Exception $e) {
            error_log('[DavAccountResolver] listActiveAccounts failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Resolves fallback mailbox credential from property or environment.
     *
     * @return string Credential string.
     */
    private function resolveCredential(): string
    {
        if ($this->defaultSecret !== '') {
            return $this->defaultSecret;
        }

        $envSecret = getenv('DAV_MAILBOX_SECRET');
        if (is_string($envSecret) && $envSecret !== '') {
            return $envSecret;
        }

        return '';
    }
}
