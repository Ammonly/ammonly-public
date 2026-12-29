<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared fail-close CBAC authorization guard for all `/api/v1/tax/*` controllers.
 *
 * @package App\Modules\Panel\Finance\Taxes\Presentation\Api
 */
trait TaxApiAuthorizationTrait
{
    private function authorizeTaxRequest(
        ServerRequestInterface $request,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
        ?string $action = null,
    ): ?ResponseInterface {
        $ctx = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request->getAttribute('permission_context');
        if (!$ctx instanceof PermissionContext || !$ctx->isAuthenticated()) {
            return $this->jsonError($factory, 'Authentication required.', 401);
        }

        $allowed = $guard !== null
            && $guard->canView($ctx, 'taxes')
            && ($action === null || $guard->canAction($ctx, $action, 'taxes'));

        return $allowed ? null : $this->jsonError($factory, 'Forbidden: Insufficient permissions.', 403);
    }
}
