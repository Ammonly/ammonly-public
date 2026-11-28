<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\ModuleBuilder\Application\Service\ModuleBuilderServiceInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Web Controller rendering the interactive Module & Field Builder wizard views.
 *
 * @package App\Core\ModuleBuilder\Presentation\Web
 */
final readonly class ModuleBuilderWebController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=UTF-8';

    /**
     * @param ModuleBuilderServiceInterface $builderService  Module builder service.
     * @param TwigEnvironment               $twig            Twig template engine.
     * @param Psr17Factory                  $psr17           PSR-17 response factory.
     * @param string                        $appProfile      Active application profile.
     * @param PermissionGuard|null          $permissionGuard Central permission guard.
     */
    public function __construct(
        private ModuleBuilderServiceInterface $builderService,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17,
        private string $appProfile = 'admin',
        private ?PermissionGuard $permissionGuard = null
    ) {
    }

    /**
     * GET /system/modules/builder/new
     */
    public function actionNew(?PermissionContext $context = null): ResponseInterface
    {
        $denied = $this->guardRequest($context, 'create');
        if ($denied !== null || $context === null) {
            return $denied ?? $this->psr17->createResponse(403);
        }

        try {
            $metadata = $this->builderService->getBuilderMetadata($context);

            $html = $this->twig->render('module_builder/builder_layout.twig', [
                'mode' => 'new',
                'module_id' => null,
                'metadata' => $metadata,
                'existing_schema' => null,
                'app_profile' => $this->appProfile,
            ]);

            $response = $this->htmlResponse($html);
        } catch (PermissionDeniedException) {
            $response = $this->psr17->createResponse(403);
        } catch (\Exception $e) {
            error_log('[ModuleBuilderWebController] Error: ' . $e->getMessage());
            $response = $this->htmlResponse('An unexpected error occurred while loading module builder.', 500);
        }

        return $response;
    }

    /**
     * GET /system/modules/{id}/builder
     */
    public function actionEdit(
        int $id,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $denied = $this->guardRequest($context, 'edit');
        if ($denied !== null || $context === null) {
            return $denied ?? $this->psr17->createResponse(403);
        }

        try {
            $schema = $this->builderService->getModuleDefinition($id, $context);
            $metadata = $this->builderService->getBuilderMetadata($context);

            $html = $this->twig->render('module_builder/builder_layout.twig', [
                'mode' => 'edit',
                'module_id' => $id,
                'metadata' => $metadata,
                'existing_schema' => $schema->toArray(),
                'app_profile' => $this->appProfile,
            ]);

            $response = $this->htmlResponse($html);
        } catch (PermissionDeniedException) {
            $response = $this->psr17->createResponse(403);
        } catch (\Exception) {
            $response = $this->psr17->createResponse(404);
        }

        return $response;
    }

    private function guardRequest(?PermissionContext $context, string $action): ?ResponseInterface
    {
        if ($context === null) {
            return $this->psr17->createResponse(403);
        }
        if (!$context->isAuthenticated()) {
            return $this->psr17->createResponse(302)->withHeader('Location', '/auth/login');
        }

        return $this->canAccessBuilder($context, $action) ? null : $this->psr17->createResponse(403);
    }

    private function canAccessBuilder(PermissionContext $context, string $action): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canTool($context, 'module_builder')
            || $this->permissionGuard->canAction($context, $action, 'system_modules');
    }

    /**
     * Helper creating standardized HTML response.
     */
    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->psr17->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
