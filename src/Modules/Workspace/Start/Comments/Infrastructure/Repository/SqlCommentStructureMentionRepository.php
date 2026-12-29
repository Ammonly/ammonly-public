<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentStructureMentionRepositoryInterface;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Tier-isolated SQL implementation for fetching organizational structure mention candidates.
 *
 * Strictly queries ONLY the active tier's structure table without cross-tier fallback.
 *
 * @package App\Modules\Workspace\Start\Comments\Infrastructure\Repository
 */
final readonly class SqlCommentStructureMentionRepository implements CommentStructureMentionRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
        private ?AppTier $tier = null,
        private ?string $tablePrefix = null,
    ) {
        if ($this->tablePrefix !== null && $this->tablePrefix !== '') {
            $this->assertValidPrefix($this->tablePrefix);
        }
    }

    /** {@inheritdoc} */
    public function searchStructureNodes(string $query, int $limit = 4, ?AppTier $tier = null): array
    {
        $structTable = $this->resolveStructureTable($tier);
        if ($structTable === null) {
            return [];
        }

        return $this->fetchStructureNodes($structTable, $query, $limit);
    }

    private function resolveStructureTable(?AppTier $tierOverride): ?string
    {
        $activeTier = $this->resolveActiveTier($tierOverride);
        $table = $activeTier->moduleTable('structure');
        SqlIdentifierValidator::assertIdentifier($table, 'table');

        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'id')) {
            return null;
        }

        return $table;
    }

    private function resolveActiveTier(?AppTier $tierOverride): AppTier
    {
        $explicitTier = $tierOverride ?? $this->tier;
        if ($explicitTier !== null) {
            return $explicitTier;
        }

        if ($this->tablePrefix !== null && $this->tablePrefix !== '') {
            return $this->assertValidPrefix($this->tablePrefix);
        }

        return (new TierPrefixResolver(pdo: $this->pdo))->resolveTier();
    }

    private function assertValidPrefix(string $prefix): AppTier
    {
        SqlIdentifierValidator::assertIdentifier($prefix . 'mod_structure_records', 'table');
        $resolved = AppTier::tryFromPrefix($prefix);
        if ($resolved === null) {
            throw new InvalidArgumentException(sprintf('Unsupported tier table prefix "%s".', $prefix));
        }

        return $resolved;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchStructureNodes(string $structTable, string $query, int $limit): array
    {
        $safeTable = SqlIdentifierValidator::quote($structTable);
        $structSql = 'SELECT id, name, code, structure_type FROM ' . $safeTable
            . " WHERE status = 'active' AND special_access = 1 ";
        $structParams = [];
        if ($query !== '') {
            $escapeClause = $this->resolveLikeEscapeClause();
            $escaped = SqlParameterSanitizer::escapeLikeWildcards($query);
            $term = '%' . $escaped . '%';
            $structSql .= 'AND (name LIKE :sq_name ' . $escapeClause
                . ' OR code LIKE :sq_code ' . $escapeClause . ') ';
            $structParams[':sq_name'] = $term;
            $structParams[':sq_code'] = $term;
        }
        $structSql .= sprintf('ORDER BY sort_order ASC, name ASC LIMIT %d', max(1, $limit));

        try {
            $stmt = $this->pdo->prepare($structSql);
            $stmt->execute($structParams);

            /** @var array<int, array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlCommentStructureMentionRepository] Failed to fetch structure nodes: ' . $e->getMessage());

            return [];
        }
    }

    private function resolveLikeEscapeClause(): string
    {
        return SqlParameterSanitizer::likeEscapeClause($this->pdo);
    }
}
