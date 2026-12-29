<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Modules\Workspace\Start\Users\Application\Service\UiModeResolver;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * UI Mode Web Controller.
 *
 * Handles runtime switching between Mobile and Standard desktop presentation modes.
 *
 * @package App\Modules\Workspace\Start\Users\Presentation\Web
 */
final readonly class UiModeWebController
{
    private const string ROUTE_DASHBOARD = '/dashboard';

    /**
     * UiModeWebController constructor.
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?SessionInterface $session = null
    ) {
    }

    /**
     * Toggles the active UI mode and redirects back to previous view or dashboard.
     */
    public function switchMode(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();
        $rawMode = is_string($params['mode'] ?? null) ? (string) $params['mode'] : '';
        $mode = UiModeResolver::sanitize($rawMode);

        if ($this->session !== null) {
            $this->session->set('user_ui_mode', $mode);
        }

        $referer = $request->getHeaderLine('Referer');
        $currentHost = $request->getUri()->getHost();
        $target = SafeRedirectPathNormalizer::normalizeReferer(
            $referer,
            $currentHost,
            self::ROUTE_DASHBOARD
        );
        if (str_contains($target, '/login')) {
            $target = self::ROUTE_DASHBOARD;
        }

        $tier = UiPreferencesContract::resolveTier($request, $this->session);
        $isHttps = \App\Core\Security\Http\ClientIpResolver::isHttps($request);

        return $this->responseFactory->createResponse(302)
            ->withHeader('Location', $target)
            ->withAddedHeader('Set-Cookie', UiModeResolver::createCookieHeader($mode, $tier, $isHttps));
    }
}
