<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Schema;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;

/**
 * The one definition of the index that answers the record-access scope of the list views.
 *
 * A list request of a user who is not a superuser counts the records per status inside the scope "status is
 * visible and I own the record or co-own it". With only single-column indexes the database reads every visible
 * row of the table to evaluate the owner; an index over (status, owner, id) answers the count from the index
 * alone. Measured on one million rows: 5.5 s without it, 0.25 s with it.
 *
 * The rule is the same for every table of every tier: a table with these three columns is a record table.
 * Code that creates a record table takes the key clause from here; the installer and the updater add the index
 * to tables that lack it.
 *
 * @package App\Core\Engine\Infrastructure\Schema
 */
final readonly class RecordScopeIndex
{
    /** @var list<string> The status first, then the owner, then the key the co-owner lookup joins on. */
    public const array COLUMNS = ['special_access', 'owner', 'id'];
    private const string NAME_PREFIX = 'idx_scope_';

    public static function name(string $tableName): string
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');

        return self::NAME_PREFIX . substr(hash('sha256', $safeTable), 0, 12);
    }

    /** The key clause for CREATE TABLE and ALTER TABLE ... ADD. */
    public static function keyDefinition(string $tableName): string
    {
        return sprintf(
            'KEY %s (%s)',
            SqlIdentifierValidator::quote(self::name($tableName)),
            implode(', ', array_map(SqlIdentifierValidator::quote(...), self::COLUMNS))
        );
    }

    /** @param array<string, bool> $columns Lower-cased column names of a table. */
    public static function appliesTo(array $columns): bool
    {
        return array_diff_key(array_flip(self::COLUMNS), $columns) === [];
    }

    /** @param array<string, list<string>> $tableIndexes Index columns in index order, by index name. */
    public static function isProvidedBy(array $tableIndexes): bool
    {
        foreach ($tableIndexes as $indexColumns) {
            if (array_slice($indexColumns, 0, count(self::COLUMNS)) === self::COLUMNS) {
                return true;
            }
        }

        return false;
    }
}
