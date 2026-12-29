<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Panel\Automation\Integrations\Application\Service\IntegrationConnectionTestService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Pure Presentation REST API controller for `#80 Integrations` connectivity diagnostics
 * (`POST /api/v1/integrations/{id}/test`).
 */
final readonly class IntegrationsDiagnosticApiController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'integrations';
    private const string ERR_NOT_FOUND = 'Integration not found.';
    private const string ERR_FORBIDDEN = 'Forbidden.';

    public function __construct(
        private IntegrationConnectionTestService $testService,
        private ResponseFactoryInterface $factory,
        private ?PermissionGuard $permissionGuard = null
    ) {
    }

    public function test(ServerRequestInterface $request, PermissionContext $ctx, int $id): ResponseInterface
    {
        $query = $request->getQueryParams();
        $tier = isset($query['tier']) ? (string) $query['tier'] : null;
        if (($denied = $this->authorizeAndCheckBola($ctx, $id, $tier)) !== null) {
            return $denied;
        }

        $result = $this->testService->testConnection($id, $tier);
        if ($result === null) {
            return $this->jsonResponse($this->factory, ['success' => false, 'error' => self::ERR_NOT_FOUND], 404);
        }

        $ok = $result['status'] === 'success';

        return $this->jsonResponse($this->factory, [
            'success' => $ok,
            'data'    => $result,
            'message' => $result['message'],
        ], $ok ? 200 : 502);
    }

    private function authorizeAndCheckBola(
        PermissionContext $ctx,
        int $id,
        ?string $tier
    ): ?ResponseInterface {
        if (!$ctx->isAuthenticated()) {
            return $this->jsonResponse(
                $this->factory,
                ['success' => false, 'error' => 'Authentication required.'],
                401
            );
        }
        $hasModuleGrant = $this->permissionGuard !== null
            && $this->permissionGuard->canView($ctx, self::MODULE_NAME)
            && $this->permissionGuard->canAction($ctx, 'edit', self::MODULE_NAME);
        $record = $hasModuleGrant ? $this->testService->findIntegrationMetadata($id, $tier) : [];
        if (!$hasModuleGrant || ($record !== null && !$this->permissionGuard->canRecord($ctx, $record, 'edit'))) {
            return $this->jsonResponse($this->factory, ['success' => false, 'error' => self::ERR_FORBIDDEN], 403);
        }

        return $record === null
            ? $this->jsonResponse($this->factory, ['success' => false, 'error' => self::ERR_NOT_FOUND], 404)
            : null;
    }
}
