<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Translation\Presentation\Twig\TwigTranslationExtension;
use App\Modules\Panel\Server\About\Application\Service\LicenseCatalogService;
use App\Modules\Panel\Server\About\Application\Service\SystemLibrariesLoader;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * About Licenses and Libraries Web Controller.
 *
 * Dedicated HTML controller rendering the official Ammonly license terms (with unofficial Polish translation toggle)
 * or the Composer & frontend library dependency catalog.
 *
 * @package App\Modules\Panel\Server\About\Presentation\Web
 */
final readonly class AboutLicensesWebController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=UTF-8';

    private LicenseCatalogService $catalogService;

    /**
     * AboutLicensesWebController constructor.
     *
     * @param TwigEnvironment            $twig              Twig template engine.
     * @param Psr17Factory               $psr17Factory      PSR-17 response factory.
     * @param string|null                $installedJsonPath Optional path to installed.json.
     * @param string|null                $licensePath       Optional path to primary LICENSE file.
     * @param bool                       $includeFrontend   Whether to include frontend libraries in catalog.
     * @param string|null                $termsPath         Optional path to licenses/TERMS.md file.
     * @param string|null                $gplPath           Optional path to licenses/LICENSE-GPL file.
     * @param LicenseCatalogService|null $catalogService    Optional structured license catalog builder.
     * @param PermissionGuard|null       $permissionGuard   Centralized CBAC guard.
     */
    public function __construct(
        private TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        private ?string $installedJsonPath = null,
        private ?string $licensePath = null,
        private bool $includeFrontend = true,
        private ?string $termsPath = null,
        private ?string $gplPath = null,
        ?LicenseCatalogService $catalogService = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->catalogService = $catalogService ?? new LicenseCatalogService();
    }

    /**
     * Renders dedicated view based on requested route URL path.
     *
     * @param ServerRequestInterface $request PSR-7 Server request.
     * @return ResponseInterface PSR-7 HTML response.
     */
    public function index(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        return str_contains($request->getUri()->getPath(), 'libraries')
            ? $this->renderLibrariesView($request)
            : $this->renderLicenseView($request);
    }

    private function authorize(ServerRequestInterface $request): ?ResponseInterface
    {
        $ctx = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request->getAttribute('permission_context');
        if (!$ctx instanceof PermissionContext || !$ctx->isAuthenticated()) {
            return $this->buildErrorResponse('Authentication required.', 401);
        }
        $isLibraries = str_contains($request->getUri()->getPath(), 'libraries');
        $allowed = $this->permissionGuard !== null
            && ($isLibraries
                ? $this->permissionGuard->canView($ctx, 'about_libraries')
                : ($this->permissionGuard->canView($ctx, 'about_licenses')
                    || $this->permissionGuard->canView($ctx, 'about')));

        return $allowed ? null : $this->buildErrorResponse('Access denied: insufficient permissions.', 403);
    }

    private function buildErrorResponse(string $message, int $status): ResponseInterface
    {
        $tpl = $status === 403 && $this->twig->getLoader()->exists('layouts/error.twig') ? 'layouts/error.twig' : null;
        $body = $tpl !== null
            ? $this->twig->render($tpl, [
                'statusCode' => 403, 'errorTitle' => 'Access Denied',
                'errorMessage' => $message, 'pageTitle' => 'Access Denied',
            ])
            : '<div class="alert alert-danger" role="alert">'
                . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($body);

        return $response;
    }

    /**
     * Renders official Ammonly Platform license terms view (EN binding + PL unofficial translation).
     *
     * @param ServerRequestInterface $request PSR-7 Server request.
     * @return ResponseInterface PSR-7 HTML response.
     */
    private function renderLicenseView(ServerRequestInterface $request): ResponseInterface
    {
        $activeLocale = $this->resolveActiveLocale($request);
        $viewData = $this->catalogService->buildLicenseViewData(
            $activeLocale,
            $this->licensePath,
            $this->termsPath,
            $this->gplPath
        );

        return (new \App\Core\Engine\Presentation\Web\Support\CentralModuleWorkspaceRenderer(
            $this->twig,
            $this->psr17Factory
        ))->renderStandaloneWorkspace($request, 'about_licenses', 'about/license.twig', [
            'page_title'    => 'License',
            'system_name'   => 'Ammonly Platform',
            'license_type'  => 'BUSL-1.1 -> GPL-3.0',
            'copyright'     => 'Copyright (c) 2026 Ammonly',
            'license_files' => 'LICENSE, licenses/TERMS.md, licenses/LICENSE-GPL',
            ...$viewData,
        ], null, 'tree', self::HTML_CONTENT_TYPE);
    }

    /**
     * Resolves active locale from query string (`?license_lang=en|pl`), Twig translator extension, or globals.
     */
    private function resolveActiveLocale(ServerRequestInterface $request): string
    {
        $queryLocale = $request->getQueryParams()['license_lang'] ?? null;
        if (is_string($queryLocale) && in_array($queryLocale, ['en', 'pl'], true)) {
            return $queryLocale;
        }

        if ($this->twig->hasExtension(TwigTranslationExtension::class)) {
            /** @var TwigTranslationExtension $extension */
            $extension = $this->twig->getExtension(TwigTranslationExtension::class);

            return $extension->getTranslator()->getLocale();
        }

        $globals = $this->twig->getGlobals();

        return is_string($globals['current_locale'] ?? null) ? $globals['current_locale'] : 'en';
    }

    /**
     * Renders software library dependencies catalog view.
     *
     * @return ResponseInterface PSR-7 HTML response.
     */
    private function renderLibrariesView(ServerRequestInterface $request): ResponseInterface
    {
        $packages = SystemLibrariesLoader::load($this->installedJsonPath, $this->includeFrontend);
        $backendCount = 0;
        $frontendCount = 0;

        foreach ($packages as $pkg) {
            if (($pkg['category'] ?? '') === 'frontend') {
                $frontendCount++;
            } else {
                $backendCount++;
            }
        }

        return (new \App\Core\Engine\Presentation\Web\Support\CentralModuleWorkspaceRenderer(
            $this->twig,
            $this->psr17Factory
        ))->renderStandaloneWorkspace($request, 'about_libraries', 'about/libraries.twig', [
            'packages'       => $packages,
            'total_count'    => count($packages),
            'backend_count'  => $backendCount,
            'frontend_count' => $frontendCount,
            'page_title'     => 'Libraries & Dependencies',
        ], null, 'tree', self::HTML_CONTENT_TYPE);
    }
}
