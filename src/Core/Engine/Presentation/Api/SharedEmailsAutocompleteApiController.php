<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SharedEmailsAutocompleteService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller serving `GET /api/v1/engine/shared-emails/autocomplete` for UIType 7009.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class SharedEmailsAutocompleteApiController
{
    use ApiResponseTrait;

    private ResponseFactoryInterface $factory;

    public function __construct(
        private ?SharedEmailsAutocompleteService $service = null,
        ?ResponseFactoryInterface $factory = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
    }

    public function autocomplete(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        if (!$context->isAuthenticated()) {
            return $this->buildJsonResponse($this->factory, [
                'success' => false,
                'error'   => ['code' => 'UNAUTHORIZED', 'message' => 'Authentication required.'],
            ], 401);
        }

        $isCmsActor = AppTier::tryFromTierId($context->actorTierId)?->hasCapability('cms') === true;
        [$canContacts, $canUsers] = $isCmsActor
            ? [false, false]
            : $this->resolveDirectoryVisibility($context);
        if (!$canContacts && !$canUsers) {
            $msg = $isCmsActor
                ? 'Directory autocomplete is forbidden on storefront.'
                : 'Insufficient directory read permissions.';

            return $this->buildJsonResponse($this->factory, [
                'success' => false,
                'error'   => ['code' => 'FORBIDDEN', 'message' => $msg],
            ], 403);
        }

        $params = $request->getQueryParams();
        $query = isset($params['q']) && is_scalar($params['q']) ? (string) $params['q'] : '';
        $limit = min(25, max(1, (int) ($params['limit'] ?? 10)));
        $items = $this->service !== null
            ? $this->service->search($query, $limit, $context, $canContacts, $canUsers)
            : [];

        return $this->buildJsonResponse($this->factory, [
            'success' => true,
            'data'    => $items,
            'meta'    => ['count' => count($items), 'limit' => $limit],
        ], 200);
    }

    /**
     * @return array{0: bool, 1: bool}
     */
    private function resolveDirectoryVisibility(PermissionContext $context): array
    {
        if ($this->permissionGuard === null) {
            return [false, false];
        }

        $canContacts = $this->permissionGuard->canView($context, 'module', 'contacts');
        $canUsers = $this->permissionGuard->canView($context, 'module', 'users')
            || $this->permissionGuard->canView($context, 'module', 'system_users');

        return [$canContacts, $canUsers];
    }
}
