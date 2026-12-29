<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Session\Infrastructure\Handler\SessionLifecycleArchiver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Handles tier-isolated database operations for active user sessions (`p_`/`h_`/`c_`/`s_`).
 */
final readonly class SqlUserSessionRepository
{
    private string $tablePrefix;
    private string $sessionsTableName;
    private string $quotedSessionsTable;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolvedPrefix);
        if ($tier === null) {
            throw new InvalidArgumentException(sprintf('Invalid session table prefix "%s".', $resolvedPrefix));
        }

        $this->tablePrefix = $tier->prefix();
        $this->sessionsTableName = $this->tablePrefix . 'mod_user_sessions';
        $this->quotedSessionsTable = SqlIdentifierValidator::quote($this->sessionsTableName);
    }

    public function forPrefix(string $prefix): self
    {
        return new self($this->pdo, $prefix);
    }

    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, $tier->prefix());
    }

    /**
     * Retrieves active user sessions.
     *
     * @param int $userId Target user ID.
     * @return list<array<string, mixed>> Active sessions array.
     */
    public function getUserActiveSessions(int $userId): array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->sessionsTableName);
        $activeClause = isset($cols['ended_at']) ? 'AND `ended_at` IS NULL ' : '';
        $optCols = array_values(array_filter(
            ['device_type', 'browser_family', 'os_family', 'country_code', 'auth_method'],
            static fn(string $c): bool => isset($cols[$c])
        ));
        $extraSelect = $optCols !== [] ? ', `' . implode('`, `', $optCols) . '`' : '';
        [$holderWhere, $holderParams] = \App\Core\Session\Infrastructure\Handler\SessionImpersonationLink::holderClause(
            $this->pdo,
            $this->sessionsTableName,
            $userId
        );
        $sql = 'SELECT `id`, `session`, `ip_address`, `user_agent`, `last_activity`, `created_at`'
            . $extraSelect . " FROM {$this->quotedSessionsTable} "
            . "WHERE {$holderWhere} AND `special_access` = 1 {$activeClause}ORDER BY `last_activity` DESC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($holderParams);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map([$this, 'hydrateActiveSessionItem'], $rows);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateActiveSessionItem(array $row): array
    {
        $item = [
            'id'            => (int) $row['id'],
            'session'       => (string) $row['session'],
            'ip_address'    => isset($row['ip_address']) ? (string) $row['ip_address'] : null,
            'user_agent'    => isset($row['user_agent']) ? (string) $row['user_agent'] : null,
            'last_activity' => (int) $row['last_activity'],
            'created_at'    => (string) $row['created_at'],
        ];
        foreach (['device_type', 'browser_family', 'os_family', 'country_code', 'auth_method'] as $opt) {
            if (array_key_exists($opt, $row)) {
                $item[$opt] = $row[$opt] !== null ? (string) $row[$opt] : null;
            }
        }

        return $item;
    }

    /**
     * Revokes a specific session.
     */
    public function revokeUserSession(int $userId, int $sessionId): bool
    {
        $count = SessionLifecycleArchiver::archiveUserSessions(
            $this->pdo,
            $this->sessionsTableName,
            $userId,
            'revoked',
            $sessionId
        );

        return $count > 0;
    }

    /**
     * Revokes all sessions except the current one within the active tier per OWASP ASVS V3.4.1.
     */
    public function revokeOtherUserSessions(
        int $userId,
        string $currentSessionToken,
        bool $acrossAllTiers = false
    ): int {
        unset($acrossAllTiers);

        try {
            return SessionLifecycleArchiver::archiveUserSessions(
                $this->pdo,
                $this->sessionsTableName,
                $userId,
                'revoked',
                null,
                $currentSessionToken
            );
        } catch (Exception $e) {
            error_log(sprintf(
                '[SqlUserSessionRepository] revokeOther error on %s: %s',
                $this->sessionsTableName,
                $e->getMessage()
            ));

            return 0;
        }
    }

    /**
     * Revokes all active sessions for a user in the active tier per OWASP ASVS V3.4.1 / V3.4.4.
     */
    public function revokeAllUserSessions(int $userId, bool $acrossAllTiers = false): int
    {
        unset($acrossAllTiers);

        return $this->deleteFromTable($this->sessionsTableName, $userId);
    }

    /**
     * Safely executes archival/deletion of user sessions from a validated table identifier.
     */
    private function deleteFromTable(string $tableName, int $userId): int
    {
        SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');
        try {
            return SessionLifecycleArchiver::archiveUserSessions($this->pdo, $tableName, $userId, 'revoked');
        } catch (Exception $e) {
            error_log(sprintf(
                '[SqlUserSessionRepository] delete error on %s: %s',
                $tableName,
                $e->getMessage()
            ));

            return 0;
        }
    }

    /**
     * Checks whether the given session table exists in the active database.
     */
    public function tableExists(string $tableName): bool
    {
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        try {
            $stmt = $this->pdo->query("SELECT 1 FROM {$quotedTable} LIMIT 1");

            return $stmt !== false;
        } catch (Exception $e) {
            if (!str_contains($e->getMessage(), 'no such table')
                && !str_contains($e->getMessage(), "doesn't exist")) {
                error_log(sprintf(
                    '[SqlUserSessionRepository] tableExists: %s - %s',
                    $tableName,
                    $e->getMessage()
                ));
            }

            return false;
        }
    }
}
