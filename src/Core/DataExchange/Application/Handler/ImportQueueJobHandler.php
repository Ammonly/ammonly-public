<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\DataExchange\Application\Security\DataExchangeCapabilityPolicy;
use App\Core\DataExchange\Application\Service\DataImportServiceInterface;
use App\Core\DataExchange\Application\Service\ImportJobRepositoryFactory;
use App\Core\DataExchange\Application\Service\ImportStagingPathResolver;
use App\Core\DataExchange\Domain\Model\ImportMappingConfig;
use App\Core\DataExchange\Domain\Model\ImportResultDto;
use App\Core\DataExchange\Domain\Repository\ImportJobRepositoryInterface;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Queue\Application\Handler\JobHandlerInterface;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJob;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Asynchronous job handler executing background batch data imports with authoritative actor CBAC enforcement.
 *
 * @package App\Core\DataExchange\Application\Handler
 */
final class ImportQueueJobHandler implements JobHandlerInterface
{
    public const string JOB_TYPE = 'data_import';

    private readonly string $tablePrefix;
    private readonly ImportJobRepositoryInterface $jobRepository;
    private readonly ?PDO $rawPdo;
    private readonly ImportStagingPathResolver $stagingPathResolver;

    public function __construct(
        private readonly DataImportServiceInterface $importService,
        PDO|ImportJobRepositoryInterface $pdo,
        ?string $tablePrefix = null,
        private readonly ?PermissionGuard $permissionGuard = null,
        ?ImportStagingPathResolver $stagingPathResolver = null,
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
        $this->rawPdo = $pdo instanceof PDO ? $pdo : null;
        $this->jobRepository = ImportJobRepositoryFactory::resolve($pdo, $this->tablePrefix);
        $tierCode = (AppTier::tryFromPrefix($this->tablePrefix) ?? AppTier::from('panel'))->value;
        $this->stagingPathResolver = $stagingPathResolver ?? new ImportStagingPathResolver(null, $tierCode);
    }

    /** {@inheritdoc} */
    public function supports(): string
    {
        return self::JOB_TYPE;
    }

    /** {@inheritdoc} */
    public function handle(QueueJob $job, QueueRepositoryInterface $queueRepository): string
    {
        $payload = $job->payload;
        $importJobId = (int) ($payload['import_job_id'] ?? 0);
        $moduleName = trim((string) ($payload['module_name'] ?? ''));
        $rawFilePath = trim((string) ($payload['file_path'] ?? ''));
        if ($importJobId <= 0 || $moduleName === '' || $rawFilePath === '') {
            throw new InvalidArgumentException('Invalid payload for background data import.');
        }

        $jobRecord = $this->jobRepository->findById($importJobId);
        if ($jobRecord === null || (string) ($jobRecord['module_name'] ?? '') !== $moduleName) {
            throw new InvalidArgumentException('Import job record not found or module mismatch.');
        }

        $currentStatus = strtolower(trim((string) ($jobRecord['status'] ?? 'pending')));
        $moduleUrl = preg_match('/^[a-z0-9_-]{1,64}$/i', $moduleName) === 1 ? '/' . $moduleName : null;
        if ($currentStatus === 'completed') {
            $job->recordResultUrl($moduleUrl);

            return sprintf(
                'Import job #%d for [%s] was already completed (skipped duplicate run).',
                $importJobId,
                $moduleName
            );
        }
        if ($currentStatus !== 'pending') {
            throw new InvalidArgumentException(sprintf(
                'Import job #%d cannot be re-executed from status "%s" (processed_rows=%d).',
                $importJobId,
                $currentStatus,
                (int) ($jobRecord['processed_rows'] ?? 0)
            ));
        }

        $this->jobRepository->updateCompletionStatus($importJobId, 'processing');

        try {
            $context = $this->resolveVerifiedActorContext($payload, $jobRecord);
            $this->assertImportAuthorization($context, $moduleName);
            $safeFilePath = $this->stagingPathResolver->resolveReadableFilePath($context, $rawFilePath);
            if ($safeFilePath === null) {
                throw new InvalidArgumentException('Invalid or unauthorized import file path for background import.');
            }

            $mappingConfig = ImportMappingConfig::fromArray((array) ($payload['mapping_config'] ?? []));
            $attempt = $job->getAttempts() > 0 ? $job->getAttempts() : null;
            $result = $this->importService->executeImport(
                $moduleName,
                $safeFilePath,
                $mappingConfig,
                $context,
                function (int $processed, int $total) use ($importJobId, $queueRepository, $job, $attempt): void {
                    $this->jobRepository->updateProgress($importJobId, $processed);
                    $queueRepository->updateProgress($job->id, $processed, $total, new DateTimeImmutable(), $attempt);
                }
            );

            $this->jobRepository->updateCompletionStatus($importJobId, 'completed', $result);
            $job->recordResultUrl($moduleUrl);

            return $this->formatCompletionMessage($moduleName, $result);
        } catch (Exception $e) {
            $this->jobRepository->updateCompletionStatus($importJobId, 'failed', null, [
                ['row' => 0, 'message' => DatabaseErrorSanitizer::sanitizeServerException($e)],
            ]);
            throw $e;
        }
    }

    private function assertImportAuthorization(PermissionContext $context, string $moduleName): void
    {
        $guard = $this->resolvePermissionGuard();
        if (!DataExchangeCapabilityPolicy::canImport($guard, $context, $moduleName, true)) {
            throw new PermissionDeniedException(sprintf(
                'Actor %d is not authorized to import into module [%s].',
                $context->actorUserId,
                $moduleName
            ));
        }
    }

    private function formatCompletionMessage(string $moduleName, ImportResultDto $result): string
    {
        return sprintf(
            'Import completed for [%s]. Total: %d, Imported: %d, Updated: %d, Skipped: %d, Failed: %d.',
            $moduleName,
            $result->totalRows,
            $result->importedRows,
            $result->updatedRows,
            $result->skippedRows,
            $result->failedRows
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $jobRecord
     */
    private function resolveVerifiedActorContext(array $payload, array $jobRecord): PermissionContext
    {
        $ownerId = isset($jobRecord['created_by']) ? (int) $jobRecord['created_by'] : 0;
        $payloadUserId = isset($payload['user_id']) ? (int) $payload['user_id'] : $ownerId;
        if ($ownerId <= 0 || $payloadUserId <= 0 || $ownerId !== $payloadUserId) {
            throw new PermissionDeniedException('Import job actor identity is missing or mismatched.');
        }

        $dbUser = $this->jobRepository->findAuthoritativeActorRow($ownerId);
        if ($dbUser === null) {
            throw new PermissionDeniedException('Import job actor account could not be verified.');
        }

        [$isSuper, $profileId, $accessId, $companyId] = $this->extractDbUserAttributes($dbUser);
        $rawStructs = isset($payload['structure_ids']) && is_array($payload['structure_ids'])
            ? array_values(array_map('intval', $payload['structure_ids']))
            : [];
        $tier = AppTier::tryFromPrefix($this->tablePrefix)
            ?? AppTier::tryFromTierId((int) ($payload['tier_id'] ?? 1))
            ?? AppTier::from('panel');

        return new PermissionContext(
            actorUserId: $ownerId,
            actorIp: '127.0.0.1',
            isSuperuser: $isSuper,
            ownerScopeEnabled: !$isSuper,
            actorStructureIds: $rawStructs,
            actorProfileId: $profileId,
            actorTierId: $tier->tierId(),
            actorCompanyId: $companyId,
            actorAccessId: $accessId,
        );
    }

    /**
     * @param array<string, mixed> $dbUser
     * @return array{0: bool, 1: ?int, 2: ?int, 3: ?int}
     */
    private function extractDbUserAttributes(array $dbUser): array
    {
        if ((int) ($dbUser['special_access'] ?? 0) !== 1) {
            throw new PermissionDeniedException('Import job actor account is inactive.');
        }

        $isSuper = !empty($dbUser['is_superuser']);
        $defaultAccessId = $isSuper ? 1 : 0;
        $profileId = isset($dbUser['profile_id']) && $dbUser['profile_id'] !== '' ? (int) $dbUser['profile_id'] : null;
        $accessId = isset($dbUser['access_id']) && $dbUser['access_id'] !== ''
            ? (int) $dbUser['access_id']
            : $defaultAccessId;
        $companyId = isset($dbUser['company_id']) && (int) $dbUser['company_id'] > 0
            ? (int) $dbUser['company_id']
            : null;

        return [$isSuper, $profileId, $accessId, $companyId];
    }

    private function resolvePermissionGuard(): PermissionGuard
    {
        if ($this->permissionGuard !== null) {
            return $this->permissionGuard;
        }

        if ($this->rawPdo !== null && $this->jobRepository->hasProfileModulesTable()) {
            return new PermissionGuard(
                new SqlAccessRepository(pdo: $this->rawPdo, tablePrefix: $this->tablePrefix),
                new SqlProfilePermissionRepository(pdo: $this->rawPdo, tablePrefix: $this->tablePrefix)
            );
        }

        throw new PermissionDeniedException('Authorization repositories are unavailable for background import.');
    }
}
