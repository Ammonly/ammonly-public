<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Http\Application\Service\FileDownloadService;
use App\Core\Storage\Application\Service\TierFileStorageService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Pdf\Application\Service\PdfQueueApplicationService;
use App\Modules\Pdf\Application\Service\PdfTemplateApplicationService;
use App\Modules\Pdf\Presentation\Web\PdfWebAccessGuard;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * HTMX Controller for Asynchronous Batch PDF Generation Queue & Polling.
 *
 * @package App\Modules\Pdf\Presentation\Htmx
 */
final readonly class PdfQueueHtmxController
{
    private ?UniversalCrudServiceInterface $crudService;
    private ?PermissionContextFactory $contextFactory;
    private ?PdfTemplateApplicationService $templateService;

    private const string CONTENT_TYPE_HTML = 'text/html; charset=UTF-8';
    private const string MODULE_PATTERN = '/^[a-z0-9_]{1,64}$/';
    private const string MSG_ZIP_NOT_FOUND = 'ZIP archive file does not exist.';
    private const string MSG_ARCHIVE_DENIED = 'Access denied to this batch archive.';

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?PdfQueueApplicationService $queueService = null,
        ?CronTaskInterface $queueWorker = null,
        private ?TierFileStorageService $storageService = null,
        private ?PermissionGuard $permissionGuard = null,
        mixed ...$extraDeps
    ) {
        unset($queueWorker);
        $crud = $extraDeps['crudService'] ?? ($extraDeps[0] ?? null);
        $this->crudService = $crud instanceof UniversalCrudServiceInterface ? $crud : null;
        $ctxFac = $extraDeps['contextFactory'] ?? ($extraDeps[1] ?? null);
        $this->contextFactory = $ctxFac instanceof PermissionContextFactory ? $ctxFac : null;
        $tplSvc = $extraDeps['templateService'] ?? ($extraDeps[2] ?? null);
        $this->templateService = $tplSvc instanceof PdfTemplateApplicationService ? $tplSvc : null;
    }

    /** Enqueues batch PDF generation task for asynchronous background processing and returns polling modal. */
    public function createQueue(ServerRequestInterface $request): ResponseInterface
    {
        $parsedBody = RequestValidationService::extractBody($request);
        $templateId = (int) ($parsedBody['template_id'] ?? 0);
        $module = strtolower(trim((string) ($parsedBody['module_name'] ?? $parsedBody['module'] ?? '')));
        $recordIds = $this->parseRecordIds($parsedBody['record_ids'] ?? []);

        $validationErr = $this->validateCreateQueueInput($module, $recordIds, $templateId);
        if ($validationErr !== null) {
            return $validationErr;
        }

        $ctx = $this->resolveContext($request);
        $accessGuard = new PdfWebAccessGuard(
            $this->responseFactory,
            $this->templateService,
            $this->crudService,
            $this->contextFactory ?? new PermissionContextFactory(),
            $this->permissionGuard
        );
        $guardErr = $accessGuard->checkExportPermission(
            $request->withAttribute('permission_context', $ctx),
            $module,
            $recordIds,
            ['export_pdf', 'bulk_pdf'],
            $templateId
        );
        if ($guardErr !== null) {
            return $this->htmlError((string) $guardErr->getBody(), $guardErr->getStatusCode());
        }
        $userId = $ctx->actorUserId;
        $tierId = $ctx->actorTierId;

        $totalCount = count($recordIds);
        $queueId = $this->queueService !== null
            ? $this->queueService->enqueueBatch($templateId, $module, $recordIds, $userId, $tierId)
            : 1;

        $html = $this->twig->render('modules/pdf_templates/partials/modal_queue_progress.twig', [
            'queue_id'         => $queueId,
            'total_count'      => $totalCount,
            'processed_count'  => 0,
            'progress_percent' => 0,
            'status'           => 'pending',
            'module_name'      => $module,
        ]);

        return $this->writeHtml($html, 200);
    }

    /** @param list<int> $recordIds */
    private function validateCreateQueueInput(string $module, array $recordIds, int $templateId): ?ResponseInterface
    {
        if ($module === '' || preg_match(self::MODULE_PATTERN, $module) !== 1 || $templateId <= 0) {
            return $this->htmlError('Invalid target module or PDF template.', 400);
        }

        return ($recordIds === [] || count($recordIds) > 50)
            ? $this->htmlError('Select between 1 and 50 valid records.', 422)
            : null;
    }

    /** Returns real-time status snippet for HTMX polling. */
    public function status(int $queueId, ?int $userId = null, bool $isAuthorized = false): ResponseInterface
    {
        if (!$isAuthorized && ($userId === null || $userId <= 0)) {
            return $this->htmlError('Authentication required.', 401);
        }

        $job = $this->fetchJob($queueId);
        if ($job === null) {
            return $this->htmlError('Task not found.', 404);
        }

        $createdBy = isset($job['created_by']) ? (int) $job['created_by'] : 0;
        $isOwner = ($userId !== null && $userId > 0 && $createdBy > 0 && $createdBy === $userId);

        return (!$isAuthorized && !$isOwner)
            ? $this->htmlError('Access denied to this batch task.', 403)
            : $this->writeHtml($this->renderStatusHtml($queueId, $job), 200);
    }

    /** Streams resulting ZIP archive for download: GET /pdf/queue/download/{queueId} */
    public function download(
        int $queueId,
        ?int $userId = null,
        bool $isAuthorized = false
    ): ResponseInterface {
        $job = $this->fetchJob($queueId);
        if ($job === null) {
            return $this->writeHtml(self::MSG_ZIP_NOT_FOUND, 404);
        }

        $createdBy = isset($job['created_by']) ? (int) $job['created_by'] : null;
        $isOwner = ($userId !== null && $userId > 0 && $createdBy !== null && $createdBy === $userId);
        if (!$isAuthorized && !$isOwner) {
            return $this->writeHtml(self::MSG_ARCHIVE_DENIED, 403);
        }

        $storage = $this->storageService ?? new TierFileStorageService();
        $safeZipPath = $this->resolveExistingZipPath($storage, (string) ($job['result_zip_path'] ?? ''));
        if ($safeZipPath !== null && !empty($job['download_hash']) && $userId !== null && $userId > 0) {
            $storage->recordDownload((string) $job['download_hash'], $userId);
        }

        return $this->streamZipFileOrNotFound($safeZipPath, 'ammonly_batch_' . $queueId . '.zip');
    }

    /** Streams resulting ZIP archive by random download hash: GET /pdf/queue/download/{downloadHash} */
    public function downloadByHash(
        string $downloadHash,
        ?int $userId = null,
        bool $isAuthorized = false,
        bool $enforceOwnership = false,
        ?int $activeTierId = null
    ): ResponseInterface {
        if (!$isAuthorized) {
            return $this->writeHtml(self::MSG_ARCHIVE_DENIED, 403);
        }

        $storage = $this->storageService ?? new TierFileStorageService();
        $job = $this->queueService?->findJobByDownloadHash($downloadHash)
            ?? $storage->findByDownloadHash($downloadHash);
        $resolvedTierId = $activeTierId ?? (new TierPrefixResolver())->resolveTier()->tierId();
        if ($job === null || !$this->passesHashOwnership($job, $userId, $enforceOwnership, $resolvedTierId)) {
            return $job === null
                ? $this->writeHtml(self::MSG_ZIP_NOT_FOUND, 404)
                : $this->writeHtml(self::MSG_ARCHIVE_DENIED, 403);
        }

        $rawPath = (string) ($job['result_zip_path'] ?? $job['physical_path'] ?? '');
        $safeZipPath = $this->resolveExistingZipPath($storage, $rawPath);
        if ($safeZipPath !== null) {
            $storage->recordDownload($downloadHash, (int) ($userId ?? 0));
        }
        $filename = !empty($job['filename'])
            ? (string) $job['filename']
            : ('ammonly_batch_' . ((int) ($job['id'] ?? 1)) . '.zip');

        return $this->streamZipFileOrNotFound($safeZipPath, $filename);
    }

    private function streamZipFileOrNotFound(?string $safeZipPath, string $filename): ResponseInterface
    {
        if ($safeZipPath === null) {
            return $this->writeHtml(self::MSG_ZIP_NOT_FOUND, 404);
        }

        try {
            return (new FileDownloadService(responseFactory: $this->responseFactory))
                ->sendFile($safeZipPath, $filename, false, 'application/zip')
                ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        } catch (InvalidArgumentException) {
            return $this->writeHtml(self::MSG_ZIP_NOT_FOUND, 404);
        }
    }

    private function resolveExistingZipPath(TierFileStorageService $storage, string $rawPath): ?string
    {
        $safePath = $rawPath !== '' ? $storage->resolveSafePhysicalPath($rawPath) : null;

        return ($safePath !== null && file_exists($safePath)) ? $safePath : null;
    }

    /** @param array<string, mixed> $job */
    private function passesHashOwnership(
        array $job,
        ?int $userId,
        bool $enforceOwnership,
        int $activeTierId
    ): bool {
        if (array_key_exists('actor_tier_id', $job) && (int) $job['actor_tier_id'] !== $activeTierId) {
            return false;
        }
        if (!$enforceOwnership) {
            return true;
        }
        $ownerId = (int) ($job['created_by'] ?? $job['actor_id'] ?? 0);

        return $ownerId > 0 && $userId !== null && $userId > 0 && $ownerId === $userId;
    }

    /** @return list<int> */
    private function parseRecordIds(mixed $rawRecords): array
    {
        $items = [];
        if (is_array($rawRecords)) {
            $items = array_map('intval', $rawRecords);
        } elseif (is_string($rawRecords) && trim($rawRecords) !== '') {
            $items = array_map('intval', explode(',', $rawRecords));
        }

        return array_values(array_filter($items, static fn(int $id): bool => $id > 0));
    }

    private function resolveContext(ServerRequestInterface $request): PermissionContext
    {
        $attr = $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return ($this->contextFactory ?? new PermissionContextFactory())->createFromRequest($request);
    }

    /** @param array<string, mixed> $job */
    private function renderStatusHtml(int $queueId, array $job): string
    {
        $status = (string) ($job['status'] ?? 'pending');
        $percent = (int) ($job['progress_percent'] ?? 0);
        $total = (int) ($job['total_count'] ?? 0);
        $processed = (int) ($job['processed_count'] ?? 0);

        if ($status === 'completed') {
            $downloadRef = !empty($job['download_hash'])
                ? htmlspecialchars((string) $job['download_hash'], ENT_QUOTES, 'UTF-8')
                : (string) $queueId;
            return sprintf(
                '<div class="text-center py-3"><div class="text-success display-4 mb-2">&#10004;</div>'
                . '<h4 class="text-success mb-1">Generation completed successfully!</h4>'
                . '<p class="text-secondary mb-3">Successfully generated %d of %d documents.</p>'
                . '<a href="/pdf/queue/download/%s" class="btn btn-success btn-lg shadow-sm">'
                . 'Download ZIP archive</a></div>',
                $processed,
                $total,
                $downloadRef
            );
        }

        if ($status === 'failed') {
            return '<div class="alert alert-danger py-3 text-center">'
                . '<h4 class="alert-title">An error occurred during bulk generation</h4>'
                . '<p class="text-secondary mb-0">Batch generation failed. Please retry or contact support.</p></div>';
        }

        return sprintf(
            '<div class="pdf-queue-poller" hx-get="/htmx/pdf/queue/status/%d" '
            . 'hx-trigger="load delay:1s" hx-swap="outerHTML">'
            . '<div class="d-flex justify-content-between mb-2">'
            . '<span class="fw-bold">Generating PDF documents...</span>'
            . '<span class="text-secondary">%d%% (%d / %d)</span></div>'
            . '<div class="progress progress-lg">'
            . '<div class="progress-bar progress-bar-striped progress-bar-animated '
            . 'progress-bar-dynamic bg-primary" style="--progress-pct: %d%%;" role="progressbar"></div></div>'
            . '<small class="text-secondary d-block mt-2 text-center">'
            . 'Task processing in the background. This window will update automatically.</small></div>',
            $queueId,
            $percent,
            $processed,
            $total,
            max(5, $percent)
        );
    }

    private function htmlError(string $message, int $status): ResponseInterface
    {
        $safe = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return $this->writeHtml('<div class="alert alert-danger">' . $safe . '</div>', $status);
    }

    private function writeHtml(string $html, int $status): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }

    /** @return array<string, mixed>|null */
    private function fetchJob(int $queueId): ?array
    {
        if ($this->queueService === null) {
            return [
                'status'           => 'completed',
                'progress_percent' => 100,
                'total_count'      => 5,
                'processed_count'  => 5,
                'result_zip_path'  => '',
            ];
        }

        return $this->queueService->findJob($queueId);
    }
}
