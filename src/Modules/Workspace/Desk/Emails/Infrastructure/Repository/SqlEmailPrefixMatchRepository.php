<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * Infrastructure SQL repository resolving business entity records matched by `#34` autonumber
 * prefixes embedded in inbound/outbound email subjects and message bodies.
 */
final readonly class SqlEmailPrefixMatchRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>|null
     */
    public function findRecordByMatchedToken(string $tableName, array $meta, string $matchedToken): ?array
    {
        $isValid = $matchedToken !== ''
            && SqlIdentifierValidator::isValid($tableName)
            && SqlModuleCatalogReader::isRealDriver($this->pdo);
        $schemaCols = $isValid ? array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName)) : [];
        if (!in_array('id', $schemaCols, true)) {
            return null;
        }

        return $this->executeMatchQuery($tableName, $schemaCols, $meta, $matchedToken);
    }

    /**
     * @param list<string>         $schemaCols
     * @param array<string, mixed> $meta
     * @return array<string, mixed>|null
     */
    private function executeMatchQuery(
        string $tableName,
        array $schemaCols,
        array $meta,
        string $matchedToken
    ): ?array {
        $fieldKey = (string) ($meta['field_key'] ?? 'id');
        $titleField = (string) ($meta['title_field'] ?? 'name');
        $matchMode = (string) ($meta['number_match_mode'] ?? 'exact');
        $parentFks = is_array($meta['parent_fk_fields'] ?? null) ? $meta['parent_fk_fields'] : [];

        $wanted = ['id', $fieldKey, $titleField];
        foreach ($parentFks as $colName) {
            if (is_string($colName) && $colName !== '') {
                $wanted[] = $colName;
            }
        }
        $selectCols = array_values(array_unique(array_intersect($wanted, $schemaCols)));
        $colSql = '`' . implode('`, `', $selectCols) . '`';

        try {
            $row = false;
            if ($matchMode === 'title_or_id' && in_array($titleField, $schemaCols, true)) {
                $stmt = $this->pdo->prepare(
                    "SELECT {$colSql} FROM `{$tableName}` WHERE (`{$titleField}` LIKE :patt OR `id` = :id) LIMIT 1"
                );
                $stmt->execute([
                    ':patt' => SqlParameterSanitizer::likeContains($matchedToken),
                    ':id'   => (int) preg_replace('/\D/', '', $matchedToken),
                ]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            } elseif (in_array($fieldKey, $schemaCols, true)) {
                $stmt = $this->pdo->prepare(
                    "SELECT {$colSql} FROM `{$tableName}` WHERE `{$fieldKey}` = :no LIMIT 1"
                );
                $stmt->execute([':no' => strtoupper($matchedToken)]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlEmailPrefixMatchRepository] match query failed: ' . $e->getMessage());

            return null;
        }
    }
}
