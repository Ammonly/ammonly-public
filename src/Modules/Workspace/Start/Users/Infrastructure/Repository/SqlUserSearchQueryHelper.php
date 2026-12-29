<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Cohesive query helper handling user autocomplete, batch ID lookup, and active user listings.
 *
 * @package App\Modules\Workspace\Start\Users\Infrastructure\Repository
 */
final readonly class SqlUserSearchQueryHelper
{
    private const string USER_LABEL_FORMAT = '%s (%s)';

    private string $quotedUsersTable;

    public function __construct(
        private PDO $pdo,
        private AppTier $tier,
        private string $usersTable
    ) {
        $this->quotedUsersTable = SqlIdentifierValidator::quote($this->usersTable);
    }

    /**
     * Searches active users by username or email for autocomplete selectors.
     *
     * @return list<array<string, mixed>>
     */
    public function searchAutocomplete(string $query, int $limit = 10): array
    {
        $superCol = SqlUserColumnCapabilityInspector::projectSuperuserColumn(
            $this->pdo,
            $this->tier,
            $this->usersTable
        );
        $aiCol = SqlUserColumnCapabilityInspector::projectAiAgentColumn($this->pdo, $this->usersTable);
        $likeEsc = SqlParameterSanitizer::likeEscapeClause($this->pdo);
        $sql = "SELECT `id`, `username`, `email`, {$superCol}, {$aiCol} FROM {$this->quotedUsersTable} "
            . "WHERE (`username` LIKE :uq{$likeEsc} OR `email` LIKE :eq{$likeEsc}) "
            . "AND `status` = 'active' AND `special_access` = 1 "
            . 'ORDER BY `username` ASC LIMIT :limit';

        $escaped = SqlParameterSanitizer::escapeLikeWildcards(trim($query));
        $likePattern = '%' . $escaped . '%';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':uq', $likePattern);
        $stmt->bindValue(':eq', $likePattern);
        $stmt->bindValue(':limit', max(1, min(50, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array{id: int|string, username: string, email: string, is_superuser?: int|bool}> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return array_map(fn(array $row): array => $this->mapUserResultRow($row, true), $rows);
    }

    /**
     * Loads active users matching the provided numeric identifiers.
     *
     * @param array<int, int> $ids
     * @return list<array<string, mixed>>
     */
    public function findUsersByIds(array $ids): array
    {
        $filteredIds = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn(int $id): bool => $id > 0
        )));
        if ($filteredIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($filteredIds), '?'));
        $superCol = SqlUserColumnCapabilityInspector::projectSuperuserColumn(
            $this->pdo,
            $this->tier,
            $this->usersTable
        );
        $aiCol = SqlUserColumnCapabilityInspector::projectAiAgentColumn($this->pdo, $this->usersTable);
        $sql = "SELECT `id`, `username`, `email`, {$superCol}, {$aiCol} FROM {$this->quotedUsersTable} "
            . "WHERE `id` IN ({$placeholders}) AND `status` = 'active' AND `special_access` = 1 "
            . 'ORDER BY `username` ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($filteredIds);

        /** @var list<array{id: int|string, username: string, email: string, is_superuser?: int|bool}> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return array_map(fn(array $row): array => $this->mapUserResultRow($row, false), $rows);
    }

    /**
     * Lists active users bounded by the configured maximum limit.
     *
     * @return list<array<string, mixed>>
     */
    public function getActiveUsers(int $limit = 200): array
    {
        $superCol = SqlUserColumnCapabilityInspector::projectSuperuserColumn(
            $this->pdo,
            $this->tier,
            $this->usersTable
        );
        $aiCol = SqlUserColumnCapabilityInspector::projectAiAgentColumn($this->pdo, $this->usersTable);
        $sql = "SELECT `id`, `username`, `email`, {$superCol}, {$aiCol} FROM {$this->quotedUsersTable} "
            . "WHERE `status` = 'active' AND `special_access` = 1 "
            . 'ORDER BY `username` ASC LIMIT :limit';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':limit', max(1, min(500, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array{id: int|string, username: string, email: string, is_superuser?: int|bool}> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return array_map(fn(array $row): array => $this->mapUserResultRow($row, false), $rows);
    }

    /**
     * Resolves the assigned permission profile name from same-tier `{prefix}mod_profiles_records`.
     */
    public function resolveProfileName(?int $profileId): ?string
    {
        if ($profileId === null || $profileId <= 0) {
            return null;
        }
        $table = SqlIdentifierValidator::quote($this->tier->prefix() . 'mod_profiles_records');
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `name` FROM {$table} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
            );
            $stmt->execute([':id' => $profileId]);
            $name = $stmt->fetchColumn();
            $stmt->closeCursor();

            return is_string($name) && trim($name) !== '' ? trim($name) : null;
        } catch (PDOException $e) {
            error_log('[SqlUserSearchQueryHelper] Profile lookup skipped: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function mapUserResultRow(array $row, bool $includeGroup): array
    {
        $id = (int) $row['id'];
        $username = (string) $row['username'];
        $email = (string) $row['email'];
        $isSuper = isset($row['is_superuser']) && (bool) $row['is_superuser'];
        $res = [
            'id'           => $id,
            'username'     => $username,
            'email'        => $email,
            'is_superuser' => $isSuper,
            'is_ai_agent'  => !empty($row['is_ai_agent']),
            'label'        => sprintf(self::USER_LABEL_FORMAT, $username, $email),
        ];
        if ($includeGroup) {
            $res['group'] = 'Users';
        }

        return $res;
    }
}
