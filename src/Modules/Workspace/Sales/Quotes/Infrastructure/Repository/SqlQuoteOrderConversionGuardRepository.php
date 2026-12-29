<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Sales\Quotes\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Workspace\Sales\Quotes\Domain\Repository\QuoteOrderConversionGuardRepositoryInterface;
use PDO;

/**
 * SQL implementation verifying idempotent Quote -> Order conversion state with optional `FOR UPDATE` row locks.
 */
final readonly class SqlQuoteOrderConversionGuardRepository implements QuoteOrderConversionGuardRepositoryInterface
{
    public function __construct(
        private ?PDO $pdo = null,
    ) {
    }

    public function hasExistingConvertedOrder(string $orderTable, int $quoteId): bool
    {
        if (
            $this->pdo === null
            || $orderTable === ''
            || !SqlIdentifierValidator::isValid($orderTable)
            || !SqlModuleCatalogReader::isRealDriver($this->pdo)
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $orderTable, 'quote_id')
        ) {
            return false;
        }

        $where = '`quote_id` = :qid';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $orderTable, 'special_access')) {
            $where .= ' AND `special_access` != 3';
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lockClause = ($this->pdo->inTransaction() && in_array($driver, ['mysql', 'pgsql'], true)) ? ' FOR UPDATE' : '';
        $quotedTable = SqlIdentifierValidator::quote($orderTable);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedTable} WHERE {$where} LIMIT 1{$lockClause}");
        $stmt->execute([':qid' => $quoteId]);

        return $stmt->fetchColumn() !== false;
    }
}
