<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentTargetMetadataRepositoryInterface;
use Exception;
use PDO;

/**
 * Fail-closed SQL repository loading active target-record authorization metadata
 * via `RecordSecurityRowReader` across all registered tiers.
 *
 * @package App\Modules\Workspace\Start\Comments\Infrastructure\Repository
 */
final readonly class SqlCommentTargetMetadataRepository implements CommentTargetMetadataRepositoryInterface
{
    private const string COL_ID = 'id';

    public function __construct(
        private ?PDO $pdo = null,
        private ?string $defaultTablePrefix = null,
    ) {
    }

    /** {@inheritdoc} */
    public function findActiveRecordMetadata(
        string $module,
        int $recordId,
        ?string $tablePrefix = null,
        ?int $actorTierId = null
    ): ?array {
        $table = ($this->pdo !== null && $recordId > 0 && preg_match('/^[a-z0-9_]+$/', $module) === 1)
            ? $this->resolveTargetTable($module, $tablePrefix, $actorTierId)
            : null;
        if (
            $this->pdo === null
            || $table === null
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_ID)
        ) {
            return null;
        }

        $result = null;
        try {
            $row = (new RecordSecurityRowReader())->fetch($this->pdo, $table, $recordId);
            if ($row !== null && (int) ($row['special_access'] ?? 1) === 1) {
                $result = $row;
            }
        } catch (Exception $e) {
            error_log('[SqlCommentTargetMetadataRepository] Metadata lookup failed: ' . $e->getMessage());
        }

        return $result;
    }

    /** {@inheritdoc} */
    public function findActiveRecordsMetadataBatch(
        string $module,
        array $recordIds,
        ?string $tablePrefix = null,
        ?string $titleColumn = null,
        ?int $actorTierId = null
    ): array {
        $uniqueIds = array_values(array_unique(array_filter(
            array_map('intval', $recordIds),
            static fn(int $id): bool => $id > 0
        )));
        $table = ($this->pdo !== null && $uniqueIds !== [] && preg_match('/^[a-z0-9_]+$/', $module) === 1)
            ? $this->resolveTargetTable($module, $tablePrefix, $actorTierId)
            : null;
        if (
            $this->pdo === null
            || $table === null
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_ID)
        ) {
            return [];
        }

        $extraCols = ($titleColumn !== null && $titleColumn !== '' && SqlIdentifierValidator::isValid($titleColumn))
            ? [$titleColumn]
            : [];
        $active = [];
        try {
            $rows = (new RecordSecurityRowReader())->fetchBatch($this->pdo, $table, $uniqueIds, $extraCols);
            foreach ($rows as $id => $row) {
                if ((int) ($row['special_access'] ?? 1) === 1) {
                    $active[$id] = $row;
                }
            }
        } catch (Exception $e) {
            error_log('[SqlCommentTargetMetadataRepository] Batch metadata lookup failed: ' . $e->getMessage());
        }

        return $active;
    }

    /** {@inheritdoc} */
    public function findAuthorDisplayName(int $userId, int $actorTierId): string
    {
        $displayName = '';
        if ($this->pdo === null || $userId <= 0) {
            return $displayName;
        }

        $tier = AppTier::tryFromTierId($actorTierId)
            ?? (new TierPrefixResolver(pdo: $this->pdo))->resolveTier();
        $table = $tier->usersTable();
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_ID)) {
            try {
                $row = (new RecordSecurityRowReader())->fetch(
                    $this->pdo,
                    $table,
                    $userId,
                    ['username', 'first_name', 'last_name']
                );
                if ($row !== null) {
                    $full = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
                    $displayName = $full !== '' ? $full : trim((string) ($row['username'] ?? ''));
                }
            } catch (Exception $e) {
                error_log('[SqlCommentTargetMetadataRepository] Author lookup failed: ' . $e->getMessage());
            }
        }

        return $displayName;
    }

    private function resolveTargetTable(string $module, ?string $tablePrefix, ?int $actorTierId): ?string
    {
        $prefix = $this->resolveEffectivePrefix($module, $tablePrefix, $actorTierId);
        $candidate = $prefix . 'mod_' . $module . '_records';

        return SqlIdentifierValidator::isValid($candidate) ? $candidate : null;
    }

    private function resolveEffectivePrefix(string $module, ?string $tablePrefix, ?int $actorTierId): string
    {
        $explicitPrefix = ($tablePrefix !== null && $tablePrefix !== '') ? $tablePrefix : $this->defaultTablePrefix;
        if ($explicitPrefix !== null && $explicitPrefix !== '') {
            return $explicitPrefix;
        }
        $tier = ($actorTierId !== null && $actorTierId > 1)
            ? AppTier::tryFromTierId($actorTierId)
            : null;
        if ($tier !== null) {
            return $tier->prefix();
        }

        return (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix($module);
    }
}
