<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Storage\Application\Service\TierFileStorageService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Pdf\Application\Service\PdfGeneratorServiceInterface;
use Exception;
use PDO;
use ZipArchive;

/**
 * Background Task Worker for Asynchronous PDF Generation and ZIP Packaging.
 *
 * @package App\Modules\Pdf\Application\Task
 */
final class ProcessPdfQueueTask implements CronTaskInterface
{
    private const string MODULE_PATTERN = '/^[a-z0-9_]{1,64}$/';

    private ?PDO $pdo;
    private readonly string $resolvedPrefix;
    private readonly string $quotedTable;
    private readonly string $updatePrefix;

    /**
     * ProcessPdfQueueTask constructor.
     *
     * @param PdfGeneratorServiceInterface|null  $generator       Optional PDF generator instance.
     * @param PDO|null                           $pdo             Optional database handle.
     * @param TierFileStorageService|null        $storageService  Optional file storage service.
     * @param string|null                        $tablePrefix     Optional tier table prefix.
     * @param PermissionGuard|null               $permissionGuard Optional permission guard.
     * @param UniversalCrudServiceInterface|null $crudService     Optional permission-aware CRUD service.
     */
    public function __construct(
        private ?PdfGeneratorServiceInterface $generator = null,
        ?PDO $pdo = null,
        private readonly ?TierFileStorageService $storageService = null,
        ?string $tablePrefix = null,
        private readonly ?PermissionGuard $permissionGuard = null,
        private readonly ?UniversalCrudServiceInterface $crudService = null
    ) {
        $this->pdo = $pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->resolvedPrefix = $prefix;
        $this->quotedTable = SqlIdentifierValidator::quote($prefix . 'mod_pdf_queue_records');
        $this->updatePrefix = 'UPDATE ' . $this->quotedTable . ' SET ';
    }

    /**
     * Executes batch PDF rendering worker.
     *
     * @return string Execution summary log.
     */
    public function run(): string
    {
        if ($this->pdo === null) {
            return '[ProcessPdfQueueTask] Skipped: Database connection unavailable.';
        }

        $result = '';
        try {
            $batchLimit = RuntimeSettingResolver::getInt(
                'pdf.queue_batch_size',
                $this->pdo,
                $this->resolvedPrefix,
                200
            );
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `template_id`, `module_name`, `record_ids_json`, `created_by`, `actor_tier_id` '
                . 'FROM ' . $this->quotedTable . ' '
                . 'WHERE `status` = :status ORDER BY `scheduled_at` ASC, `id` ASC LIMIT :batch_limit'
            );
            $stmt->bindValue(':status', 'pending', PDO::PARAM_STR);
            $stmt->bindValue(':batch_limit', $batchLimit, PDO::PARAM_INT);
            $stmt->execute();
            $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if ($tasks === []) {
                $result = '[ProcessPdfQueueTask] No pending batch PDF jobs to process.';
            } else {
                $processedJobs = 0;
                foreach ($tasks as $task) {
                    if (is_array($task)) {
                        $this->processTaskJob($task);
                        $processedJobs++;
                    }
                }
                $result = sprintf('[ProcessPdfQueueTask] Finished processing %d batch PDF job(s).', $processedJobs);
            }
        } catch (Exception $e) {
            $result = sprintf('[ProcessPdfQueueTask] Worker failed with error: %s', $e->getMessage());
        }

        return $result;
    }

    /**
     * Executes individual batch PDF job.
     *
     * @param array<string, mixed> $task Database task record.
     */
    private function processTaskJob(array $task): void
    {
        $jobId = (int) $task['id'];
        $templateId = (int) $task['template_id'];
        $module = strtolower(trim((string) $task['module_name']));
        $recordIds = json_decode((string) ($task['record_ids_json'] ?? '[]'), true);

        if (preg_match(self::MODULE_PATTERN, $module) !== 1 || !is_array($recordIds) || $recordIds === []) {
            $this->markJobFailed($jobId, 'Empty or invalid batch payload.');
            return;
        }

        $authError = $this->verifyTaskModuleAccess($task, $module);
        if ($authError !== null) {
            $this->markJobFailed($jobId, $authError);
            return;
        }

        if (!$this->claimJob($jobId)) {
            return;
        }
        $this->executeBatchRendering($jobId, $templateId, $module, $recordIds, $task);
    }

    /**
     * @param array<int, mixed>    $recordIds
     * @param array<string, mixed> $task
     */
    private function executeBatchRendering(
        int $jobId,
        int $templateId,
        string $module,
        array $recordIds,
        array $task
    ): void {
        $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pdf_batch_' . $jobId . '_' . bin2hex(random_bytes(8));
        if (!is_dir($tempDir) && !mkdir($tempDir, 0700, true) && !is_dir($tempDir)) {
            $this->markJobFailed($jobId, 'Unable to initialize temporary batch workspace.');
            return;
        }

        $zipPath = $tempDir . DIRECTORY_SEPARATOR . 'documents_bundle_' . $jobId . '.zip';
        $zip = new ZipArchive();
        $zipOpened = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true;

        try {
            $this->renderRecordsIntoZip($jobId, $templateId, $module, $recordIds, $task, $zip, $zipOpened);
            if ($zipOpened) {
                $zip->close();
            }

            $stored = $this->storeBatchZip($jobId, $module, $recordIds, $task, $zipPath, $tempDir);
            $this->markJobCompleted($jobId, $stored['physical_path'], $stored['download_hash']);
        } catch (Exception $e) {
            error_log('[ProcessPdfQueueTask] job #' . $jobId . ' failed: ' . $e->getMessage());
            if ($zipOpened) {
                $zip->close();
            }
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
            if (is_dir($tempDir)) {
                rmdir($tempDir);
            }
            $this->markJobFailed($jobId, 'Batch PDF generation failed.');
        }
    }

    /**
     * @param array<int, mixed>    $recordIds
     * @param array<string, mixed> $task
     */
    private function renderRecordsIntoZip(
        int $jobId,
        int $templateId,
        string $module,
        array $recordIds,
        array $task,
        ZipArchive $zip,
        bool $zipOpened
    ): void {
        $total = count($recordIds);
        $processed = 0;
        $ctx = $this->buildTaskContext($task);
        $actorUser = ['id' => $ctx->actorUserId];
        $genOptions = [
            'permission_context' => $ctx,
            'permission_guard'   => $this->permissionGuard,
        ];

        foreach ($recordIds as $recId) {
            $recIdInt = (int) $recId;
            $this->assertTaskRecordAccess($ctx, $module, $recIdInt);

            if ($this->generator !== null) {
                $res = $this->generator->generateForRecord($templateId, $module, $recIdInt, $actorUser, $genOptions);
                $filename = (string) ($res['filename'] ?? sprintf('doc_%d.pdf', $recIdInt));
                $content = (string) ($res['content'] ?? '');
            } else {
                $filename = sprintf('%s_%d.pdf', $module, $recIdInt);
                $content = '%PDF-1.4 Mock Simulated PDF File Content for testing';
            }

            if ($zipOpened && !$zip->addFromString($filename, $content)) {
                throw new \App\Modules\Pdf\Domain\Exception\PdfRenderingException(
                    'Failed to append rendered document to ZIP archive.'
                );
            }

            $processed++;
            $this->updateProgress($jobId, $processed, (int) round(($processed / $total) * 100));
        }
    }

    /**
     * @param array<int, mixed>    $recordIds
     * @param array<string, mixed> $task
     * @return array{physical_path: string, download_hash: string}
     */
    private function storeBatchZip(
        int $jobId,
        string $module,
        array $recordIds,
        array $task,
        string $zipPath,
        string $tempDir
    ): array {
        $tier = AppTier::tryFromTierId((int) ($task['actor_tier_id'] ?? 3)) ?? AppTier::from('crm');
        $actorId = isset($task['created_by']) ? (int) $task['created_by'] : null;
        $storage = $this->storageService ?? new TierFileStorageService($this->pdo);
        $rawZip = is_file($zipPath) ? file_get_contents($zipPath) : false;
        $zipContent = is_string($rawZip) ? $rawZip : '';
        if (is_file($zipPath)) {
            unlink($zipPath);
        }
        if (is_dir($tempDir)) {
            rmdir($tempDir);
        }

        return $storage->storeGeneratedFile(
            tier: $tier,
            fileType: 'zip',
            filename: 'batch_' . $jobId . '_' . date('Ymd_His') . '.zip',
            content: $zipContent,
            moduleName: $module,
            actionName: 'pdf_queue',
            recordIds: array_values(array_map('intval', $recordIds)),
            actorId: $actorId
        );
    }

    /**
     * @param array<string, mixed> $task
     */
    private function verifyTaskModuleAccess(array $task, string $module): ?string
    {
        if ($this->permissionGuard === null) {
            return 'Access denied: permission guard unavailable.';
        }

        $ctx = $this->buildTaskContext($task);
        if (!$ctx->isAuthenticated()) {
            return 'Access denied: unauthenticated batch actor.';
        }

        return !$this->permissionGuard->canView($ctx, $module)
            ? 'Access denied for target module.'
            : null;
    }

    private function assertTaskRecordAccess(PermissionContext $ctx, string $module, int $recordId): void
    {
        if ($this->crudService === null || $this->permissionGuard === null) {
            throw new PermissionDeniedException('Batch worker security services unavailable.');
        }

        $record = $this->crudService->read($module, $recordId, $ctx);
        if (!$this->permissionGuard->canRecord($ctx, ['module_name' => $module] + $record, 'read')) {
            throw new PermissionDeniedException(sprintf('Access denied for record #%d.', $recordId));
        }
    }

    /**
     * @param array<string, mixed> $task
     */
    private function buildTaskContext(array $task): PermissionContext
    {
        $actorId = isset($task['created_by']) ? (int) $task['created_by'] : 0;
        $tierId = isset($task['actor_tier_id']) ? (int) $task['actor_tier_id'] : 3;

        return new PermissionContext(
            actorUserId: $actorId,
            actorIp: '127.0.0.1',
            isSuperuser: (bool) ($task['is_superuser'] ?? false),
            ownerScopeEnabled: true,
            actorProfileId: isset($task['profile_id']) ? (int) $task['profile_id'] : null,
            actorTierId: $tierId
        );
    }

    private function claimJob(int $jobId): bool
    {
        if ($this->pdo === null) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            $this->updatePrefix . "`status` = :status, `started_at` = NOW(6) WHERE `id` = :id AND `status` = 'pending'"
        );
        $stmt->execute([':status' => 'processing', ':id' => $jobId]);

        return $stmt->rowCount() === 1;
    }

    private function updateProgress(int $jobId, int $processed, int $percent): void
    {
        if ($this->pdo === null) {
            return;
        }

        $stmt = $this->pdo->prepare(
            $this->updatePrefix . '`processed_count` = :proc, `progress_percent` = :pct WHERE `id` = :id'
        );
        $stmt->execute([':proc' => $processed, ':pct' => $percent, ':id' => $jobId]);
    }

    private function markJobCompleted(int $jobId, string $zipPath, ?string $downloadHash = null): void
    {
        if ($this->pdo === null) {
            return;
        }

        $stmt = $this->pdo->prepare(
            $this->updatePrefix
            . '`status` = :status, `progress_percent` = 100, `result_zip_path` = :path, '
            . '`download_hash` = :hash, `completed_at` = NOW(6) WHERE `id` = :id'
        );
        $stmt->execute([
            ':status' => 'completed',
            ':path'   => $zipPath,
            ':hash'   => $downloadHash,
            ':id'     => $jobId,
        ]);
    }

    private function markJobFailed(int $jobId, string $error): void
    {
        if ($this->pdo === null) {
            return;
        }

        $stmt = $this->pdo->prepare(
            $this->updatePrefix
            . '`status` = :status, `error_message` = :err, `completed_at` = NOW(6) WHERE `id` = :id'
        );
        $stmt->execute([':status' => 'failed', ':err' => mb_substr($error, 0, 1000), ':id' => $jobId]);
    }
}
