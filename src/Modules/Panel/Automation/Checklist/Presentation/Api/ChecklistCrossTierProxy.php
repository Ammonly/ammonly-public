<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Domain\Exception\RemoteInstanceApiException;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClientInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves and dispatches Panel cross-tier Checklist API calls over signed S2S HTTP REST,
 * keeping `usr_panel` strictly confined to local `p_*` tables.
 *
 * @package App\Modules\Panel\Automation\Checklist\Presentation\Api
 */
final readonly class ChecklistCrossTierProxy
{
    private const string MODULE_NAME = 'checklist';

    private ?RemoteInstanceApiClientInterface $remoteClient;
    private ?Closure $instanceResolver;
    private ?PermissionGuard $guard;

    /**
     * @param ?object $remoteClient
     * @param (Closure(string): ?UserInstance)|PermissionGuard|null $instanceResolver
     * @param (Closure(): ?string)|null $sessionLevelProvider
     */
    public function __construct(
        ?object $remoteClient = null,
        Closure|PermissionGuard|null $instanceResolver = null,
        private ?Closure $sessionLevelProvider = null,
        ?PermissionGuard $guard = null
    ) {
        $this->remoteClient = $remoteClient instanceof RemoteInstanceApiClientInterface ? $remoteClient : null;
        $this->instanceResolver = $instanceResolver instanceof Closure ? $instanceResolver : null;
        $inferredGuard = $instanceResolver instanceof PermissionGuard ? $instanceResolver : null;
        $this->guard = $guard ?? $inferredGuard;
    }

    /**
     * Executes a Checklist Designer GET either remotely on the resolved target tier or via `$localCall`.
     *
     * @param array<string, mixed> $query
     * @param Closure(?string): mixed $localCall
     */
    public function designerGetOrLocal(
        ServerRequestInterface $request,
        PermissionContext $context,
        string $endpoint,
        array $query,
        Closure $localCall
    ): mixed {
        $tier = $this->extractRequestedTier($request);
        $remote = $this->resolveDesignerRemote($context, 'view', $tier);

        return $remote !== null
            ? $this->get($remote, $endpoint, $this->withRemoteTier($query, $remote), $context)
            : $localCall($tier);
    }

    /**
     * Executes a Checklist Designer mutation either remotely on the resolved target tier or via `$localCall`.
     *
     * @param array<string, mixed> $payload
     * @param Closure(?string): mixed $localCall
     */
    public function designerPostOrLocal(
        ServerRequestInterface $request,
        PermissionContext $context,
        string $action,
        string $endpoint,
        array $payload,
        Closure $localCall,
        ?string $requestedTier = null
    ): mixed {
        $tier = $this->extractRequestedTier($request, $requestedTier);
        $remote = $this->resolveDesignerRemote($context, $action, $tier);

        return $remote !== null
            ? $this->post($remote, $endpoint, $this->withRemoteTier($payload, $remote), $context)
            : $localCall($tier);
    }

    /**
     * Executes a record Checklist GET either remotely on the resolved target tier or via `$localCall`.
     *
     * @param Closure(?string): mixed $localCall
     */
    public function recordGetOrLocal(
        ServerRequestInterface $request,
        PermissionContext $context,
        string $moduleName,
        string $endpoint,
        Closure $localCall
    ): mixed {
        $tier = $this->extractRequestedTier($request);
        $remote = $this->resolveRecordRemote($context, $moduleName, false, $tier);

        return $remote !== null
            ? $this->get($remote, $endpoint, [], $context)
            : $localCall($tier);
    }

    /**
     * Executes a record Checklist mutation either remotely on the resolved target tier or via `$localCall`.
     *
     * @param array<string, mixed> $payload
     * @param Closure(?string): mixed $localCall
     */
    public function recordPostOrLocal(
        ServerRequestInterface $request,
        PermissionContext $context,
        string $moduleName,
        string $endpoint,
        array $payload,
        Closure $localCall,
        ?string $requestedTier = null
    ): mixed {
        $tier = $this->extractRequestedTier($request, $requestedTier);
        $remote = $this->resolveRecordRemote($context, $moduleName, true, $tier);

        return $remote !== null
            ? $this->post($remote, $endpoint, $payload, $context)
            : $localCall($tier);
    }

    public function extractRequestedTier(ServerRequestInterface $request, ?string $dtoTier = null): ?string
    {
        if (is_string($dtoTier) && trim($dtoTier) !== '') {
            return trim($dtoTier);
        }
        $raw = \App\Core\Engine\Application\Service\SystemLevelResolver::extractRequestTier($request);

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
    }

    /**
     * Verifies designer permission locally and resolves remote target instance when proxying from Panel.
     *
     * @throws PermissionDeniedException
     * @throws InvalidArgumentException
     */
    public function resolveDesignerRemote(
        PermissionContext $context,
        string $action,
        ?string $tier
    ): ?UserInstance {
        $allowed = $this->guard !== null && ($action === 'view'
            ? $this->guard->canView($context, self::MODULE_NAME)
            : $this->guard->canAction($context, $action, self::MODULE_NAME));
        if (!$allowed) {
            throw new PermissionDeniedException(sprintf('Permission denied to %s Checklist.', $action));
        }

        return $this->resolveTargetInstance($context, $tier, true);
    }

    /**
     * Verifies module access locally and resolves remote target instance when proxying record checklist calls.
     *
     * @throws PermissionDeniedException
     * @throws InvalidArgumentException
     */
    public function resolveRecordRemote(
        PermissionContext $context,
        string $moduleName,
        bool $isWrite,
        ?string $tier
    ): ?UserInstance {
        $allowed = $this->guard !== null && ($isWrite
            ? $this->guard->canAction($context, 'update', $moduleName)
            : $this->guard->canView($context, 'module', $moduleName));
        if (!$allowed) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }

        return $this->resolveTargetInstance($context, $tier, false);
    }

    /**
     * Resolves a remote target tier instance when the actor is on Panel and targets a non-Panel tier.
     *
     * @throws PermissionDeniedException When non-Panel actor requests another tier.
     * @throws InvalidArgumentException When an explicit tier name is unknown.
     */
    public function resolveTargetInstance(
        PermissionContext $context,
        ?string $requestedTier,
        bool $defaultToCrmWhenUnset = true
    ): ?UserInstance {
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($requestedTier, $context);
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        $effectiveLevel = ($actorTier !== null && $actorTier->isControlPlane())
            ? $this->resolvePanelEffectiveLevel($safeLevel, $defaultToCrmWhenUnset)
            : null;
        $targetTier = $effectiveLevel !== null ? $this->resolveNonPanelTier($effectiveLevel) : null;
        if ($targetTier === null) {
            return null;
        }

        return $this->instanceResolver !== null
            ? ($this->instanceResolver)($targetTier->value)
            : SystemLevelResolver::resolveCrossTierInstance($targetTier->value);
    }

    private function resolveNonPanelTier(string $effectiveLevel): ?AppTier
    {
        $targetTier = AppTier::tryFromProfile($effectiveLevel);
        if ($targetTier === null) {
            throw new InvalidArgumentException(sprintf('Unknown checklist tier "%s".', $effectiveLevel));
        }

        return $targetTier->isControlPlane() ? null : $targetTier;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function withRemoteTier(array $payload, UserInstance $remote): array
    {
        $tier = AppTier::tryFromProfile($remote->name);
        $payload['tier'] = $tier !== null ? $tier->value : strtolower($remote->name);

        return $payload;
    }

    /**
     * Executes a remote GET request against the target tier instance and returns its `data` envelope.
     *
     * @param array<string, mixed> $query
     * @throws RemoteInstanceApiException
     */
    public function get(
        UserInstance $instance,
        string $endpoint,
        array $query = [],
        ?PermissionContext $context = null,
    ): mixed {
        $filtered = array_filter(
            $query,
            static fn(mixed $val): bool => $val !== null && $val !== ''
        );
        $base = $this->remoteClient ?? new RemoteInstanceApiClient();
        $client = $base instanceof RemoteInstanceApiClient ? $base->withActorContext($context) : $base;
        $res = $client->get($instance, $endpoint, $filtered);

        return $res['data'] ?? $res;
    }

    /**
     * Executes a remote POST request against the target tier instance and returns its `data` envelope.
     *
     * @param array<string, mixed> $payload
     * @throws RemoteInstanceApiException
     */
    public function post(
        UserInstance $instance,
        string $endpoint,
        array $payload = [],
        ?PermissionContext $context = null,
    ): mixed {
        $base = $this->remoteClient ?? new RemoteInstanceApiClient();
        $client = $base instanceof RemoteInstanceApiClient ? $base->withActorContext($context) : $base;
        $res = $client->post($instance, $endpoint, $payload);

        return $res['data'] ?? $res;
    }

    private function resolvePanelEffectiveLevel(?string $safeLevel, bool $defaultToCrmWhenUnset): ?string
    {
        if ($safeLevel !== null) {
            return $safeLevel;
        }

        $sessionLevel = $this->sessionLevelProvider !== null
            ? ($this->sessionLevelProvider)()
            : SystemLevelResolver::resolveSessionLevel(AppTier::PREFIX_PANEL);
        if ($sessionLevel !== null && $sessionLevel !== 'panel' && $sessionLevel !== 'admin') {
            return $sessionLevel;
        }

        $defaultWorkload = array_find(
            AppTier::cases(),
            static fn(AppTier $t): bool => !$t->isControlPlane() && $t->hasCapability('workspace')
        );

        return $defaultToCrmWhenUnset ? $defaultWorkload?->value : null;
    }
}
