<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Repository\ImportJobRepositoryInterface;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Application service resolving authorized import job status payloads without exposing internal staging paths.
 */
final readonly class DataExchangeJobStatusService
{
    public function __construct(
        private ImportJobRepositoryInterface $jobRepository,
    ) {
    }

    public static function fromSource(object $source, ?string $tablePrefix = null): self
    {
        if ($source instanceof self) {
            return $source;
        }

        return new self(ImportJobRepositoryFactory::resolve($source, $tablePrefix));
    }

    /**
     * Resolves an import job record scoped to `$moduleName` and authorized for `$context`.
     *
     * @return array{http_status: int, record: array<string, mixed>|null, error: string|null}
     */
    public function resolveJobStatus(
        string $moduleName,
        int $jobId,
        PermissionContext $context,
        ?PermissionGuard $permissionGuard = null,
    ): array {
        $record = $this->jobRepository->findById($jobId);
        if ($record === null || ($record['module_name'] ?? '') !== $moduleName) {
            return ['http_status' => 404, 'record' => null, 'error' => 'Import job not found.'];
        }

        $ownerId = isset($record['created_by']) ? (int) $record['created_by'] : 0;
        $isAllowed = ($ownerId > 0 && $ownerId === $context->actorUserId)
            || ($permissionGuard !== null && $permissionGuard->canTool($context, 'system_settings'));
        if (!$isAllowed) {
            return ['http_status' => 403, 'record' => null, 'error' => 'Access denied to this import job.'];
        }

        unset($record['file_path']);

        return ['http_status' => 200, 'record' => $record, 'error' => null];
    }
}
