<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\GridRequest;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use App\Modules\Panel\System\Menu\Domain\Repository\MenuRepositoryInterface;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Application runtime coordinator for Menu API tree rendering, DataGrid queries, CBAC evaluation, and tier routing.
 *
 * @package App\Modules\Panel\System\Menu\Application\Service
 */
final readonly class MenuPresentationApplicationService
{
    private ?InstanceContextManagerInterface $instanceContextManager;
    private ?MetadataRepositoryInterface $metadataRepo;
    private ?ProfilePermissionRepositoryInterface $profileRepo;
    private ?PermissionGuard $permissionGuard;
    private ?MenuTreeBuilderInterface $customTreeBuilder;
    private MenuTreeBuilderInterface $treeBuilder;
    public MenuManagementServiceInterface $managementService;
    public MenuRecordsQueryService $recordsQueryService;
    public MenuCrossTierProxy $crossTierProxy;
    public ?SessionInterface $session;
    public string $tablePrefix;
    public string $appProfile;
    public int $localTierId;

    /**
     * @param array<int|string, mixed> $options
     */
    public function __construct(
        private MenuRepositoryInterface $menuRepository,
        object $connection,
        ?string $tablePrefix = null,
        ?object $metadataSource = null,
        array $options = [],
    ) {
        $ctxMgr = $options['instanceContextManager'] ?? $options[0] ?? null;
        $rawProfile = $options['appProfile'] ?? $options[1] ?? null;
        $this->instanceContextManager = $ctxMgr instanceof InstanceContextManagerInterface ? $ctxMgr : null;
        $this->metadataRepo = $metadataSource instanceof MetadataRepositoryInterface ? $metadataSource : null;
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->appProfile = is_string($rawProfile) && $rawProfile !== ''
            ? $rawProfile
            : (new TierPrefixResolver())->resolveTier()->value;
        $localTier = AppTier::tryFromPrefix($this->tablePrefix) ?? AppTier::fromProfile($this->appProfile);
        $this->localTierId = $localTier->tierId();

        $profRepo = $options['profileRepo'] ?? null;
        $this->profileRepo = $profRepo instanceof ProfilePermissionRepositoryInterface ? $profRepo : null;
        $guard = $options['permissionGuard'] ?? null;
        $this->permissionGuard = $guard instanceof PermissionGuard ? $guard : null;
        $sess = $options['session'] ?? null;
        $this->session = $sess instanceof SessionInterface
            ? $sess
            : SecurityAndTemplateConfigurator::getActiveSession();

        $tb = ($options['treeBuilder'] ?? null) instanceof MenuTreeBuilderInterface ? $options['treeBuilder'] : null;
        $this->customTreeBuilder = $tb;
        $this->treeBuilder = $tb ?? new MenuTreeBuilderService(
            $this->menuRepository,
            $this->metadataRepo,
            $this->profileRepo,
            null,
            $this->session,
            $this->permissionGuard
        );

        $mgmt = $options['managementService'] ?? null;
        $this->managementService = $mgmt instanceof MenuManagementServiceInterface
            ? $mgmt
            : new MenuManagementService($connection, activeTier: $localTier);
        $rec = $options['recordsQueryService'] ?? null;
        $this->recordsQueryService = $rec instanceof MenuRecordsQueryService
            ? $rec
            : new MenuRecordsQueryService($connection, $this->tablePrefix);
        $px = $options['crossTierProxy'] ?? null;
        $this->crossTierProxy = $px instanceof MenuCrossTierProxy
            ? $px
            : new MenuCrossTierProxy($connection, localTier: $localTier);
    }

    /**
     * @param array<int|string, mixed> $options
     */
    public static function fromSources(
        object $menuSource,
        object $connection,
        ?string $tablePrefix = null,
        ?object $metadataSource = null,
        array $options = [],
    ): self {
        if ($menuSource instanceof self) {
            return $menuSource;
        }
        if ($menuSource instanceof MenuRepositoryInterface) {
            return new self($menuSource, $connection, $tablePrefix, $metadataSource, $options);
        }

        throw new InvalidArgumentException('Unsupported menu persistence source provided.');
    }

    /**
     * Builds the serialized menu tree for the active local or remote tier profile.
     *
     * @return array<int, array<string, mixed>>
     */
    public function buildMenuTreeForRequest(?ServerRequestInterface $request = null): array
    {
        $isRemote = $this->instanceContextManager !== null && $this->instanceContextManager->isRemote();
        $activeInstance = $isRemote ? $this->instanceContextManager->getActiveInstance() : null;
        $remoteTier = $activeInstance !== null ? AppTier::tryFromProfile($activeInstance->name) : null;
        $defaultWorkload = array_find(
            AppTier::cases(),
            static fn(AppTier $t): bool => !$t->isControlPlane() && $t->hasCapability('workspace')
        );
        $fallbackVal = $defaultWorkload !== null ? $defaultWorkload->value : $this->appProfile;
        $remoteVal = $remoteTier !== null ? $remoteTier->value : $fallbackVal;
        $effectiveProfile = $isRemote ? $remoteVal : $this->appProfile;

        return $this->resolveTreeBuilder($request)->buildMenuTree($effectiveProfile);
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchRecords(GridRequest $gridRequest, PermissionContext $ctx): array
    {
        return $this->recordsQueryService->fetchRecords($gridRequest, $ctx);
    }

    public function hasLocalMenuPermission(PermissionContext $effective, string $action): bool
    {
        if ($this->permissionGuard === null && $this->profileRepo === null) {
            return false;
        }
        $g = $this->permissionGuard ?? new PermissionGuard(profileRepo: $this->profileRepo);

        return $action === 'view'
            ? ($g->canView($effective, 'system_menu')
                || $g->canView($effective, 'menu')
                || $g->canTool($effective, 'system_menu'))
            : ($g->canAction($effective, $action, 'system_menu') || $g->canAction($effective, $action, 'menu'));
    }

    private function resolveTreeBuilder(?ServerRequestInterface $request): MenuTreeBuilderInterface
    {
        $reqCtx = $request?->getAttribute('permission_context');
        if ($this->customTreeBuilder !== null || !$reqCtx instanceof PermissionContext || !$reqCtx->isAuthenticated()) {
            return $this->treeBuilder;
        }

        return new MenuTreeBuilderService(
            menuRepository: $this->menuRepository,
            metadataRepo: $this->metadataRepo,
            profileRepo: $this->profileRepo,
            session: $this->session,
            permissionGuard: $this->permissionGuard,
            resolvedUser: [
                'id'           => $reqCtx->actorUserId,
                'is_superuser' => $reqCtx->isSuperuser,
                'profile_id'   => $reqCtx->actorProfileId,
            ],
        );
    }
}
