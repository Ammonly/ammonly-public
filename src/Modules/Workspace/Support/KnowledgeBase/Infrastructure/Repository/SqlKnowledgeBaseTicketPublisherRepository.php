<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\KnowledgeBase\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Infrastructure SQL repository for publishing Knowledge Base articles from Workspace support tickets.
 */
final readonly class SqlKnowledgeBaseTicketPublisherRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    private function defaultKbTable(): string
    {
        $defaultTier = array_find(
            AppTier::cases(),
            static fn(AppTier $t): bool => !$t->isControlPlane() && $t->hasCapability('workspace')
        );

        return (new TierPrefixResolver($defaultTier, $this->pdo))->resolveTier()->moduleTable('knowledge_base');
    }

    /** @return array<string, mixed>|null */
    public function fetchSourceTicket(int $ticketId, int $actorTierId): ?array
    {
        if ($ticketId <= 0 || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return null;
        }
        $defaultTier = array_find(
            AppTier::cases(),
            static fn(AppTier $t): bool => !$t->isControlPlane() && $t->hasCapability('workspace')
        );
        $fallbackTier = (new TierPrefixResolver($defaultTier, $this->pdo))->resolveTier();
        $actorTier = AppTier::tryFromTierId($actorTierId);
        $table = ($actorTier ?? $fallbackTier)->moduleTable('tickets');
        $colMap = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($colMap === [] && $table !== $fallbackTier->moduleTable('tickets')) {
            $table = $fallbackTier->moduleTable('tickets');
            $colMap = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        }
        if ($colMap === []) {
            return null;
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

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $values */
    public function insertCrmArticle(array $values, ?string $targetTable = null): int
    {
        $kbTable = ($targetTable !== null && $targetTable !== '') ? $targetTable : $this->defaultKbTable();
        $schemaCols = SqlModuleCatalogReader::isRealDriver($this->pdo)
            ? array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $kbTable))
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
        $quotedTable = SqlIdentifierValidator::quote($kbTable);
        $this->pdo->prepare("INSERT INTO {$quotedTable} ({$colSql}) VALUES ({$valSql})")
            ->execute($params);

        return (int) $this->pdo->lastInsertId();
    }
}
