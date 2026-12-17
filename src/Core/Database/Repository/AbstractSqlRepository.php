<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Database\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Transaction\SqlTransactionManager;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Closure;
use InvalidArgumentException;
use PDO;

/**
 * Central Base SQL Repository enforcing tier-prefixed table resolution, SQL identifier
 * whitelisting, explicit column projections (zero `SELECT *`), `special_access` lifecycle
 * filtering, and savepoint-aware atomic transactions.
 *
 * @package App\Core\Database\Repository
 */
abstract readonly class AbstractSqlRepository
{
    protected string $tablePrefix;

    public function __construct(
        protected PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    /**
     * Resolves and validates an unquoted tier-prefixed table identifier (e.g. `p_mod_cron_records`).
     */
    protected function prefixedTable(string $baseSuffix): string
    {
        return SqlIdentifierValidator::assertIdentifier($this->tablePrefix . $baseSuffix, 'table_name');
    }

    /**
     * Resolves and backtick-quotes a tier-prefixed table identifier (e.g. `` `p_mod_cron_records` ``).
     */
    protected function quotedPrefixedTable(string $baseSuffix): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . $baseSuffix);
    }

    /**
     * Builds an explicit, validated comma-separated SQL projection list (forbidding `*`).
     *
     * @param list<string> $columns
     */
    protected function buildColumnProjection(array $columns, ?string $tableAlias = null): string
    {
        if ($columns === []) {
            throw new InvalidArgumentException('SQL column projection list cannot be empty.');
        }

        $quotedPrefix = ($tableAlias !== null && $tableAlias !== '')
            ? (SqlIdentifierValidator::quote($tableAlias) . '.')
            : '';

        $parts = [];
        foreach ($columns as $column) {
            $parts[] = str_contains($column, '.')
                ? SqlIdentifierValidator::quoteColumn($column)
                : ($quotedPrefix . SqlIdentifierValidator::quote($column));
        }

        return implode(', ', $parts);
    }

    /**
     * Returns canonical `special_access = 1` SQL predicate for available records.
     */
    protected function availableLifecyclePredicate(?string $tableAlias = null): string
    {
        $col = ($tableAlias !== null && $tableAlias !== '')
            ? (SqlIdentifierValidator::quote($tableAlias) . '.`special_access`')
            : '`special_access`';

        return sprintf('%s = %d', $col, SpecialAccess::AVAILABLE);
    }

    /**
     * Executes `$callback` inside a savepoint-aware atomic transaction on `$this->pdo`.
     *
     * @template T
     * @param Closure(PDO): T $callback
     * @return T
     */
    protected function transactional(Closure $callback): mixed
    {
        return SqlTransactionManager::forPdo($this->pdo)->transactional($callback);
    }
}
