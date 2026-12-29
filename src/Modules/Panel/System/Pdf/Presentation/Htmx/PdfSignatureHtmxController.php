<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Panel\System\Pdf\Application\Service\PdfSignatureService;
use App\Modules\Panel\System\Pdf\Application\Service\PdfSignatureServiceInterface;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * HTMX Controller for Handwritten Canvas Signature Capture Modals.
 *
 * @package App\Modules\Panel\System\Pdf\Presentation\Htmx
 */
final readonly class PdfSignatureHtmxController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=UTF-8';
    private const string MODULE_PATTERN = '/^[a-z0-9_]{2,64}$/';

    /**
     * PdfSignatureHtmxController constructor.
     *
     * @param TwigEnvironment                   $twig             Twig template engine.
     * @param ResponseFactoryInterface          $responseFactory  PSR-17 response factory.
     * @param PdfSignatureServiceInterface|null $signatureService Signature service.
     * @param PermissionGuard|null              $permissionGuard  Central permission guard.
     * @param UniversalCrudServiceInterface|null $crudService     Permission-aware CRUD service.
     * @param PermissionContextFactory|null     $contextFactory   Permission context factory.
     */
    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?PdfSignatureServiceInterface $signatureService = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?UniversalCrudServiceInterface $crudService = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /**
     * Renders handwritten signature pad modal dialog.
     *
     * @param ServerRequestInterface $request HTTP request.
     * @return ResponseInterface Modal HTML snippet.
     */
    public function modalSignature(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();
        $module = strtolower(trim((string) ($params['module'] ?? 'tickets')));
        $recordId = (int) ($params['record_id'] ?? 0);
        $signerRole = (string) ($params['role'] ?? 'user');

        if (preg_match(self::MODULE_PATTERN, $module) !== 1) {
            return $this->htmlAlert('Invalid module name.', 422);
        }

        $ctx = $this->resolveContext($request);
        $denied = match (true) {
            !$ctx->isAuthenticated() => $this->htmlAlert('Authentication required.', 401),
            !$this->isSignatureAuthorized($ctx, $module, $recordId) =>
                $this->htmlAlert('Permission denied for signature capture.', 403),
            default => null,
        };
        if ($denied !== null) {
            return $denied;
        }

        $html = $this->twig->render('modules/pdf_templates/partials/modal_signature.twig', [
            'module_name' => $module,
            'record_id'   => $recordId,
            'signer_role' => $signerRole,
        ]);

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }

    /**
     * Handles submission of handwritten canvas signature (Base64 data URI).
     *
     * @param ServerRequestInterface $request HTTP request.
     * @return ResponseInterface Success toast or error alert.
     */
    public function saveSignature(ServerRequestInterface $request): ResponseInterface
    {
        $data = RequestValidationService::extractBody($request);

        $module = strtolower(trim((string) ($data['module_name'] ?? $data['module'] ?? 'tickets')));
        $recordId = (int) ($data['record_id'] ?? 0);
        $signatureData = (string) ($data['signature_data'] ?? '');

        if (preg_match(self::MODULE_PATTERN, $module) !== 1) {
            return $this->htmlAlert('Invalid module name.', 422);
        }

        $authError = $this->authorizeSignatureSave($request, $module, $recordId, $ctx);
        if ($authError !== null) {
            return $authError;
        }

        return $this->validateAndPersist($module, $recordId, $signatureData, $ctx) ?? $this->renderSuccessToast();
    }

    private function authorizeSignatureSave(
        ServerRequestInterface $request,
        string $module,
        int $recordId,
        ?PermissionContext &$ctx
    ): ?ResponseInterface {
        $ctx = null;
        $resolved = $this->resolveContext($request);
        if (!$resolved->isAuthenticated()) {
            return $this->htmlAlert('Authentication required.', 401);
        }
        $ctx = $resolved;

        return $this->isSignatureAuthorized($resolved, $module, $recordId)
            ? null
            : $this->htmlAlert('Permission denied to update record signature.', 403);
    }

    private function validateAndPersist(
        string $module,
        int $recordId,
        string $signatureData,
        ?PermissionContext $ctx
    ): ?ResponseInterface {
        if ($this->signatureService === null) {
            return strlen($signatureData) > PdfSignatureService::MAX_SIGNATURE_PAYLOAD_BYTES
                ? $this->htmlAlert('Signature payload exceeds maximum allowed size.', 422)
                : null;
        }

        if ($recordId <= 0 || !PdfSignatureService::isValidPngDataUri($signatureData)) {
            return $this->htmlAlert('Invalid or oversized PNG signature payload.', 422);
        }

        $saved = $ctx !== null
            ? $this->signatureService->persistSignature($module, $recordId, $signatureData, $ctx)
            : $this->signatureService->persistSignature($module, $recordId, $signatureData);

        return $saved ? null : $this->htmlAlert('Signature could not be saved for this record.', 422);
    }

    private function isSignatureAuthorized(PermissionContext $ctx, string $module, int $recordId): bool
    {
        if (
            $this->permissionGuard === null
            || $recordId <= 0
            || !$ctx->isAuthenticated()
            || !$this->permissionGuard->canField($ctx, $module, 'signature_data', 'write')
        ) {
            return false;
        }

        if ($this->crudService === null) {
            return false;
        }

        $authorized = false;
        try {
            $record = $this->crudService->read($module, $recordId, $ctx);
            $authorized = ((int) ($record['special_access'] ?? 1)) === 1
                && $this->permissionGuard->canRecord($ctx, ['module_name' => $module] + $record, 'edit');
        } catch (Exception $e) {
            error_log('[PdfSignatureHtmxController] record read denied: ' . $e->getMessage());
        }

        return $authorized;
    }

    private function resolveContext(ServerRequestInterface $request): PermissionContext
    {
        $attr = $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        $factory = $this->contextFactory ?? new PermissionContextFactory();

        return $factory->createFromRequest($request);
    }

    private function renderSuccessToast(): ResponseInterface
    {
        $toastHtml = '<div class="alert alert-success alert-dismissible mb-0" role="alert">'
            . '<div class="d-flex">'
            . '<div><h4 class="alert-title">Signature saved successfully!</h4>'
            . '<div class="text-secondary">'
            . 'The captured signature will be included in the generated PDF.'
            . '</div></div></div>'
            . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>'
            . '</div>';

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML)
            ->withHeader('HX-Trigger', 'signatureSaved');
        $response->getBody()->write($toastHtml);

        return $response;
    }

    private function htmlAlert(string $message, int $status): ResponseInterface
    {
        $safe = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write('<div class="alert alert-danger mb-0">' . $safe . '</div>');

        return $response;
    }
}
