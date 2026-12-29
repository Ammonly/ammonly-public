<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Storage\Application\Service\TierFileStorageService;
use App\Core\Template\Application\Service\Enricher\TemplateCounterpartyEnricher;
use App\Core\Template\Application\Service\TemplateCompilerService;
use App\Core\Template\Application\Service\TemplateVariableResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Queue\Application\Handler\JobHandlerInterface;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJob;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJobExecutionResult;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use App\Modules\Panel\System\Pdf\Application\Service\PdfGeneratorService;
use App\Modules\Panel\System\Pdf\Application\Service\PdfGeneratorServiceInterface;
use App\Modules\Panel\System\Pdf\Domain\Exception\PdfRenderingException;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfEntityRecordRepositoryInterface;
use App\Modules\Panel\System\Pdf\Infrastructure\Driver\ChromiumRendererDriver;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfEntityRecordRepository;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfQueueRepository;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfTemplateRepository;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;
use ZipArchive;

/**
 * Unified Queue Job Handler executing asynchronous batch PDF rendering (`job_type = 'pdf_export'`).
 *
 * Enforces authoritative actor CBAC + per-record BOLA, synchronizes progress across both
 * `{prefix}mod_queue_records` and `{prefix}mod_pdf_queue_records`, stores the resulting ZIP
 * archive in `TierFileStorageService`, and emits a direct download link (`result_url`).
 */
final class PdfBatchExportJobHandler implements JobHandlerInterface
{
    public const string JOB_TYPE = 'pdf_export';

    private const string MODULE_PATTERN = '/^[a-z0-9_]{1,64}$/';

    private readonly string $tablePrefix;
    private readonly SqlPdfQueueRepository $pdfQueueRepo;
    private readonly PdfEntityRecordRepositoryInterface $entityRecordRepo;
    private ?PdfGeneratorServiceInterface $resolvedGenerator = null;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
        private readonly ?PdfGeneratorServiceInterface $generator = null,
        private readonly ?TierFileStorageService $storageService = null,
        private readonly ?PermissionGuard $permissionGuard = null,
        private readonly ?UniversalCrudServiceInterface $crudService = null,
        ?PdfEntityRecordRepositoryInterface $entityRecordRepo = null,
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
        $this->pdfQueueRepo = new SqlPdfQueueRepository($this->pdo, $this->tablePrefix);
        $this->entityRecordRepo = $entityRecordRepo ?? new SqlPdfEntityRecordRepository($this->pdo, $this->tablePrefix);
    }

    public function supports(): string
    {
        return self::JOB_TYPE;
    }

    public function handle(QueueJob $job, QueueRepositoryInterface $queueRepository): QueueJobExecutionResult
    {
        $payload = $job->payload;
        $pdfQueueId = (int) ($payload['pdf_queue_id'] ?? 0);
        $templateId = (int) ($payload['template_id'] ?? 0);
        $module = strtolower(trim((string) ($payload['module_name'] ?? '')));
        $recordIds = $this->extractRecordIds($payload['record_ids'] ?? []);

        if ($templateId <= 0 || preg_match(self::MODULE_PATTERN, $module) !== 1 || $recordIds === []) {
            $this->pdfQueueRepo->markFailedIfExists($pdfQueueId, 'Empty or invalid batch PDF payload.');
            throw new InvalidArgumentException('Invalid payload for batch PDF export job.');
        }

        $completedRef = $this->findCompletedDownloadRef($pdfQueueId);
        if ($completedRef !== null) {
            return QueueJobExecutionResult::of(
                sprintf('Batch PDF job #%d for [%s] was already completed.', $pdfQueueId, $module),
                '/pdf/queue/download/' . $completedRef
            );
        }

        $this->pdfQueueRepo->markProcessingIfExists($pdfQueueId);

        try {
            $ctx = $this->resolveVerifiedActorContext($job, $payload);
            $guard = $this->resolvePermissionGuard();
            if (!$guard->canView($ctx, $module)) {
                throw new PermissionDeniedException(sprintf('Access denied for target module [%s].', $module));
            }

            $stored = $this->renderAndStoreArchive($job, $queueRepository, $ctx, $guard, [
                'pdf_queue_id' => $pdfQueueId,
                'template_id'  => $templateId,
                'module'       => $module,
                'record_ids'   => $recordIds,
            ]);
            $downloadHash = $stored['download_hash'];
            $this->pdfQueueRepo->markCompletedIfExists($pdfQueueId, $stored['physical_path'], $downloadHash);
            $downloadUrl = $downloadHash !== '' ? '/pdf/queue/download/' . $downloadHash : null;

            return QueueJobExecutionResult::of(
                sprintf('Generated %d PDF document(s) for [%s].', count($recordIds), $module),
                $downloadUrl
            );
        } catch (Exception $e) {
            $this->pdfQueueRepo->markFailedIfExists($pdfQueueId, DatabaseErrorSanitizer::sanitizeServerException($e));
            throw $e;
        }
    }

    /**
     * @param array{pdf_queue_id: int, template_id: int, module: string, record_ids: list<int>} $spec
     * @return array{physical_path: string, download_hash: string}
     */
    private function renderAndStoreArchive(
        QueueJob $job,
        QueueRepositoryInterface $queueRepository,
        PermissionContext $ctx,
        PermissionGuard $guard,
        array $spec,
    ): array {
        $batchRef = $spec['pdf_queue_id'] > 0 ? $spec['pdf_queue_id'] : $job->id;
        $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pdf_q_' . $batchRef . '_' . bin2hex(random_bytes(8));
        if (!is_dir($tempDir) && !mkdir($tempDir, 0700, true) && !is_dir($tempDir)) {
            throw new PdfRenderingException('Unable to initialize temporary batch PDF workspace.');
        }

        $zipPath = $tempDir . DIRECTORY_SEPARATOR . 'documents_bundle_' . $batchRef . '.zip';
        $zip = new ZipArchive();
        $zipOpened = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true;

        try {
            $this->renderRecordsIntoZip($job, $queueRepository, $ctx, $guard, $spec, $zip, $zipOpened);
            if ($zipOpened) {
                $zip->close();
                $zipOpened = false;
            }
            $rawZip = is_file($zipPath) ? file_get_contents($zipPath) : false;
            $zipContent = is_string($rawZip) ? $rawZip : '';
        } finally {
            if ($zipOpened) {
                $zip->close();
            }
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
            if (is_dir($tempDir)) {
                rmdir($tempDir);
            }
        }

        $tier = AppTier::tryFromTierId($ctx->actorTierId)
            ?? AppTier::tryFromPrefix($this->tablePrefix)
            ?? AppTier::from('workspace');
        $storage = $this->storageService ?? new TierFileStorageService($this->pdo);

        return $storage->storeGeneratedFile(
            tier: $tier,
            fileType: 'zip',
            filename: 'batch_' . $batchRef . '_' . date('Ymd_His') . '.zip',
            content: $zipContent,
            moduleName: $spec['module'],
            actionName: 'pdf_queue',
            recordIds: $spec['record_ids'],
            actorId: $ctx->actorUserId
        );
    }

    /**
     * @param array{pdf_queue_id: int, template_id: int, module: string, record_ids: list<int>} $spec
     */
    private function renderRecordsIntoZip(
        QueueJob $job,
        QueueRepositoryInterface $queueRepository,
        PermissionContext $ctx,
        PermissionGuard $guard,
        array $spec,
        ZipArchive $zip,
        bool $zipOpened,
    ): void {
        $total = count($spec['record_ids']);
        $processed = 0;
        $attempt = $job->getAttempts() > 0 ? $job->getAttempts() : null;
        $generator = $this->resolveGenerator($guard);
        $actorUser = ['id' => $ctx->actorUserId];
        foreach ($spec['record_ids'] as $recordId) {
            $this->assertRecordReadAccess($ctx, $guard, $spec['module'], $recordId);
            $res = $generator->generateForRecord($spec['template_id'], $spec['module'], $recordId, $actorUser, [
                'permission_context' => $ctx,
                'permission_guard'   => $guard,
            ]);
            $filename = (string) ($res['filename'] ?? sprintf('doc_%d.pdf', $recordId));
            $content = (string) ($res['content'] ?? '');
            if ($zipOpened && !$zip->addFromString($filename, $content)) {
                throw new PdfRenderingException('Failed to append rendered document to ZIP archive.');
            }
            $processed++;
            $pct = (int) round(($processed / $total) * 100);
            $queueRepository->updateProgress($job->id, $processed, $total, new DateTimeImmutable(), $attempt);
            $this->pdfQueueRepo->updateProgressIfExists($spec['pdf_queue_id'], $processed, $pct);
        }
    }

    private function assertRecordReadAccess(
        PermissionContext $ctx,
        PermissionGuard $guard,
        string $module,
        int $recordId,
    ): void {
        if ($this->crudService !== null) {
            $record = $this->crudService->read($module, $recordId, $ctx);
            if (!$guard->canRecord($ctx, ['module_name' => $module] + $record, 'read')) {
                throw new PermissionDeniedException(sprintf('Access denied for record #%d.', $recordId));
            }

            return;
        }

        if (!$this->entityRecordRepo->hasModuleTable($module)) {
            throw new PermissionDeniedException(sprintf('Target table for module [%s] is unavailable.', $module));
        }
        $row = $this->entityRecordRepo->findAvailableModuleSecurityRow($module, $recordId);
        if ($row === null) {
            throw new PermissionDeniedException(sprintf('Record #%d is unavailable.', $recordId));
        }
        if (!$guard->canRecord($ctx, ['module_name' => $module] + $row, 'read')) {
            throw new PermissionDeniedException(sprintf('Access denied for record #%d.', $recordId));
        }
    }

    /** @param array<string, mixed> $payload */
    private function resolveVerifiedActorContext(QueueJob $job, array $payload): PermissionContext
    {
        $ownerId = $job->owner > 0 ? $job->owner : $job->createdBy;
        $payloadUid = isset($payload['user_id']) ? (int) $payload['user_id'] : $ownerId;
        if ($ownerId <= 0 || ($payloadUid > 0 && $payloadUid !== $ownerId)) {
            throw new PermissionDeniedException('Batch PDF actor identity is missing or mismatched.');
        }

        $activeTier = (new TierPrefixResolver(pdo: $this->pdo))->resolveTier();
        $tier = AppTier::tryFromPrefix($this->tablePrefix)
            ?? (isset($payload['actor_tier_id']) ? AppTier::tryFromTierId((int) $payload['actor_tier_id']) : null)
            ?? $activeTier;
        $dbUser = $this->loadAuthoritativeUserRow($ownerId);

        return $dbUser === null
            ? new PermissionContext($ownerId, '127.0.0.1', false, true, actorTierId: $tier->tierId())
            : $this->buildContextFromUserRow($ownerId, $tier->tierId(), $dbUser);
    }

    /** @return array<string, mixed>|null */
    private function loadAuthoritativeUserRow(int $userId): ?array
    {
        if (!$this->entityRecordRepo->hasUsersTable()) {
            return null;
        }
        $row = $this->entityRecordRepo->findActiveUserRow($userId);
        if ($row === null) {
            throw new PermissionDeniedException('Batch PDF actor account is inactive or missing.');
        }

        return $row;
    }

    /** @param array<string, mixed> $dbUser */
    private function buildContextFromUserRow(int $ownerId, int $tierId, array $dbUser): PermissionContext
    {
        $isSuper = !empty($dbUser['is_superuser']);
        $defaultAccess = $isSuper ? 1 : 0;
        $profileId = isset($dbUser['profile_id']) && $dbUser['profile_id'] !== '' ? (int) $dbUser['profile_id'] : null;
        $accessId = isset($dbUser['access_id']) && $dbUser['access_id'] !== ''
            ? (int) $dbUser['access_id']
            : $defaultAccess;
        $companyId = (isset($dbUser['company_id']) && (int) $dbUser['company_id'] > 0)
            ? (int) $dbUser['company_id']
            : null;

        return new PermissionContext(
            actorUserId: $ownerId,
            actorIp: '127.0.0.1',
            isSuperuser: $isSuper,
            ownerScopeEnabled: !$isSuper,
            actorProfileId: $profileId,
            actorTierId: $tierId,
            actorCompanyId: $companyId,
            actorAccessId: $accessId,
        );
    }

    private function resolvePermissionGuard(): PermissionGuard
    {
        if ($this->permissionGuard !== null) {
            return $this->permissionGuard;
        }
        if ($this->entityRecordRepo->hasProfilePermissionsSchema()) {
            return new PermissionGuard(
                new SqlAccessRepository(pdo: $this->pdo, tablePrefix: $this->tablePrefix),
                new SqlProfilePermissionRepository(pdo: $this->pdo, tablePrefix: $this->tablePrefix)
            );
        }

        throw new PermissionDeniedException('Authorization repositories unavailable for batch PDF export.');
    }

    private function resolveGenerator(PermissionGuard $guard): PdfGeneratorServiceInterface
    {
        if ($this->generator !== null) {
            return $this->generator;
        }
        if ($this->resolvedGenerator !== null) {
            return $this->resolvedGenerator;
        }

        $pdfRepo = new SqlPdfTemplateRepository($this->pdo, $this->tablePrefix);
        $enricher = new TemplateCounterpartyEnricher($this->pdo, $this->tablePrefix, null, null, $guard);
        $resolver = new TemplateVariableResolver(
            pdo: $this->pdo,
            counterpartyEnricher: $enricher,
            tablePrefix: $this->tablePrefix,
            defaultGuard: $guard,
        );

        return $this->resolvedGenerator = new PdfGeneratorService(
            $pdfRepo,
            $resolver,
            new TemplateCompilerService(),
            new ChromiumRendererDriver(),
            $this->pdo,
            $this->tablePrefix
        );
    }

    /** @return list<int> */
    private function extractRecordIds(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn(mixed $v): int => is_numeric($v) ? (int) $v : 0, $raw),
            static fn(int $id): bool => $id > 0
        ));
    }

    private function findCompletedDownloadRef(int $pdfQueueId): ?string
    {
        if ($pdfQueueId <= 0) {
            return null;
        }
        $row = $this->pdfQueueRepo->findById($pdfQueueId);
        if (!is_array($row) || (string) ($row['status'] ?? '') !== 'completed') {
            return null;
        }
        $hash = trim((string) ($row['download_hash'] ?? ''));

        return $hash !== '' ? $hash : (string) $pdfQueueId;
    }
}
