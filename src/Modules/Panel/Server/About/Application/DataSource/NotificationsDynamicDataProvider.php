<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\DataSource;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Panel\Server\About\Domain\Repository\NotificationGridRepositoryInterface;
use App\Modules\Panel\Server\About\Infrastructure\Repository\SqlNotificationGridRepository;
use Closure;
use PDO;

/**
 * Dynamic Data Provider querying active tier notification records (`*_mod_notifications_records`).
 *
 * Enforces fail-close authentication, published status, schedule window, and owner/shared visibility.
 *
 * @package App\Modules\Panel\Server\About\Application\DataSource
 */
final readonly class NotificationsDynamicDataProvider extends AbstractInMemoryDataProvider
{
    private const string MODULE_NAME = 'notifications';

    private ?NotificationGridRepositoryInterface $repository;
    private ?PDO $pdo;

    /**
     * @param PDO|NotificationGridRepositoryInterface|null $pdo              Injected connection or repository.
     * @param string|null                                  $tablePrefix      Explicit tier table prefix override.
     * @param (Closure(): ?PDO)|null                       $fallbackResolver Optional fallback PDO resolver for tests.
     */
    public function __construct(
        PDO|NotificationGridRepositoryInterface|null $pdo = null,
        private ?string $tablePrefix = null,
        private ?Closure $fallbackResolver = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->repository = $pdo instanceof NotificationGridRepositoryInterface ? $pdo : null;
    }

    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return $moduleName === self::MODULE_NAME;
    }

    /** {@inheritdoc} */
    protected function getDefaultSortColumn(): string
    {
        return 'id';
    }

    /** {@inheritdoc} */
    protected function loadRows(): array
    {
        return [];
    }

    /** {@inheritdoc} */
    protected function loadRowsForContext(PermissionContext $context): array
    {
        $prefix = $this->tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $repo = $context->isAuthenticated() ? $this->resolveRepository() : null;
        if ($repo === null || !TierRegistry::isValidPrefix($prefix)) {
            return [];
        }

        $rows = $repo->fetchPublishedNotifications($prefix, $context->actorUserId, 200);
        $visible = $this->filterVisibleRows($rows, $context);

        return $this->normalizeRows($visible);
    }

    private function resolveRepository(): ?NotificationGridRepositoryInterface
    {
        if ($this->repository !== null) {
            return $this->repository;
        }
        $resolvedPdo = $this->pdo ?? ($this->fallbackResolver !== null
            ? ($this->fallbackResolver)()
            : FallbackPdoResolver::resolveDefaultConnection());

        return $resolvedPdo !== null ? new SqlNotificationGridRepository($resolvedPdo) : null;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function filterVisibleRows(array $rows, PermissionContext $context): array
    {
        return array_values(array_filter(
            $rows,
            fn(array $row): bool => $this->isRowVisibleToContext($row, $context)
        ));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isRowVisibleToContext(array $row, PermissionContext $context): bool
    {
        $viewAccess = strtolower(trim((string) ($row['view_access'] ?? '')));
        $ownerId = isset($row['owner']) ? (int) $row['owner'] : 0;
        $isSharedMatch = (int) ($row['is_shared'] ?? 0) === 1
            && $this->idListContains($row['shared_with'] ?? null, $context->actorUserId);

        return in_array($viewAccess, ['public', 'all', 'authenticated'], true)
            || ($ownerId > 0 && $ownerId === $context->actorUserId)
            || $this->idListContains($row['co_owners'] ?? null, $context->actorUserId)
            || $isSharedMatch
            || ($viewAccess === '' && $ownerId === 0);
    }

    private function idListContains(mixed $raw, int $userId): bool
    {
        if ($userId <= 0 || $raw === null || $raw === '') {
            return false;
        }
        $items = is_array($raw) ? $raw : json_decode((string) $raw, true);

        return is_array($items) && array_any($items, static fn(mixed $entry): bool => (int) $entry === $userId);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, string>>
     */
    private function normalizeRows(array $rows): array
    {
        return array_values(array_map(static fn(array $row): array => [
            'id'         => (string) ($row['id'] ?? ''),
            'title'      => (string) ($row['title'] ?? ''),
            'type'       => (string) ($row['type'] ?? 'info'),
            'message'    => (string) ($row['message'] ?? ''),
            'target_url' => (string) ($row['target_url'] ?? ''),
            'is_read'    => (string) ($row['is_read'] ?? '0'),
            'created_at' => (string) ($row['created_at'] ?? ''),
        ], $rows));
    }
}
