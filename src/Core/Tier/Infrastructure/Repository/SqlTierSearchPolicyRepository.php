<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Repository\TierSearchPolicyRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation of `TierSearchPolicyRepositoryInterface` reading and mutating
 * `<prefix>core_tiers.is_search_indexable` with fail-closed `special_access = 1` enforcement.
 *
 * @package App\Core\Tier\Infrastructure\Repository
 */
final readonly class SqlTierSearchPolicyRepository implements TierSearchPolicyRepositoryInterface
{
    public function __construct(private ?PDO $pdo = null)
    {
    }

    /** {@inheritdoc} */
    public function readTierSearchIndexingFlag(AppTier $tier): ?bool
    {
        if (!$this->pdo instanceof PDO) {
            return null;
        }
        $tableName = $tier->prefix() . 'core_tiers';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        if ($cols !== [] && !isset($cols['is_search_indexable'])) {
            return false;
        }

        $result = null;
        try {
            $quoted = SqlIdentifierValidator::quote($tableName);
            $stmt = $this->pdo->prepare(
                "SELECT `is_search_indexable`, `special_access` FROM {$quoted} WHERE `id` = :id LIMIT 1"
            );
            $row = ($stmt !== false && $stmt->execute([':id' => $tier->tierId()]))
                ? $stmt->fetch(PDO::FETCH_ASSOC)
                : false;
            $result = is_array($row)
                ? (((int) ($row['special_access'] ?? 1)) === 1
                    && ((int) ($row['is_search_indexable'] ?? 0)) === 1)
                : null;
        } catch (Exception $e) {
            error_log('[SqlTierSearchPolicyRepository] Flag lookup failed: ' . $e->getMessage());
        }

        return $result;
    }

    /** {@inheritdoc} */
    public function writeTierSearchIndexingFlag(AppTier $tier, bool $isSearchIndexable): void
    {
        if (!$this->pdo instanceof PDO) {
            return;
        }
        $flag = $isSearchIndexable ? 1 : 0;
        $tables = array_values(array_unique([AppTier::controlPlaneTiersTable(), $tier->coreTable('tiers')]));
        foreach ($tables as $table) {
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
            if ($cols === [] || !isset($cols['is_search_indexable'])) {
                continue;
            }
            $quoted = SqlIdentifierValidator::quote($table);
            $stmt = $this->pdo->prepare(
                "UPDATE {$quoted} SET `is_search_indexable` = :flag WHERE `id` = :id"
            );
            if ($stmt !== false) {
                $stmt->execute([':flag' => $flag, ':id' => $tier->tierId()]);
            }
        }
    }
}
