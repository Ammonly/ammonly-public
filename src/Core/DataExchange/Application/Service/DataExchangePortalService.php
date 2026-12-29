<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Model\ImportMappingConfig;
use App\Core\DataExchange\Domain\Repository\ImportJobRepositoryInterface;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;

/**
 * Coordinates metadata lookups, readable field filtering, and background import job queueing for DataExchange UI.
 */
final readonly class DataExchangePortalService
{
    public function __construct(
        private MetadataRepositoryInterface $metadataRepo,
        private ImportJobRepositoryInterface $importJobRepo,
        private ?QueueRepositoryInterface $queueRepo = null,
    ) {
    }

    public function findModule(string $moduleName): ModuleMetadata
    {
        return $this->metadataRepo->findModule($moduleName);
    }

    /**
     * @return list<FieldMetadata>
     */
    public function findReadableFields(
        ModuleMetadata $module,
        PermissionContext $ctx,
        PermissionGuard $guard
    ): array {
        return array_values(array_filter(
            $this->metadataRepo->findFields($module->id),
            static fn(FieldMetadata $f): bool => $guard->canField($ctx, $module->name, $f->fieldKey, 'read')
        ));
    }

    public function canEnqueueBackgroundJobs(): bool
    {
        return $this->queueRepo !== null;
    }

    public function enqueueBackgroundImport(
        string $moduleName,
        string $tempPath,
        ImportMappingConfig $config,
        PermissionContext $ctx
    ): int {
        $jobId = $this->importJobRepo->createJob($moduleName, $tempPath, $ctx->actorUserId);
        $this->queueRepo?->enqueue(
            'data_import',
            sprintf('Import %s: %s', $moduleName, basename($tempPath)),
            [
                'import_job_id'  => $jobId,
                'module_name'    => $moduleName,
                'file_path'      => $tempPath,
                'mapping_config' => $config->toArray(),
                'user_id'        => $ctx->actorUserId,
                'tier_id'        => $ctx->actorTierId,
                'structure_ids'  => $ctx->actorStructureIds,
            ],
            $ctx->actorUserId,
            $ctx->actorUserId
        );

        return $jobId;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findImportJobForModule(int $jobId, string $moduleName): ?array
    {
        $job = $this->importJobRepo->findById($jobId);
        if ($job === null || (isset($job['module_name']) && (string) $job['module_name'] !== $moduleName)) {
            return null;
        }

        return $job;
    }
}
