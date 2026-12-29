<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Desk\Documents\Application\DTO\AssignDocumentsFolderDto;
use App\Modules\Workspace\Desk\Documents\Application\DTO\DocumentFolderSaveDto;
use App\Modules\Workspace\Desk\Documents\Application\Service\DocumentFolderService;
use App\Modules\Workspace\Desk\Documents\Domain\Exception\DocumentNotFoundException;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller for hierarchical Document Folders (`/api/v1/documents/folders*`).
 *
 * Strictly enforces centralized `RequestValidationService` DTO hydration and `DocumentFolderService` CBAC/BOLA.
 */
final readonly class DocumentFolderApiController
{
    use ApiResponseTrait;

    private const string ERR_VALIDATION_FAILED = 'Validation failed.';

    private RequestValidationService $validationService;

    public function __construct(
        private DocumentFolderService $folderService,
        private ResponseFactoryInterface $factory,
        ?RequestValidationService $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * Dispatches `/api/v1/documents/folders*` routes or returns `null` when path does not match.
     */
    public function dispatch(
        string $path,
        ServerRequestInterface $request,
        ?PermissionContext $ctx
    ): ?ResponseInterface {
        if (!str_starts_with($path, '/api/v1/documents/folders')) {
            return null;
        }
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->factory, 'Authentication required.', 401);
        }

        $method = strtoupper($request->getMethod());
        $response = null;
        if ($path === '/api/v1/documents/folders') {
            $response = match ($method) {
                'GET'   => $this->actionTree($ctx),
                'POST'  => $this->actionCreate($request, $ctx),
                default => $this->factory->createResponse(405),
            };
        } elseif ($path === '/api/v1/documents/folders/assign') {
            $response = $method === 'POST'
                ? $this->actionAssign($request, $ctx)
                : $this->factory->createResponse(405);
        } elseif (preg_match('#^/api/v1/documents/folders/(\d+)$#', $path, $m) === 1) {
            $folderId = (int) $m[1];
            $response = match ($method) {
                'PUT', 'PATCH' => $this->actionUpdate($request, $folderId, $ctx),
                'DELETE'       => $this->actionDelete($folderId, $ctx),
                default        => $this->factory->createResponse(405),
            };
        }

        return $response;
    }

    /** Returns the full Document Folder hierarchy with rolled-up counts. */
    public function actionTree(PermissionContext $ctx): ResponseInterface
    {
        try {
            return $this->jsonSuccess($this->factory, $this->folderService->getFolderTree($ctx));
        } catch (Exception $e) {
            return $this->mapFolderException($e);
        }
    }

    /** Creates a new Document Folder or subfolder. */
    public function actionCreate(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $validated = $this->validationService->validateRequest($request, DocumentFolderSaveDto::class);
        if (!$validated->isValid || !$validated->dto instanceof DocumentFolderSaveDto) {
            return $this->jsonError($this->factory, self::ERR_VALIDATION_FAILED, 422, $validated->getErrors());
        }

        try {
            $created = $this->folderService->createFolder($validated->dto, $ctx);
            return $this->jsonSuccess($this->factory, $created, 201);
        } catch (Exception $e) {
            return $this->mapFolderException($e);
        }
    }

    /** Updates an existing Document Folder. */
    public function actionUpdate(
        ServerRequestInterface $request,
        int $folderId,
        PermissionContext $ctx
    ): ResponseInterface {
        $validated = $this->validationService->validateRequest($request, DocumentFolderSaveDto::class);
        if (!$validated->isValid || !$validated->dto instanceof DocumentFolderSaveDto) {
            return $this->jsonError($this->factory, self::ERR_VALIDATION_FAILED, 422, $validated->getErrors());
        }

        try {
            $updated = $this->folderService->updateFolder($folderId, $validated->dto, $ctx);
            return $this->jsonSuccess($this->factory, $updated);
        } catch (Exception $e) {
            return $this->mapFolderException($e);
        }
    }

    /** Soft-deletes a Document Folder and detaches its contents. */
    public function actionDelete(int $folderId, PermissionContext $ctx): ResponseInterface
    {
        try {
            $this->folderService->deleteFolder($folderId, $ctx);
            return $this->jsonSuccess($this->factory, ['deleted' => true, 'id' => $folderId]);
        } catch (Exception $e) {
            return $this->mapFolderException($e);
        }
    }

    /** Assigns one or more Documents to a target Folder (or clears assignment). */
    public function actionAssign(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $validated = $this->validationService->validateRequest($request, AssignDocumentsFolderDto::class);
        if (!$validated->isValid || !$validated->dto instanceof AssignDocumentsFolderDto) {
            return $this->jsonError($this->factory, self::ERR_VALIDATION_FAILED, 422, $validated->getErrors());
        }

        try {
            $updatedCount = $this->folderService->assignDocuments($validated->dto, $ctx);
            return $this->jsonSuccess($this->factory, ['updated_count' => $updatedCount]);
        } catch (Exception $e) {
            return $this->mapFolderException($e);
        }
    }

    private function mapFolderException(Exception $e): ResponseInterface
    {
        if (
            !$e instanceof PermissionDeniedException
            && !$e instanceof DocumentNotFoundException
            && !$e instanceof ValidationException
        ) {
            error_log('[DocumentFolderApiController] Unexpected failure: ' . $e->getMessage());
        }

        return match (true) {
            $e instanceof PermissionDeniedException => $this->jsonError($this->factory, $e->getMessage(), 403),
            $e instanceof DocumentNotFoundException => $this->jsonError($this->factory, $e->getMessage(), 404),
            $e instanceof ValidationException => $this->jsonError(
                $this->factory,
                self::ERR_VALIDATION_FAILED,
                422,
                $e->getErrors()
            ),
            default => $this->jsonError($this->factory, 'Document folder operation failed.', 500),
        };
    }
}
