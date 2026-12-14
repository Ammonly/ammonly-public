<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Engine\Presentation\Api\Support\RemoteCrudAccessGuard;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Sends record pages of board-managed modules to their board when the record belongs to another tier.
 *
 * Modules with the `board_managed_cross_tier` capability (the menu) manage other tiers' records only in their own
 * board, through the module's signed API. The target tier does not serve generic record pages for them, so a
 * detail or edit link for such a record would always end in an error. The panel opens the module's board for that
 * tier instead; records of the panel's own tier keep their normal record pages.
 *
 * @package App\Core\Engine\Presentation\Web\Support
 */
final readonly class CrossTierBoardRedirectResolver
{
    public const string CAPABILITY = 'board_managed_cross_tier';

    public function __construct(
        private UniversalCrudService $crudService,
        private Psr17Factory $psr17 = new Psr17Factory()
    ) {
    }

    /** Redirects a record page request to the board, or returns null to render the record page as usual. */
    public function redirectFor(
        ServerRequestInterface $request,
        string $moduleName,
        PermissionContext $context,
        string $basePath
    ): ?ResponseInterface {
        $query = $request->getQueryParams();
        $raw = $query['level'] ?? ($query['tier'] ?? null);
        try {
            $url = $this->resolve($moduleName, is_string($raw) ? $raw : null, $context, $basePath);
        } catch (ModuleNotFoundException | PermissionDeniedException) {
            $url = null; // The record page answers these with its own 404 or 403.
        }

        return $url !== null ? $this->psr17->createResponse(302)->withHeader('Location', $url) : null;
    }

    /** Returns the board URL for the other tier when the record page cannot be served there, otherwise null. */
    public function resolve(
        string $moduleName,
        ?string $level,
        PermissionContext $context,
        string $basePath,
        ?AppTier $activeTier = null
    ): ?string {
        if (!BootstrapModuleCatalogConfig::hasCapability($moduleName, self::CAPABILITY)) {
            return null;
        }
        $cleanLevel = $level !== null && trim($level) !== '' ? trim($level) : null;
        $safeLevel = RemoteCrudAccessGuard::guardModuleAndLevel($this->crudService, $moduleName, $cleanLevel, $context);
        $target = $safeLevel !== null && trim($safeLevel) !== '' ? AppTier::tryFromProfile($safeLevel) : null;
        $active = $activeTier ?? (new TierPrefixResolver())->resolveTier();
        if ($target === null || $target->isControlPlane() || !$active->isControlPlane()) {
            return null;
        }
        $route = $this->crudService->getMetadataRepository()->findModule($moduleName)->routeUrl;

        return rtrim($basePath, '/') . '/' . ltrim($route, '/') . '?tier=' . rawurlencode($target->value);
    }
}
