<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Start\Users\Application\DTO\ImpersonationSaveGrantsRequestDto;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles Panel-only administrative CBAC access verification, panel data compilation, and grant mutations.
 *
 * @package App\Modules\Workspace\Start\Users\Application\Service
 */
final readonly class ImpersonationPanelService
{
    private const string FORBIDDEN_CAPABILITY = 'Forbidden: Impersonation management capability required.';
    private const string CONTENT_TYPE_PLAIN = 'text/plain; charset=utf-8';
    private const string ROUTE_LOGIN = '/login';
    private const string ROUTE_IMPERSONATION = '/system/impersonation';

    private RequestValidationService $validationService;

    public function __construct(
        private UserImpersonationService         $impersonationService,
        private ResponseFactoryInterface         $responseFactory,
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        private string                           $appProfile = 'panel',
        private ?PermissionGuard                 $permissionGuard = null,
        ?RequestValidationService                $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * Verifies that the current actor holds the CBAC `impersonate` tool capability strictly in Panel tier.
     *
     * @param array<string, mixed>|null $currentUserSession     User session data.
     * @param bool                      $returnRedirectToLogin Whether to redirect to login if session missing.
     * @return ResponseInterface|null Error response or null if access granted.
     */
    public function checkAdminAccess(
        ?array $currentUserSession,
        bool   $returnRedirectToLogin = true,
    ): ?ResponseInterface {
        $tier = AppTier::tryFromProfile($this->appProfile);
        if ($tier === null || !$tier->isControlPlane()) {
            return $this->createForbidden('Impersonation management is only available from Panel console.');
        }

        if ($currentUserSession === null) {
            return $returnRedirectToLogin
                ? $this->createRedirect(self::ROUTE_LOGIN)
                : $this->createForbidden('Unauthorized: Active session required.');
        }

        $hasCapability = false;
        if ($this->permissionGuard !== null) {
            $sessionData = array_diff_key($currentUserSession, ['tier_id' => true]);
            $context = PermissionContext::fromSession(
                $sessionData,
                '127.0.0.1',
                false,
                null,
                [],
                null,
                $tier->tierId()
            );
            $hasCapability = $this->permissionGuard->canTool($context, 'impersonate');
        }

        return $hasCapability ? null : $this->createForbidden(self::FORBIDDEN_CAPABILITY);
    }

    /**
     * Synchronizes active instance context with requested scope.
     */
    public function syncInstanceContext(?string $reqContext): void
    {
        if ($this->instanceContextManager === null || $reqContext === null) {
            return;
        }

        $targetTier = AppTier::fromProfile($reqContext);
        if ($targetTier->hasCapability('impersonation_target') && !$this->instanceContextManager->isRemote()) {
            $this->instanceContextManager->switchToInstance(1);
        } elseif (AppTier::fromProfile($reqContext)->isControlPlane() && $this->instanceContextManager->isRemote()) {
            $this->instanceContextManager->switchToLocal();
        }
    }

    /**
     * Compiles panel view model data for Twig template rendering.
     *
     * @return array<string, mixed>
     */
    public function buildPanelViewModel(ServerRequestInterface $request): array
    {
        $params = $request->getQueryParams();
        $activeContext = $this->resolveAndSyncContext($request);
        $selectedUserId = isset($params['user_id']) ? (int) $params['user_id'] : 0;

        [$selectedUserId, $activeUser, $grantedIds, $grantedUsers] = $this->resolveSelectedUserData(
            $selectedUserId,
            $activeContext
        );

        $allGrantsMap = $this->impersonationService->getAllGrantsMap($activeContext);
        $configuredGrants = $this->buildConfiguredGrants($allGrantsMap, $activeContext);
        $activeTier = AppTier::tryFromProfile($activeContext) ?? AppTier::from('panel');

        return [
            'selected_user_id'  => $selectedUserId,
            'active_user'       => $activeUser,
            'granted_ids'       => $grantedIds,
            'granted_users'     => $grantedUsers,
            'all_grants_map'    => $allGrantsMap,
            'configured_grants' => $configuredGrants,
            'active_context'    => $activeContext,
            'active_tier'       => $activeTier->value,
            'active_tier_label' => $activeTier->displayName(),
            'current_level'     => $activeTier->value,
            'active_instance'   => $this->instanceContextManager?->getActiveInstance(),
            'all_instances'     => $this->instanceContextManager?->getAllActiveInstances() ?? [],
            'request'           => $request,
        ];
    }

    /**
     * @param array<int, array<int, int>> $allGrantsMap
     * @return list<array{operator: array<string, mixed>, targets: list<array<string, mixed>>, targets_count: int}>
     */
    public function buildConfiguredGrants(array $allGrantsMap, string $activeContext): array
    {
        if (empty($allGrantsMap)) {
            return [];
        }

        $allUserIds = [];
        foreach ($allGrantsMap as $actorId => $targetIds) {
            $allUserIds[] = (int) $actorId;
            foreach ($targetIds as $tId) {
                $allUserIds[] = (int) $tId;
            }
        }

        $allUserIds = array_values(array_unique(array_filter(
            $allUserIds,
            static fn(int $id): bool => $id > 0
        )));
        if (empty($allUserIds)) {
            return [];
        }

        $users = $this->impersonationService->findUsersByIds($allUserIds, $activeContext);
        $usersById = [];
        foreach ($users as $u) {
            $usersById[(int) $u['id']] = $u;
        }

        $configured = [];
        foreach ($allGrantsMap as $actorId => $targetIds) {
            $actorId = (int) $actorId;
            if (!isset($usersById[$actorId])) {
                continue;
            }

            $targets = [];
            foreach ($targetIds as $tId) {
                $tId = (int) $tId;
                if (isset($usersById[$tId])) {
                    $targets[] = $usersById[$tId];
                }
            }

            $configured[] = [
                'operator'      => $usersById[$actorId],
                'targets'       => $targets,
                'targets_count' => count($targets),
            ];
        }

        return $configured;
    }

    /**
     * Searches active users for AJAX autocomplete in impersonation management via CBAC capability checks.
     *
     * @return list<array<string, mixed>>
     */
    public function searchUsers(ServerRequestInterface $request): array
    {
        $params = $request->getQueryParams();
        $query = trim((string) ($params['q'] ?? ''));
        $limit = isset($params['limit']) ? max(1, min(50, (int) $params['limit'])) : 20;
        $excludeId = isset($params['exclude_id']) ? (int) $params['exclude_id'] : 0;

        $activeContext = ($this->instanceContextManager !== null && $this->instanceContextManager->isRemote())
            ? 'workspace'
            : 'panel';
        $rawContext = $params['tier'] ?? $params['level'] ?? $params['context']
            ?? SystemLevelResolver::resolveSessionLevel();
        $tier = is_string($rawContext) ? AppTier::tryFromProfile($rawContext) : null;
        if ($tier !== null) {
            $activeContext = $tier->value;
        }

        $users = $this->impersonationService->searchUsers($query, $limit, $activeContext);
        if ($excludeId > 0) {
            $operatorUser = $this->impersonationService->findUserById($excludeId, $activeContext);
            $canTargetPrivileged = $operatorUser !== null
                && $this->impersonationService->hasImpersonationToolCapability($operatorUser, $activeContext);

            $users = array_values(array_filter(
                $users,
                fn(array $u): bool => (int) $u['id'] !== $excludeId
                    && ($canTargetPrivileged
                        || !$this->impersonationService->hasImpersonationToolCapability($u, $activeContext))
            ));
        }

        return $users;
    }

    public function searchUsersJsonResponse(ServerRequestInterface $request): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write(json_encode(['success' => true, 'users' => $this->searchUsers($request)], 4194304));

        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    /**
     * Validates DTO payload, saves impersonation grants, and returns redirect URL (throws on invalid input).
     *
     * @param array<string, mixed> $currentUserSession
     */
    public function saveGrantsAndGetRedirect(ServerRequestInterface $request, array $currentUserSession): string
    {
        $operatorId = (int) ($currentUserSession['id'] ?? 0);
        if ($operatorId <= 0) {
            throw new InvalidArgumentException('Authenticated operator ID is required to save impersonation grants.');
        }

        $validation = $this->validationService->validateRequest($request, ImpersonationSaveGrantsRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof ImpersonationSaveGrantsRequestDto) {
            throw new InvalidArgumentException($validation->getFirstError() ?? 'Invalid impersonation grants payload.');
        }

        $dto = $validation->dto;
        $targetContext = $this->resolveTargetContext($request, $dto);
        $targetTier = AppTier::tryFromProfile($targetContext) ?? AppTier::panel();
        ImpersonationPrivilegeCeilingPolicy::assertOperatorMayEditGrants(
            $currentUserSession, $dto->userId, $targetTier
        );
        $this->impersonationService->saveGrants(
            $dto->userId, $dto->getTargetIds(), $operatorId, $targetContext, $currentUserSession
        );

        return $this->formatRedirectUrl($dto->userId, $targetContext);
    }

    private function resolveAndSyncContext(ServerRequestInterface $request): string
    {
        $params = $request->getQueryParams();
        $uriPath = $request->getUri()->getPath();
        $rawTier = $params['tier'] ?? $params['level'] ?? $params['context']
            ?? SystemLevelResolver::resolveSessionLevel();
        $tier = is_string($rawTier) ? AppTier::tryFromProfile($rawTier) : null;
        $reqContext = $tier !== null ? $tier->value : $this->inferContextFromUri($uriPath);

        $this->syncInstanceContext($reqContext);

        return $reqContext
            ?? (($this->instanceContextManager !== null && $this->instanceContextManager->isRemote())
                ? 'workspace'
                : 'panel');
    }

    private function inferContextFromUri(string $uriPath): ?string
    {
        foreach (AppTier::cases() as $tier) {
            if (str_starts_with($uriPath, '/' . $tier->value . '/')) {
                return $tier->value;
            }
        }

        return null;
    }

    /**
     * @return array{0: int, 1: ?array<string, mixed>, 2: list<int>, 3: list<array<string, mixed>>}
     */
    private function resolveSelectedUserData(int $selectedUserId, string $activeContext): array
    {
        if ($selectedUserId <= 0) {
            return [0, null, [], []];
        }

        $activeUser = $this->impersonationService->findUserById($selectedUserId, $activeContext);
        if ($activeUser === null) {
            return [0, null, [], []];
        }

        $grantedIds = $this->impersonationService->getGrantsForUser($selectedUserId, $activeContext);
        $grantedUsers = !empty($grantedIds)
            ? $this->impersonationService->findUsersByIds($grantedIds, $activeContext)
            : [];

        return [$selectedUserId, $activeUser, $grantedIds, $grantedUsers];
    }

    private function resolveTargetContext(
        ServerRequestInterface $request,
        ImpersonationSaveGrantsRequestDto $dto
    ): string {
        $params = $request->getQueryParams();
        $raw = (string) (
            ($dto->tier !== '' ? $dto->tier : null)
            ?? ($dto->context !== '' ? $dto->context : null)
            ?? $params['tier']
            ?? $params['level']
            ?? $params['context']
            ?? SystemLevelResolver::resolveSessionLevel()
            ?? ''
        );
        if ($raw !== '') {
            $tier = AppTier::tryFromProfile($raw);

            return $tier !== null ? $tier->value : $raw;
        }

        $inferred = $this->inferContextFromUri($request->getUri()->getPath());
        if ($inferred !== null) {
            return $inferred;
        }

        return ($this->instanceContextManager !== null && $this->instanceContextManager->isRemote())
            ? 'workspace'
            : 'panel';
    }

    private function formatRedirectUrl(int $userId, string $targetContext): string
    {
        $redirectUrl = $userId > 0 ? self::ROUTE_IMPERSONATION . '?user_id=' . $userId : self::ROUTE_IMPERSONATION;
        $sep = $userId > 0 ? '&' : '?';
        $workloadNames = array_values(array_filter(
            TierRegistry::names(),
            static fn(string $n): bool => $n !== 'panel'
        ));
        if (in_array($targetContext, $workloadNames, true)) {
            $redirectUrl .= $sep . 'tier=' . $targetContext;
        }

        return $redirectUrl;
    }

    private function createRedirect(string $url): ResponseInterface
    {
        return $this->responseFactory->createResponse(302)->withHeader('Location', $url);
    }

    private function createForbidden(string $message): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(403);
        $response->getBody()->write($message);

        return $response->withHeader('Content-Type', self::CONTENT_TYPE_PLAIN);
    }
}
