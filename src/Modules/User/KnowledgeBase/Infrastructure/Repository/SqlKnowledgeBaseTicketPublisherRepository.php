<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\KnowledgeBase\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Infrastructure SQL repository for publishing Knowledge Base articles from support tickets
 * and replicating public articles + `#1061` sync identity mappings to the Helpdesk tier.
 */
final readonly class SqlKnowledgeBaseTicketPublisherRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    private static function crmKbTable(): string
    {
        return AppTier::crm()->moduleTable('knowledge_base');
    }

    private static function helpdeskKbTable(): string
    {
        return AppTier::helpdesk()->moduleTable('knowledge_base');
    }

    private static function identityMapTable(): string
    {
        return AppTier::panel()->coreTable('sync_identity_map');
    }

    /** @return array<string, mixed>|null */
    public function fetchSourceTicket(int $ticketId, int $actorTierId): ?array
    {
        $helpdeskTicketsTable = AppTier::helpdesk()->moduleTable('tickets');
        $crmTicketsTable = AppTier::crm()->moduleTable('tickets');
        if ($ticketId <= 0 || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return null;
        }
        $actorTier = AppTier::tryFromTierId($actorTierId);
        $tables = $actorTier?->hasCapability('helpdesk') === true ? [$helpdeskTicketsTable] : [$crmTicketsTable];
        foreach ($tables as $table) {
            $colMap = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
            if ($colMap === []) {
                continue;
            }
            $quotedTable = SqlIdentifierValidator::quote($table);
            $colSql = implode(
                ', ',
                array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), array_keys($colMap))
            );
            $where = isset($colMap['special_access'])
                ? 'WHERE `id` = :id AND `special_access` = 1'
                : 'WHERE `id` = :id';
            $stmt = $this->pdo->prepare("SELECT {$colSql} FROM {$quotedTable} {$where} LIMIT 1");
            $stmt->execute([':id' => $ticketId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return $row;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $values */
    public function insertCrmArticle(array $values): int
    {
        $schemaCols = SqlModuleCatalogReader::isRealDriver($this->pdo)
            ? array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, self::crmKbTable()))
            : [];
        if ($schemaCols === []) {
            throw new InvalidArgumentException('Knowledge Base schema introspection returned no columns.');
        }
        $filtered = array_intersect_key($values, array_flip($schemaCols));
        if ($filtered === []) {
            throw new InvalidArgumentException('No valid Knowledge Base columns provided for insert.');
        }
        $cols = array_map(
            static fn(string $col): string => SqlIdentifierValidator::assertIdentifier($col),
            array_keys($filtered)
        );
        $colSql = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols));
        $valSql = ':' . implode(', :', $cols);
        $params = [];
        foreach ($filtered as $k => $v) {
            $params[":{$k}"] = $v;
        }
        $quotedTable = SqlIdentifierValidator::quote(self::crmKbTable());
        $this->pdo->prepare("INSERT INTO {$quotedTable} ({$colSql}) VALUES ({$valSql})")
            ->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $crmPayload
     * @param list<string>         $copyFields
     */
    public function replicateHelpdeskArticle(
        int $crmArticleId,
        array $crmPayload,
        array $copyFields,
        int $profileId,
        int $helpdeskOwnerId
    ): ?int {
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, self::helpdeskKbTable(), 'article_no')) {
            return null;
        }
        $hdSchemaCols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, self::helpdeskKbTable()));
        $allowedKeys = array_unique([
            ...$copyFields,
            'article_no', 'published_at', 'is_sync_enabled', 'created_by', 'owner', 'special_access',
        ]);
        $row = [];
        foreach ($allowedKeys as $key) {
            $canCopy = $key !== 'internal_notes'
                && array_key_exists($key, $crmPayload)
                && in_array($key, $hdSchemaCols, true);
            if ($canCopy) {
                $row[$key] = $crmPayload[$key];
            }
        }
        $effectiveOwner = max(1, $helpdeskOwnerId);
        if (in_array('created_by', $hdSchemaCols, true)) {
            $row['created_by'] = $effectiveOwner;
        }
        if (in_array('owner', $hdSchemaCols, true)) {
            $row['owner'] = $effectiveOwner;
        }
        if (in_array('special_access', $hdSchemaCols, true)) {
            $row['special_access'] = 1;
        }

        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $insVerb = $isSqlite ? 'INSERT OR REPLACE INTO' : 'INSERT INTO';
        $cols = array_map(
            static fn(string $col): string => SqlIdentifierValidator::assertIdentifier($col),
            array_keys($row)
        );
        $colSql = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols));
        $valSql = ':' . implode(', :', $cols);
        $dupSuffix = $this->buildHelpdeskDuplicateClause($cols, $isSqlite);
        $params = [];
        foreach ($row as $k => $v) {
            $params[":{$k}"] = $v;
        }
        $quotedHdTable = SqlIdentifierValidator::quote(self::helpdeskKbTable());
        $this->pdo->prepare("{$insVerb} {$quotedHdTable} ({$colSql}) VALUES ({$valSql}){$dupSuffix}")
            ->execute($params);

        $hdId = $this->resolveReplicatedHelpdeskId($quotedHdTable, $row['article_no'] ?? null);
        if ($hdId > 0) {
            $this->upsertIdentityMapping($profileId, $crmArticleId, $hdId, $isSqlite);
        }

        return $hdId > 0 ? $hdId : null;
    }

    /** @param list<string> $cols */
    private function buildHelpdeskDuplicateClause(array $cols, bool $isSqlite): string
    {
        if ($isSqlite) {
            return '';
        }
        $updatable = array_values(array_diff($cols, ['article_no', 'created_by', 'owner']));
        $dupParts = array_map(
            static fn(string $c): string => SqlIdentifierValidator::quote($c) . ' = VALUES('
                . SqlIdentifierValidator::quote($c) . ')',
            $updatable
        );
        $dupParts[] = '`id` = LAST_INSERT_ID(`id`)';

        return ' ON DUPLICATE KEY UPDATE ' . implode(', ', $dupParts);
    }

    private function resolveReplicatedHelpdeskId(string $quotedHdTable, mixed $articleNo): int
    {
        $hdId = (int) $this->pdo->lastInsertId();
        if ($hdId <= 0 && is_string($articleNo) && $articleNo !== '') {
            $lookup = $this->pdo->prepare("SELECT `id` FROM {$quotedHdTable} WHERE `article_no` = :ano LIMIT 1");
            $lookup->execute([':ano' => $articleNo]);
            $hdId = (int) $lookup->fetchColumn();
        }

        return $hdId;
    }

    private function upsertIdentityMapping(int $profileId, int $crmId, int $helpdeskId, bool $isSqlite): void
    {
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, self::identityMapTable(), 'source_module')) {
            return;
        }
        $verb = $isSqlite ? 'INSERT OR REPLACE INTO' : 'INSERT INTO';
        $dup = $isSqlite ? '' : ' ON DUPLICATE KEY UPDATE `target_record_id` = VALUES(`target_record_id`)';
        $sql = "{$verb} `" . self::identityMapTable() . '` '
            . '(`profile_id`, `source_tier`, `source_module`, `source_record_id`, '
            . '`target_tier`, `target_module`, `target_record_id`) '
            . "VALUES (:pid, 'crm', 'knowledge_base', :sid, 'helpdesk', 'knowledge_base', :tid){$dup}";
        $this->pdo->prepare($sql)->execute([
            ':pid' => max(1, $profileId),
            ':sid' => $crmId,
            ':tid' => $helpdeskId,
        ]);
    }
}
