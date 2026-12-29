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
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Grid\Widget\Application\Dto\CreateGridTabRequestDto;
use App\Core\Grid\Widget\Application\Dto\UpdateGridTabRequestDto;
use App\Core\Grid\Widget\Domain\Repository\GridTabsRepositoryInterface;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlGridTabsRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use DomainException;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Manages user-customizable Grid and Dashboard tabs (`{prefix}core_grid_tab_records`)
 * and widget-to-tab assignments (`{prefix}core_relation_grid_records.tab_id`).
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class GridTabsManagementService
{
    private string $tablePrefix;
    private ?PDO $pdo;
    private GridTabsRepositoryInterface $tabsRepository;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        PDO|GridTabsRepositoryInterface $pdo,
        private ?PermissionGuard $guard = null,
        ?string $tablePrefix = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->tabsRepository = $pdo instanceof GridTabsRepositoryInterface ? $pdo : new SqlGridTabsRepository($pdo);
    }

    /** Returns a tier-scoped service instance resolved from the incoming HTTP request. */
    public function forRequest(
        ServerRequestInterface $request,
        PermissionContext $context,
        ?WidgetTierContextResolver $tierResolver = null,
    ): self {
        $resolver = $tierResolver ?? new WidgetTierContextResolver();
        $scope = $resolver->resolveScope($request, $context, $this->tablePrefix);
        if (!$scope->isCrossTier) {
            return $this;
        }
        $tierMeta = $this->pdo !== null
            ? new SqlMetadataRepository($this->pdo, null, null, null, $scope->tablePrefix)
            : $this->metadataRepository;

        return new self($tierMeta, $this->pdo ?? $this->tabsRepository, $this->guard, $scope->tablePrefix);
    }

    /**
     * @return array<string, mixed>
     * @throws PermissionDeniedException|DomainException
     */
    public function createTab(CreateGridTabRequestDto $dto, PermissionContext $context): array
    {
        $guard = $this->assertAuthenticatedWithGuard($context);
        CrossTierBoundaryGuard::assertModuleTierBoundary($dto->module, $context);
        $module = $this->metadataRepository->findModule($dto->module);
        if (!$guard->canView($context, $module->name, $module->name)) {
            throw new PermissionDeniedException(sprintf('Access denied to module "%s".', $module->name));
        }
        if (!$this->tabsRepository->hasTabsStorage($this->tablePrefix)) {
            throw new DomainException('Grid tabs storage is not initialized.', 503);
        }

        $cleanLabel = trim(strip_tags($dto->label));
        if ($cleanLabel === '') {
            throw new DomainException('Tab label cannot be empty.', 422);
        }
        $label = mb_substr($cleanLabel, 0, 128);
        $icon = substr(trim($dto->iconClass) !== '' ? trim($dto->iconClass) : 'bi bi-grid-1x2', 0, 64);
        $canShare = $dto->isShared && $guard->canAction($context, 'manage_system_filters', 'engine') ? 1 : 0;
        $created = $this->tabsRepository->insertGridTab($this->tablePrefix, [
            'module_id' => $module->id,
            'slug' => $this->buildUniqueSlug($cleanLabel),
            'label' => $label,
            'icon_class' => $icon,
            'actor_user_id' => $context->actorUserId,
            'can_share' => $canShare,
        ]);

        return [
            'id' => $created['id'],
            'tab_slug' => 'tab_' . $created['id'],
            'module' => $module->name,
            'label' => $label,
            'icon_class' => $icon,
            'is_shared' => $created['is_shared'],
            'sort_order' => $created['sort_order'],
        ];
    }

    /**
     * @return array<string, mixed>
     * @throws PermissionDeniedException|DomainException
     */
    public function updateTab(int $tabId, UpdateGridTabRequestDto $dto, PermissionContext $context): array
    {
        $this->assertAuthenticatedWithGuard($context);
        $row = $this->fetchAuthorizedTabRow($tabId, $context);
        $cleanLabel = trim(strip_tags($dto->label));
        if ($cleanLabel === '') {
            throw new DomainException('Tab label cannot be empty.', 422);
        }

        $label = mb_substr($cleanLabel, 0, 128);
        $icon = substr(trim($dto->iconClass) !== '' ? trim($dto->iconClass) : (string) $row['icon_class'], 0, 64);
        $this->tabsRepository->updateGridTab($this->tablePrefix, $tabId, $label, $icon);

        return [
            'id' => $tabId,
            'tab_slug' => 'tab_' . $tabId,
            'label' => $label,
            'icon_class' => $icon,
        ];
    }

    /**
     * Deletes a custom tab and moves its widgets back to the default Primary (`tab_id = NULL`) tab.
     *
     * @throws PermissionDeniedException|DomainException
     */
    public function deleteTab(int $tabId, PermissionContext $context): void
    {
        $this->assertAuthenticatedWithGuard($context);
        $row = $this->fetchAuthorizedTabRow($tabId, $context);
        if (!empty($row['is_default'])) {
            throw new DomainException('The default primary tab cannot be deleted.', 422);
        }

        $this->tabsRepository->deleteGridTabAndUnassignWidgets($this->tablePrefix, $tabId);
        $this->metadataRepository->clearCache();
    }

    /**
     * Moves a widget placement tile to the target tab (`null`/`0` = Primary tab).
     *
     * @return array{relation_id: int, tab_id: int|null}
     * @throws PermissionDeniedException|DomainException
     */
    public function moveWidgetToTab(int $relationId, ?int $targetTabId, PermissionContext $context): array
    {
        $guard = $this->assertAuthenticatedWithGuard($context);
        if (!$this->tabsRepository->hasRelationTabColumn($this->tablePrefix)) {
            throw new DomainException('Widget tab assignment column is unavailable.', 503);
        }

        $relRow = $this->tabsRepository->findRelationOwnershipRow($this->tablePrefix, $relationId);
        if ($relRow === null) {
            throw new DomainException('Widget relation not found.', 404);
        }

        $module = $this->metadataRepository->findModuleById((int) $relRow['module_id']);
        CrossTierBoundaryGuard::assertModuleTierBoundary($module->name, $context);
        if (!$guard->canView($context, $module->name, $module->name)) {
            throw new PermissionDeniedException('Forbidden: You lack access to this module grid.');
        }
        $this->assertPlacementRowMovable($relRow, $module->name, $context, $guard);

        $normalizedTabId = ($targetTabId !== null && $targetTabId > 0) ? $targetTabId : null;
        if ($normalizedTabId !== null) {
            $tabRow = $this->fetchAuthorizedTabRow($normalizedTabId, $context, false);
            if ((int) $tabRow['module_id'] !== $module->id) {
                throw new DomainException('Target tab belongs to a different module.', 422);
            }
        }

        $this->tabsRepository->assignRelationToTab($this->tablePrefix, $relationId, $normalizedTabId);
        $this->metadataRepository->clearCache();

        return ['relation_id' => $relationId, 'tab_id' => $normalizedTabId];
    }

    /** @param array<string, mixed> $relRow */
    private function assertPlacementRowMovable(
        array $relRow,
        string $moduleName,
        PermissionContext $context,
        PermissionGuard $guard,
    ): void {
        $ownerId = (int) ($relRow['owner'] ?? 0);
        $isOwner = $ownerId === $context->actorUserId;
        $isPrivate = empty($relRow['is_shared'])
            && (array_key_exists('is_private', $relRow) ? (bool) $relRow['is_private'] : $ownerId > 1);
        $relRow['module_name'] = $moduleName;
        if (($isPrivate && !$isOwner) || (!$isOwner && !$guard->canRecord($context, $relRow, 'edit'))) {
            throw new PermissionDeniedException('Forbidden: You lack permission to move this widget.');
        }
    }

    /**
     * @return array<string, mixed>
     * @throws PermissionDeniedException|DomainException
     */
    private function fetchAuthorizedTabRow(
        int $tabId,
        PermissionContext $context,
        bool $allowSharedRead = false,
    ): array {
        $guard = $this->assertAuthenticatedWithGuard($context);
        $row = $this->tabsRepository->findActiveGridTabById($this->tablePrefix, $tabId);
        if ($row === null) {
            throw new DomainException('Grid tab not found.', 404);
        }

        $module = $this->metadataRepository->findModuleById((int) $row['module_id']);
        CrossTierBoundaryGuard::assertModuleTierBoundary($module->name, $context);
        if (!$guard->canView($context, $module->name, $module->name)) {
            throw new PermissionDeniedException('Access denied to module grid tab.');
        }

        $isOwner = (int) $row['owner'] === $context->actorUserId;
        $isSharedReadable = $allowSharedRead && (!empty($row['is_shared']) || !empty($row['is_default']));
        $row['module_name'] = $module->name;
        if (!$isOwner && !$isSharedReadable && !$guard->canRecord($context, $row, 'edit')) {
            throw new PermissionDeniedException('Forbidden: You do not own this grid tab.');
        }

        return $row;
    }

    private function buildUniqueSlug(string $label): string
    {
        $ascii = strtolower((string) preg_replace('/\W+/', '_', $label));
        $trimmed = trim($ascii, '_');
        $base = $trimmed !== '' ? substr($trimmed, 0, 44) : 'tab';

        return $base . '_' . bin2hex(random_bytes(4));
    }

    private function assertAuthenticatedWithGuard(PermissionContext $context): PermissionGuard
    {
        if (!$context->isAuthenticated() || $context->actorUserId <= 0 || $this->guard === null) {
            throw new PermissionDeniedException('Authentication required to manage grid tabs.');
        }

        return $this->guard;
    }
}
