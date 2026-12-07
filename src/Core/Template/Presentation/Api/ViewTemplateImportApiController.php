<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\TwigLoaderPathRegistrar;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Security\StepUp\Policy\HighRiskAdminSudoGate;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Template\Application\Importer\ShellTemplatePackageImporter;
use App\Core\Template\Application\Importer\TemplatePackageImportException;
use App\Core\Template\Application\Service\ClusterTemplatePackageDispatcher;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Template\Presentation\Dto\ClusterImportTemplatePackageRequestDto;
use App\Core\Template\Presentation\Dto\ImportTemplatePackageRequestDto;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * REST API Controller handling `.zip` shell template package imports for `#1080` (`view_templates`).
 *
 * Strictly Presentation-isolated: delegates archive inspection, transpilation, and persistence
 * to `ShellTemplatePackageImporter` while enforcing authentication, positive CBAC (`canAction`),
 * declarative Profile MFA (`mfa_create`), and centralized DTO validation (`RequestValidationService`).
 */
final readonly class ViewTemplateImportApiController
{
    use ApiResponseTrait;

    private const int MAX_UPLOAD_BYTES = 26_214_400;

    private RequestValidationService $validator;
    private ClusterTemplatePackageDispatcher $clusterDispatcher;

    public function __construct(
        private ShellTemplatePackageImporter $importer,
        private PermissionGuard $permissionGuard,
        private ResponseFactoryInterface $responseFactory,
        private string $basePath,
        ?RequestValidationService $validator = null,
        private ?ProfileMfaPermissionRepositoryInterface $profileMfaRepo = null,
        private ?SudoModeMiddleware $sudoMiddleware = null,
        ?ClusterTemplatePackageDispatcher $clusterDispatcher = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
        $this->clusterDispatcher = $clusterDispatcher ?? new ClusterTemplatePackageDispatcher($this->basePath);
    }

    public function createCloneController(): ViewTemplateCloneApiController
    {
        return new ViewTemplateCloneApiController(
            $this->importer->createStorefrontCloneService(),
            $this->permissionGuard,
            $this->responseFactory,
            $this->validator,
            $this->sudoMiddleware
        );
    }

    public function import(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $guardResponse = $this->authorizeImportRequest($request, $ctx);
        if ($guardResponse !== null) {
            return $guardResponse;
        }

        $validation = $this->validator->validateRequest($request, ImportTemplatePackageRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof ImportTemplatePackageRequestDto) {
            return $this->json([
                'success' => false,
                'error'   => 'Validation failed.',
                'errors'  => $validation->getErrors(),
            ], 422);
        }

        $upload = $this->extractUploadedZip($request);

        return $upload instanceof ResponseInterface
            ? $upload
            : $this->executeStagedImport($request, $ctx, $dto, $upload);
    }

    /**
     * POST /api/v1/cluster/view-templates/import (signed inbound Control-Plane call on remote tier node).
     */
    public function importFromClusterControlPlane(
        ServerRequestInterface $request,
        bool $isAuthorizedPanel,
    ): ResponseInterface {
        if (!$isAuthorizedPanel) {
            return $this->json([
                'success' => false,
                'error'   => 'Only the paired Panel control-plane may import view templates on this node.',
            ], 403);
        }

        $parsed = $this->parseClusterImportPayload($request);
        if ($parsed instanceof ResponseInterface) {
            return $parsed;
        }

        $localTier = $this->resolveClusterNodeTier($request);
        $stagedPath = $this->stageRawArchiveBytes($parsed['bytes']);

        return $this->runLocalOrRemoteImport($stagedPath, $localTier, $parsed['slug'], 1, false);
    }

    /**
     * @return array{bytes: string, slug: string|null}|ResponseInterface
     */
    private function parseClusterImportPayload(ServerRequestInterface $request): array|ResponseInterface
    {
        $validation = $this->validator->validateRequest($request, ClusterImportTemplatePackageRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof ClusterImportTemplatePackageRequestDto) {
            return $this->json([
                'success' => false,
                'error'   => 'Validation failed.',
                'errors'  => $validation->getErrors(),
            ], 422);
        }

        $rawBytes = base64_decode($dto->archiveBase64, true);
        if (!is_string($rawBytes) || $rawBytes === '' || strlen($rawBytes) > self::MAX_UPLOAD_BYTES) {
            return $this->json([
                'success' => false,
                'error'   => 'Archive must be valid base64, non-empty, and <= 25 MB.',
            ], 422);
        }

        return ['bytes' => $rawBytes, 'slug' => $dto->slug];
    }

    private function authorizeImportRequest(ServerRequestInterface $request, PermissionContext $ctx): ?ResponseInterface
    {
        if (!$ctx->isAuthenticated() || $ctx->actorUserId <= 0) {
            return $this->json(['success' => false, 'error' => 'Authentication required.'], 401);
        }
        $actorTier = AppTier::tryFromTierId($ctx->actorTierId);
        $deniedMsg = match (true) {
            $actorTier === null => 'Access denied: invalid actor tier.',
            !TierAccessPolicy::isModuleOperationalOnTier($actorTier, 'view_templates')
                => 'Access denied: view_templates module is not available on this tier.',
            !$this->permissionGuard->canAction($ctx, 'create', 'view_templates')
                => 'Access denied: missing create capability.',
            default => null,
        };
        if ($deniedMsg !== null) {
            return $this->json(['success' => false, 'error' => $deniedMsg], 403);
        }

        return $this->checkDeclarativeProfileMfa($request, $ctx);
    }

    private function executeStagedImport(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        ImportTemplatePackageRequestDto $dto,
        UploadedFileInterface $upload,
    ): ResponseInterface {
        $tier = $this->resolveTargetTier($request, $ctx, $dto->targetTier);
        $stagedPath = $this->stageUploadedFile($upload);

        return $this->runLocalOrRemoteImport($stagedPath, $tier, $dto->slug, $ctx->actorUserId, true);
    }

    private function runLocalOrRemoteImport(
        string $stagedPath,
        AppTier $tier,
        ?string $slug,
        int $actorUserId,
        bool $allowRemoteDispatch,
    ): ResponseInterface {
        try {
            $remote = $allowRemoteDispatch
                ? $this->clusterDispatcher->dispatchToRemoteTierIfPaired($tier, $stagedPath, $slug)
                : null;
            $imported = $remote ?? $this->importer->importZipPackage($stagedPath, $tier, $slug, $actorUserId);
            ViewTemplateResolverService::resetMemoryState();
            TwigLoaderPathRegistrar::resetMemoryState();
            $response = $this->json(['success' => true, 'data' => $imported], 201);
        } catch (TemplatePackageImportException $e) {
            error_log('[ViewTemplateImportApiController] Import rejected: ' . $e->getMessage());
            $status = $e->httpStatus >= 400 && $e->httpStatus < 600 ? $e->httpStatus : 422;
            $safeMsg = $status >= 500
                ? 'Template package import failed.'
                : 'Template package validation failed.';
            $response = $this->json(['success' => false, 'error' => $safeMsg], $status);
        } catch (Exception $e) {
            error_log('[ViewTemplateImportApiController] Unexpected failure: ' . $e->getMessage());
            $response = $this->json(['success' => false, 'error' => 'Template package import failed.'], 500);
        } finally {
            if ($stagedPath !== '' && file_exists($stagedPath) && !is_dir($stagedPath) && !unlink($stagedPath)) {
                error_log('[ViewTemplateImportApiController] Failed to unlink staged archive: ' . $stagedPath);
            }
        }

        return $response;
    }

    private function checkDeclarativeProfileMfa(
        ServerRequestInterface $request,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $profileId = $ctx->actorProfileId;
        if ($request->getAttribute('auth_type') !== 'session' || $profileId === null || $profileId <= 0) {
            return null;
        }
        if ($this->profileMfaRepo === null || $this->sudoMiddleware === null) {
            return $this->json(['success' => false, 'error' => 'MFA policy verification unavailable.'], 403);
        }

        $result = null;
        if ($this->profileMfaRepo->requiresMfaForModuleOperation($profileId, 'view_templates', 'create')) {
            $session = $this->sudoMiddleware->resolveRequestSession($request);
            $userId = $this->sudoMiddleware->resolveRequestUserId($request);
            $reAuth = $this->sudoMiddleware->getReAuthService();
            $result = ($session === null || $userId === null || !$reAuth instanceof ReAuthenticationService)
                ? $this->sudoMiddleware->buildMfaDecisionResponse($request, false)
                : $this->evaluateSessionMfaFreshness($request, $reAuth, $session, $userId);
        }

        return $result;
    }

    private function evaluateSessionMfaFreshness(
        ServerRequestInterface $request,
        ReAuthenticationService $reAuth,
        \Yiisoft\Session\SessionInterface $session,
        int $userId,
    ): ?ResponseInterface {
        $enrolled = $reAuth->hasActiveMfaForUser($userId);
        $fresh = $enrolled && $reAuth->hasFreshMfa($session, HighRiskAdminSudoGate::MFA_STEP_UP_WINDOW_SECONDS);

        return $fresh || $this->sudoMiddleware === null
            ? null
            : $this->sudoMiddleware->buildMfaDecisionResponse($request, $enrolled);
    }

    private function extractUploadedZip(ServerRequestInterface $request): UploadedFileInterface|ResponseInterface
    {
        $files = $request->getUploadedFiles();
        $file = $files['package'] ?? $files['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            $err = !$file instanceof UploadedFileInterface
                ? 'Missing template .zip package file.'
                : 'File upload error occurred.';
            return $this->json(['success' => false, 'error' => $err], 400);
        }
        $clientName = strtolower((string) ($file->getClientFilename() ?? ''));
        if ($clientName !== '' && !str_ends_with($clientName, '.zip')) {
            return $this->json(['success' => false, 'error' => 'Only .zip template archives are accepted.'], 422);
        }
        $size = $file->getSize();

        return ($size === null || $size <= 0 || $size > self::MAX_UPLOAD_BYTES)
            ? $this->json(['success' => false, 'error' => 'Archive must be non-empty and <= 25 MB.'], 422)
            : $file;
    }

    private function stageUploadedFile(UploadedFileInterface $file): string
    {
        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return $this->stageRawArchiveBytes($stream->getContents());
    }

    private function stageRawArchiveBytes(string $rawBytes): string
    {
        $tempDir = $this->basePath . '/storage/temp';
        SafeDirectory::ensure($tempDir, 0750);
        $staged = $tempDir . '/upload_tpl_' . bin2hex(random_bytes(8)) . '.zip';
        file_put_contents($staged, $rawBytes);

        return $staged;
    }

    private function resolveClusterNodeTier(ServerRequestInterface $request): AppTier
    {
        $attr = $request->getAttribute('app_tier')
            ?? $request->getAttribute('request_tier')
            ?? $request->getAttribute('tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }
        $candidate = is_string($attr) && trim($attr) !== ''
            ? trim($attr)
            : trim($request->getHeaderLine('X-App-Tier'));
        if ($candidate !== '') {
            $resolved = AppTier::tryFromProfile($candidate);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return (new TierPrefixResolver())->resolveTier();
    }

    private function resolveTargetTier(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        ?string $requestedTier,
    ): AppTier {
        $actorTier = AppTier::tryFromTierId($ctx->actorTierId);
        if ($actorTier === null || !TierAccessPolicy::isModuleOperationalOnTier($actorTier, 'view_templates')) {
            throw new TemplatePackageImportException('Invalid actor tier context.', 403);
        }

        $explicit = ($requestedTier !== null && trim($requestedTier) !== '')
            ? AppTier::tryFromProfile(trim($requestedTier))
            : null;
        $attrTier = $request->getAttribute('tier');
        $uriPath = $request->getUri()->getPath();
        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        $hasTierSegment = $tierAlt !== '' && preg_match('#^/(?:api/v1/)?(?:' . $tierAlt . ')\b#i', $uriPath) === 1;

        return $explicit
            ?? ($attrTier instanceof AppTier ? $attrTier : null)
            ?? ($hasTierSegment ? AppTier::fromPath($uriPath) : (new TierPrefixResolver())->resolveTier());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload, int $status): ResponseInterface
    {
        return $this->jsonResponse($this->responseFactory, $payload, $status);
    }
}
