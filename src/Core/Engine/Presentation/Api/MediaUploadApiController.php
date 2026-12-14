<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\ImageUploadServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Exception;

/**
 * Media Upload API Controller.
 *
 * REST and HTMX endpoint for asynchronous multi-image uploads and thumbnail generation.
 *
 * Handled routes:
 *   POST /api/v1/engine/media/upload
 *   POST /htmx/engine/media/upload
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class MediaUploadApiController implements MediaUploadApiControllerInterface
{
    use ApiResponseTrait;

    public function __construct(
        private ImageUploadServiceInterface $uploadService,
        private Psr17Factory $psr17,
        private ?PermissionGuard $guard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /**
     * Handles upload of one or multiple image files.
     *
     * @param ServerRequestInterface $request Incoming HTTP request.
     * @param PermissionContext|null $context Optional security context.
     * @return ResponseInterface JSON API response.
     */
    public function actionUpload(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $authError = $this->guardUploadAccess($request, $this->resolveContext($request, $context));
        if ($authError !== null) {
            return $authError;
        }

        $filesToProcess = $this->collectUploadedFiles($request->getUploadedFiles());
        if ($filesToProcess === []) {
            return $this->jsonError($this->psr17, 'No image files were provided in the upload request.', 400);
        }

        $results = [];
        $errors = [];

        foreach ($filesToProcess as $file) {
            try {
                $results[] = $this->uploadService->uploadImage($file, 'media');
            } catch (Exception $e) {
                $clientName = $file->getClientFilename() ?? 'unknown';
                $errors[] = "{$clientName}: " . DatabaseErrorSanitizer::sanitizeMessage($e);
            }
        }

        return ($results === [] && $errors !== [])
            ? $this->jsonError($this->psr17, implode('; ', $errors), 400)
            : $this->jsonSuccess($this->psr17, ['files' => $results, 'errors' => $errors]);
    }

    private function guardUploadAccess(ServerRequestInterface $request, ?PermissionContext $ctx): ?ResponseInterface
    {
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, 'Authentication required.', 401);
        }

        return $this->isUploadPermitted($request, $ctx)
            ? null
            : $this->jsonError($this->psr17, 'Access denied.', 403);
    }

    private function isUploadPermitted(ServerRequestInterface $request, PermissionContext $ctx): bool
    {
        if ($this->guard === null) {
            return false;
        }
        if ($this->guard->canAction($ctx, 'upload', 'media')) {
            return true;
        }
        $rawMod = $request->getQueryParams()['module'] ?? '';
        $targetModule = is_string($rawMod) ? trim($rawMod) : '';

        return $targetModule !== ''
            && ($this->guard->canAction($ctx, 'create', $targetModule)
                || $this->guard->canAction($ctx, 'edit', $targetModule));
    }

    private function resolveContext(
        ServerRequestInterface $request,
        ?PermissionContext $context,
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }
        $attr = $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return $this->contextFactory?->createFromRequest($request);
    }

    /**
     * Collects all PSR-7 UploadedFileInterface instances from the uploaded tree.
     *
     * @param array<string, mixed> $uploadedFiles Request files array.
     * @return array<int, UploadedFileInterface> Flat array of valid uploaded files.
     */
    private function collectUploadedFiles(array $uploadedFiles): array
    {
        $list = [];

        foreach ($uploadedFiles as $entry) {
            if ($entry instanceof UploadedFileInterface) {
                $list[] = $entry;
            } elseif (is_array($entry)) {
                $subFiles = $this->collectUploadedFiles($entry);
                if (!empty($subFiles)) {
                    array_push($list, ...$subFiles);
                }
            }
        }

        return $list;
    }
}
