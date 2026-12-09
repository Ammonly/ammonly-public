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

    /**
     * HiddenWidgetQueryService constructor.
     *
     * @param MetadataRepositoryInterface $metadataRepository Metadata repository.
     * @param PDO $pdo Database connection.
     * @param string|null $tablePrefix Optional database table prefix.
     * @param PermissionGuard|null $guard Optional capability permission guard.
     */
    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        private PDO $pdo,
        ?string $tablePrefix = null,
        private ?PermissionGuard $guard = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    /**
     * Retrieves list of hidden widgets for a given target module and user scope.
     *
     * @param string $moduleName Target module unique name.
     * @param PermissionContext $context User permission context.
     * @return list<array<string, mixed>> List of hidden widget descriptors.
     * @throws DomainException If module does not exist.
     * @throws PermissionDeniedException If actor is unauthenticated, guard is missing, or module view is denied.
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

        $rawRelTable = $this->tablePrefix . 'core_relation_grid_records';
        $relTable = SqlIdentifierValidator::quote($rawRelTable);
        $widgetTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_widget_records');
        $hasPriv = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::hasColumn(
            $this->pdo,
            $rawRelTable,
            'is_private'
        );
        $sql = "
            SELECT r.`id`, r.`name`, r.`label`, r.`module_id`, r.`widget_id`,
                   r.`pos_x`, r.`pos_y`, r.`width`, r.`height`, r.`widget_params`,
                   r.`created_by`, r.`owner`,
                   w.`name` AS `widget_name`, w.`category`, w.`description`, w.`handler_class`
            FROM {$relTable} r
            LEFT JOIN {$widgetTable} w ON w.`id` = r.`widget_id`
            WHERE r.`module_id` = :module_id
              AND r.`is_active` = 0
        ";

        $params = [':module_id' => $targetModule->id];
        $canViewAll = $this->guard->canView($context, 'hidden_record', $targetModule->name);

        if (!$canViewAll) {
            $sql .= ' AND r.`owner` = :owner_id_own';
            $params[':owner_id_own'] = $context->actorUserId;
        } elseif ($hasPriv) {
            $sql .= ' AND (r.`is_private` = 0 OR r.`owner` = :owner_id_priv)';
            $params[':owner_id_priv'] = $context->actorUserId;
        } else {
            $sql .= ' AND (r.`owner` <= 1 OR r.`owner` = :owner_id_legacy)';
            $params[':owner_id_legacy'] = $context->actorUserId;
        }

        $sql .= ' ORDER BY r.`id` DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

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
            'list'  => 'bi-table',
            'map'   => 'bi-geo-alt-fill',
            default => 'bi-collection-fill',
        };
        $catLabel = match ($cat) {
            'chart' => 'Analytical Chart',
            'list'  => 'Record List',
            'map'   => 'Interactive Map',
            default => 'Widget Catalog',
        };

        return [
            'id'             => (int) $row['id'],
            'relation_id'    => (int) $row['id'],
            'widget_id'      => (int) $row['widget_id'],
            'name'           => (string) $row['name'],
            'label'          => (string) $row['label'],
            'category'       => $cat,
            'category_label' => $catLabel,
            'icon'           => $icon,
            'description'    => (string) ($row['description'] ?? ''),
            'width'          => (int) $row['width'],
            'height'         => (int) $row['height'],
        ];
    }
}
