<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ResolvedApiRouteContext;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Step-Up Sudo Re-Authentication Middleware for Destructive Control-Plane Operations (`ASVS V8.1.4`).
 *
 * Requires fresh interactive re-authentication (`sudo_confirmed_at` within TTL or verified
 * `sudo_verified` attribute) when session-authenticated operators mutate critical security
 * resources (`system_api`, `system_profiles`, `system_access`, `cluster/join`, `debugging/toggle`).
 *
 * @package App\Core\Api\Middleware
 */
final readonly class StepUpSudoMiddleware implements MiddlewareInterface
{
    use ApiResponseTrait;

    public const int DEFAULT_SUDO_TTL_SECONDS = 900;
    public const string SESSION_KEY_SUDO_AT = 'sudo_confirmed_at';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?SessionInterface $session = null,
        private int $sudoTtlSeconds = self::DEFAULT_SUDO_TTL_SECONDS,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $resolved = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        $requiresSudo = ($resolved instanceof ResolvedApiRouteContext && $resolved->requiresStepUpSudo)
            || $request->getAttribute('requires_step_up_sudo') === true;

        if (!$requiresSudo || !$this->isInteractiveSessionAuth($request)) {
            return $handler->handle($request);
        }

        if ($this->hasValidSudoConfirmation($request)) {
            return $handler->handle($request);
        }

        return $this->jsonError(
            $this->responseFactory,
            'Step-up sudo confirmation is required before executing this privileged operation.',
            403,
            ['code' => 'STEP_UP_SUDO_REQUIRED']
        );
    }

    private function isInteractiveSessionAuth(ServerRequestInterface $request): bool
    {
        if (
            $request->getAttribute('tier_signature_verified') === true
            || $request->getAttribute('internal_subrequest') === true
        ) {
            return false;
        }

        return $request->getAttribute('auth_type') === 'session';
    }

    private function hasValidSudoConfirmation(ServerRequestInterface $request): bool
    {
        if ($request->getAttribute('sudo_verified') === true) {
            return true;
        }

        $sudoAt = $this->session?->get(self::SESSION_KEY_SUDO_AT);
        $reAuthAt = $this->session?->get(ReAuthenticationService::SESSION_AUTH_TIME_KEY);
        $confirmedAt = (is_numeric($sudoAt) && (int) $sudoAt > 0) ? (int) $sudoAt : $reAuthAt;
        if (!is_numeric($confirmedAt) || (int) $confirmedAt <= 0) {
            return false;
        }

        return (time() - (int) $confirmedAt) <= $this->sudoTtlSeconds;
    }
}
