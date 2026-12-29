<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Modules\Panel\Finance\Taxes\Application\Service\TaxApplicationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Web Controller for Tax Settings management accessible from App Admin in user context.
 */
final readonly class TaxSettingsWebController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';
    private const string MODULE_NAME = 'taxes';

    public function __construct(
        private TaxApplicationService $taxService,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        private ?InstanceContextManagerInterface $instanceManager = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?SessionInterface $session = null,
    ) {
    }

    /**
     * Display Tax Settings Management Center (GET /settings/taxes).
     */
    public function index(?ServerRequestInterface $request = null): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $activeInstance = $this->instanceManager?->getActiveInstance();

        $rates = $this->taxService->getTaxRates();
        $groups = $this->taxService->getTaxGroups();
        $rules = $this->taxService->getTaxRules();

        $viewData = [
            'rates' => $rates,
            'groups' => $groups,
            'rules' => $rules,
            'tax_settings' => $this->taxService->getEngineSettings(),
            'page_title' => 'Tax & VAT Management',
            'active_instance' => $activeInstance,
        ];
        if ($request !== null) {
            return (new \App\Core\Engine\Presentation\Web\Support\CentralModuleWorkspaceRenderer(
                $this->twig,
                $this->psr17Factory
            ))->renderStandaloneWorkspace($request, self::MODULE_NAME, 'tax/index.twig', $viewData);
        }

        return $this->htmlResponse($this->twig->render('tax/index.twig', $viewData));
    }

    private function authorize(?ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->permissionGuard === null) {
            return $this->htmlResponse('Forbidden', 403);
        }

        $attrCtx = $request?->getAttribute('permission_context');
        $ctx = $attrCtx instanceof PermissionContext ? $attrCtx : $this->resolveContext($request);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->htmlResponse('Unauthorized', 401);
        }

        return $this->permissionGuard->canView($ctx, self::MODULE_NAME)
            ? null
            : $this->htmlResponse('Forbidden', 403);
    }

    private function resolveContext(?ServerRequestInterface $request): ?PermissionContext
    {
        $session = $this->session ?? SecurityAndTemplateConfigurator::getActiveSession();
        if ($request !== null) {
            return (new PermissionContextFactory($session))->createFromRequest($request);
        }
        $user = $session?->get('user');

        return (is_array($user) && !empty($user['id'])) ? PermissionContext::fromSession($user, '127.0.0.1') : null;
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
