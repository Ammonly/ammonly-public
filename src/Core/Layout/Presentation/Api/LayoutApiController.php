<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Layout\Domain\Contract\LayoutBlockProviderInterface;
use App\Core\Layout\Domain\Contract\LayoutRepositoryInterface;
use App\Core\Layout\Infrastructure\Repository\SqlLayoutRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for Dynamic Layout Positions and Assigned Blocks.
 *
 * Exposes `/api/v1/layout/positions/{code}` with explicit authentication (401), CBAC authorization
 * (`layout` view or `system_settings` tool -> 403), and strict theme/code input validation.
 *
 * @package App\Core\Layout\Presentation\Api
 */
final readonly class LayoutApiController implements LayoutBlockProviderInterface
{
    use ApiResponseTrait;

    private const string IDENTIFIER_REGEX = '/^[a-zA-Z0-9_-]{1,64}$/';

    private LayoutRepositoryInterface $repository;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        LayoutRepositoryInterface|PDO $repositoryOrPdo,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = $repositoryOrPdo instanceof LayoutRepositoryInterface
            ? $repositoryOrPdo
            : new SqlLayoutRepository($repositoryOrPdo, $prefix);
    }

    /**
     * Handles GET `/api/v1/layout/positions/{code}` request with fail-close CBAC and theme validation.
     */
    public function positionBlocks(
        ServerRequestInterface $request,
        string $code,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $guardError = $this->authorizeRequest($request, $context) ?? $this->validatePositionParams($request, $code);
        if ($guardError !== null) {
            return $guardError;
        }

        $theme = (string) ($request->getQueryParams()['theme'] ?? 'authenticated');
        $blocks = $this->fetchPositionBlocksFromDb($code, $theme);

        return $this->buildJsonResponse($this->responseFactory, [
            'success'  => true,
            'status'   => true,
            'position' => $code,
            'theme'    => $theme,
            'blocks'   => $blocks,
        ]);
    }

    private function validatePositionParams(ServerRequestInterface $request, string $code): ?ResponseInterface
    {
        if (preg_match(self::IDENTIFIER_REGEX, $code) !== 1) {
            return $this->buildJsonResponse($this->responseFactory, [
                'success' => false,
                'status'  => false,
                'error'   => 'Invalid position code parameter.',
            ], 422);
        }
        $rawTheme = $request->getQueryParams()['theme'] ?? 'authenticated';
        if (!is_string($rawTheme) || preg_match(self::IDENTIFIER_REGEX, $rawTheme) !== 1) {
            return $this->buildJsonResponse($this->responseFactory, [
                'success' => false,
                'status'  => false,
                'error'   => 'Invalid theme parameter.',
            ], 422);
        }

        return null;
    }

    /** {@inheritdoc} */
    public function fetchPositionBlocksFromDb(string $positionCode, string $themeName): array
    {
        return $this->repository->findBlocksForPosition($positionCode, $themeName);
    }

    /**
     * Fetches active UI/CMS plugin definitions assigned to the given layout position and theme.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchPositionPluginsFromDb(string $positionCode, string $themeName = '*'): array
    {
        return $this->repository->findPluginsForPosition($positionCode, $themeName);
    }

    /**
     * Fetches a single UI/CMS plugin definition by key.
     *
     * @return array<string, mixed>|null
     */
    public function fetchPluginByKeyFromDb(string $widgetKey): ?array
    {
        return $this->repository->findPluginByKey($widgetKey);
    }

    public function hasConfiguredPluginsInDb(): bool
    {
        return $this->repository->hasConfiguredWidgets();
    }

    private function authorizeRequest(
        ServerRequestInterface $request,
        ?PermissionContext $context,
    ): ?ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->buildJsonResponse($this->responseFactory, [
                'success' => false,
                'status'  => false,
                'error'   => 'Authentication required.',
            ], 401);
        }

        $authorized = $this->permissionGuard !== null && (
            $this->permissionGuard->canView($ctx, 'layout_widgets')
            || $this->permissionGuard->canView($ctx, 'layout')
            || $this->permissionGuard->canTool($ctx, 'system_settings')
        );
        if (!$authorized) {
            return $this->buildJsonResponse($this->responseFactory, [
                'success' => false,
                'status'  => false,
                'error'   => 'Access denied: layout or system_settings capability required.',
            ], 403);
        }

        return null;
    }

    private function resolveContext(
        ServerRequestInterface $request,
        ?PermissionContext $context,
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }

        $attrCtx = $request->getAttribute('permission_context');
        if ($attrCtx instanceof PermissionContext) {
            return $attrCtx;
        }

        return $this->contextFactory !== null ? $this->contextFactory->createFromRequest($request) : null;
    }
}
