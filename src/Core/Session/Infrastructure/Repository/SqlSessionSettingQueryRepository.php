<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Session\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Session\Domain\Repository\SessionSettingQueryRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of `SessionSettingQueryRepositoryInterface` scoped strictly to `{prefix}core_settings_records`.
 *
 * @package App\Core\Session\Infrastructure\Repository
 */
final readonly class SqlSessionSettingQueryRepository implements SessionSettingQueryRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function findPositiveTierSettingInt(string $prefix, string $key): int
    {
        $normPrefix = rtrim(strtolower(trim($prefix)), '_') . '_';
        $table = SqlIdentifierValidator::assertIdentifier($normPrefix . 'core_settings_records');
        $cols = SqlModuleCatalogReader::isRealDriver($this->pdo)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if (!isset($cols['setting_key'], $cols['setting_value'])) {
            return 0;
        }

        $where = isset($cols['special_access'])
            ? '`setting_key` = :k AND `special_access` = 1'
            : '`setting_key` = :k';
        $quotedTable = SqlIdentifierValidator::quote($table);

        try {
            $stmt = $this->pdo->prepare("SELECT `setting_value` FROM {$quotedTable} WHERE {$where} LIMIT 1");
            $stmt->execute([':k' => $key]);
            $val = $stmt->fetchColumn();
            $stmt->closeCursor();
            $trimmed = $val !== false ? trim((string) $val) : '';

            return (is_numeric($trimmed) && (int) $trimmed > 0) ? (int) $trimmed : 0;
        } catch (PDOException $e) {
            error_log('[SqlSessionSettingQueryRepository] Direct tier setting read failed: ' . $e->getMessage());

            return 0;
        }
    }
}
