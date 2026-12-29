<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Domain\Model\User;
use PDO;
use PDOException;

/**
 * Reads everything the per-request session validation needs about a user in one statement.
 *
 * Session validation runs on every authenticated request and must see a deactivated account, a changed password
 * or a changed organization scope immediately, so it is not cached. It used to read the user row and then the
 * organization columns of the same row with the structure memberships in a second statement; this reader selects
 * both together.
 *
 * @package App\Modules\Workspace\Start\Users\Infrastructure\Repository
 */
final readonly class SqlSessionSubjectReader
{
    /** @var list<string> Authoritative CBAC and organization isolation attributes. */
    public const array ORG_SCOPE_COLUMNS = ['access_id', 'company_id', 'structure_id', 'parent_id'];
    private const string STRUCTURE_IDS_ALIAS = '_structure_ids';
    private const string PROFILE_COLUMN = 'profile_id';

    /** True when the repository reads the users table of the tier on the given connection. */
    public function supports(SqlUserRepository $users, PDO $pdo, AppTier $tier): bool
    {
        [$repositoryPdo, $usersTable] = $users->sessionSubjectSource();

        return $repositoryPdo === $pdo && $usersTable === $tier->usersTable();
    }

    /**
     * @return array{0: User, 1: array<string, mixed>}|null The active user with its organization attributes,
     *                                                     or null when there is no such active user.
     * @throws PDOException When the statement fails; the caller decides how to degrade.
     */
    public function find(SqlUserRepository $users, int $userId, AppTier $tier): ?array
    {
        [$pdo, $usersTable, $userColumns] = $users->sessionSubjectSource();
        $orgColumns = $this->availableOrgColumns($pdo, $usersTable);
        $stmt = $pdo->prepare(
            'SELECT ' . $userColumns . ', ' . implode(', ', $this->orgProjection($pdo, $tier, $orgColumns))
            . ' FROM ' . SqlIdentifierValidator::quote($usersTable) . ' AS `u` '
            . "WHERE `u`.`id` = :id AND `u`.`status` = 'active' AND `u`.`special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? [$users->hydrateUserRow($row), $this->extractOrgAttributes($row, $orgColumns)] : null;
    }

    /**
     * Organization attributes alone, for callers whose user comes from another repository.
     *
     * @return array<string, mixed>
     */
    public function findOrgAttributes(PDO $pdo, int $userId, AppTier $tier): array
    {
        try {
            $orgColumns = $this->availableOrgColumns($pdo, $tier->usersTable());
            $stmt = $pdo->prepare(
                'SELECT ' . implode(', ', $this->orgProjection($pdo, $tier, $orgColumns)) . ' FROM '
                . SqlIdentifierValidator::quote($tier->usersTable()) . ' AS `u` WHERE `u`.`id` = :id LIMIT 1'
            );
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($row) ? $this->extractOrgAttributes($row, $orgColumns) : [];
        } catch (PDOException $e) {
            error_log('[SqlSessionSubjectReader] Org attribute refresh skipped: ' . $e->getMessage());

            return [];
        }
    }

    /** @return list<string> */
    private function availableOrgColumns(PDO $pdo, string $usersTable): array
    {
        return array_values(array_intersect(
            [...self::ORG_SCOPE_COLUMNS, self::PROFILE_COLUMN],
            array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $usersTable))
        ));
    }

    /**
     * @param list<string> $orgColumns
     * @return list<string>
     */
    private function orgProjection(PDO $pdo, AppTier $tier, array $orgColumns): array
    {
        $select = array_map(
            static fn(string $col): string => '`u`.' . SqlIdentifierValidator::quote($col),
            $orgColumns
        );
        $relTable = $tier->prefix() . 'rel_users_structure';
        $select[] = SqlTableSchemaHelper::tableExists($pdo, $relTable)
            ? '(SELECT GROUP_CONCAT(`s`.`structure_id`) FROM ' . SqlIdentifierValidator::quote($relTable)
                . ' AS `s` WHERE `s`.`user_id` = `u`.`id`) AS `' . self::STRUCTURE_IDS_ALIAS . '`'
            : 'NULL AS `' . self::STRUCTURE_IDS_ALIAS . '`';

        return $select;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $orgColumns
     * @return array<string, mixed>
     */
    private function extractOrgAttributes(array $row, array $orgColumns): array
    {
        $attrs = array_intersect_key($row, array_flip($orgColumns));
        $csv = (string) ($row[self::STRUCTURE_IDS_ALIAS] ?? '');
        $attrs['structure_ids'] = $csv === '' ? [] : array_map('intval', explode(',', $csv));

        return $attrs;
    }
}
