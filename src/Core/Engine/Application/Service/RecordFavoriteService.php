<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\EngineRecordCompanionStateRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRecordCompanionStateRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;
use PDO;

/**
 * Manages per-user favorite record flags stored in dedicated `{records_table}_favorites` tables
 * (with legacy `{prefix}core_record_favorites` fallback only for minimal SQLite unit-test fixtures).
 *
 * Uses atomic transactional DELETE-then-INSERT-IGNORE toggling to prevent TOCTOU double-click races.
 */
final readonly class RecordFavoriteService
{
    private EngineRecordCompanionStateRepositoryInterface $repository;
    private string $tablePrefix;

    public function __construct(
        PDO|EngineRecordCompanionStateRepositoryInterface $pdo,
        ?string $tablePrefix = null,
        ?EngineRecordCompanionStateRepositoryInterface $repository = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (!TierRegistry::isValidPrefix($resolvedPrefix)) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix "%s".', $resolvedPrefix));
        }
        $this->tablePrefix = $resolvedPrefix;
        $this->repository = $repository
            ?? ($pdo instanceof EngineRecordCompanionStateRepositoryInterface
                ? $pdo
                : new SqlEngineRecordCompanionStateRepository($pdo));
    }

    /**
     * Atomically toggles favorite state for a given record and user.
     */
    public function toggleFavorite(
        string $moduleName,
        int $recordId,
        int $userId,
        ?string $recordsTable = null,
    ): bool {
        if (trim($moduleName) === '' || $recordId <= 0 || $userId <= 0) {
            return false;
        }

        return $this->repository->toggleUserFavorite(
            $this->tablePrefix,
            $moduleName,
            $recordId,
            $userId,
            $recordsTable
        );
    }

    /**
     * Checks if a record is marked as favorite by the given user.
     */
    public function isFavorite(
        string $moduleName,
        int $recordId,
        int $userId,
        ?string $recordsTable = null,
    ): bool {
        return $this->repository->isUserFavorite(
            $this->tablePrefix,
            $moduleName,
            $recordId,
            $userId,
            $recordsTable
        );
    }

    /**
     * Returns list of record IDs marked as favorite by the user in this module.
     *
     * @return array<int>
     */
    public function getUserFavoriteRecordIds(
        string $moduleName,
        int $userId,
        ?string $recordsTable = null,
    ): array {
        return $this->repository->fetchUserFavoriteRecordIds(
            $this->tablePrefix,
            $moduleName,
            $userId,
            $recordsTable
        );
    }
}
