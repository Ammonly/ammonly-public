<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\Widget\Domain\Repository\WidgetPlacementRepositoryInterface;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlWidgetPlacementRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use DomainException;
use PDO;

/**
 * Service responsible for querying and formatting hidden grid widgets for a given module and user context.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class HiddenWidgetQueryService implements HiddenWidgetQueryServiceInterface
{
    private string $tablePrefix;
    private WidgetPlacementRepositoryInterface $repository;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        PDO|WidgetPlacementRepositoryInterface $pdo,
        ?string $tablePrefix = null,
        private ?PermissionGuard $guard = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $this->repository = $pdo instanceof WidgetPlacementRepositoryInterface
            ? $pdo
            : new SqlWidgetPlacementRepository($pdo, $this->tablePrefix);
    }

    /**
     * Retrieves list of hidden widgets for a given target module and user scope.
     *
     * @return list<array<string, mixed>>
     * @throws DomainException|PermissionDeniedException
     */
    public function getHiddenWidgets(string $moduleName, PermissionContext $context): array
    {
        if (!$context->isAuthenticated() || $context->actorUserId <= 0 || $this->guard === null) {
            throw new PermissionDeniedException(
                'Authentication and permission guard are required to view hidden widgets.'
            );
        }

        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $targetModule = array_find(
            $this->metadataRepository->findAllActiveModules(),
            static fn($mod): bool => $mod->name === $moduleName
        );
        if ($targetModule === null) {
            throw new DomainException('Target module not found.', 404);
        }
        if (!$this->guard->canView($context, $targetModule->name, $targetModule->name)) {
            throw new PermissionDeniedException(sprintf('Access denied to module "%s".', $targetModule->name));
        }

        $canViewAll = $this->guard->canView($context, 'hidden_record', $targetModule->name);
        $rows = $this->repository->fetchHiddenWidgetRows($targetModule->id, $context->actorUserId, $canViewAll);

        return array_values(array_map($this->formatHiddenWidgetRow(...), $rows));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatHiddenWidgetRow(array $row): array
    {
        $cat = (string) ($row['category'] ?? 'general');
        $icon = match ($cat) {
            'chart' => 'bi-bar-chart-line-fill',
            'list' => 'bi-table',
            'map' => 'bi-geo-alt-fill',
            default => 'bi-collection-fill',
        };
        $catLabel = match ($cat) {
            'chart' => 'Analytical Chart',
            'list' => 'Record List',
            'map' => 'Interactive Map',
            default => 'Widget Catalog',
        };

        return [
            'id' => (int) $row['id'],
            'relation_id' => (int) $row['id'],
            'widget_id' => (int) $row['widget_id'],
            'name' => (string) $row['name'],
            'label' => (string) $row['label'],
            'category' => $cat,
            'category_label' => $catLabel,
            'icon' => $icon,
            'description' => (string) ($row['description'] ?? ''),
            'width' => (int) $row['width'],
            'height' => (int) $row['height'],
        ];
    }
}
