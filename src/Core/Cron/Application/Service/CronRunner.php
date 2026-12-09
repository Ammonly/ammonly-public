<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\ApiClientInterface;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Cron\Application\Contract\CronExecutionGatewayInterface;
use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Cron\Domain\Service\CronExpressionEvaluator;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Application\Service\RuntimeMemoryCleaner;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use DateTimeImmutable;
use DomainException;
use Error;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;

/**
 * Enterprise Background CRON Automation Engine Service.
 *
 * Dispatches due background tasks via REST API /api/v1/cron with `yiisoft/mutex` concurrency locks,
 * pre-instantiation class/interface allowlist validation, atomic DB lock verification, and guaranteed unlock.
 *
 * @package App\Core\Cron\Application\Service
 */
class CronRunner
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string ALLOWED_TASK_NAMESPACE_REGEX = '/^(?:\\\\)?App(?:\\\\[A-Za-z_]\w*)+$/';

    private readonly CronExpressionEvaluator $evaluator;
    private readonly string $tablePrefix;
    private readonly DistributedLockService $lockService;
    private readonly CronExecutionGatewayInterface|ApiClientInterface|PDO $source;

    public function __construct(
        CronExecutionGatewayInterface|TierApiClientInterface|ApiClientInterface|PDO $source,
        ?string $tablePrefix = null,
        ?CronExpressionEvaluator $evaluator = null,
        ?DistributedLockService $lockService = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $this->source = $source instanceof TierApiClientInterface
            ? new LocalCronTierApiGateway($source, AppTier::fromPrefix($this->tablePrefix))
            : $source;
        $this->evaluator = $evaluator ?? new CronExpressionEvaluator();
        $this->lockService = $lockService ?? $this->createDefaultLockService();
    }

    private function createDefaultLockService(): DistributedLockService
    {
        if ($this->source instanceof PDO && $this->isMysqlPdo($this->source)) {
            return DistributedLockService::createMysql($this->source);
        }

        $tierSlug = AppTier::fromPrefix($this->tablePrefix)->value;
        $mutexDir = dirname(__DIR__, 5) . '/storage/runtime/cron_mutex/' . $tierSlug;
        SafeDirectory::ensure($mutexDir, 0700);

        return DistributedLockService::createFile($mutexDir, 'ammonly:', 0700, 0600);
    }

    private function isMysqlPdo(PDO $pdo): bool
    {
        try {
            return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        } catch (Exception $e) {
            error_log($e->getMessage());

            return false;
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function run(): array
    {
        $jobs = $this->fetchActiveJobs();
        $results = [];
        $nowTs = (new DateTimeImmutable())->getTimestamp();

        foreach ($jobs as $job) {
            $jobId = (int) $job['id'];
            $name = (string) $job['name'];
            $lastRunAt = isset($job['last_run_at']) ? (string) $job['last_run_at'] : null;
            $timeoutSeconds = (int) ($job['timeout_seconds'] ?? 300);

            if ((bool) $job['is_running']) {
                $this->handleStaleRunningJob($jobId, $lastRunAt, $timeoutSeconds);
                $results[] = ['job_id' => $jobId, 'name' => $name, 'status' => false, 'duration_ms' => 0];
                continue;
            }

            if ($this->evaluator->isDue((string) $job['expression'], $nowTs)) {
                $results[] = $this->executeJob($job);
            }
        }

        return $results;
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchActiveJobs(): array
    {
        if ($this->source instanceof CronExecutionGatewayInterface) {
            $req = (new Psr17Factory())->createServerRequest('GET', '/api/v1/cron/tasks');
            $res = $this->source->tasks($req);
            $status = $res->getStatusCode();
            /**
             * @var array{
             *     status?: bool, message?: string, error?: string, data?: array<int, array<string, mixed>>
             * } $payload
             */
            $payload = (array) json_decode((string) $res->getBody(), true);
            if ($status >= 400 || ($payload['status'] ?? true) === false) {
                $reason = (string) ($payload['message'] ?? ($payload['error'] ?? ('HTTP ' . $status)));
                throw new DomainException('Cron gateway tasks request refused: ' . $reason, $status);
            }

            return (array) ($payload['data'] ?? []);
        }
        if ($this->source instanceof ApiClientInterface) {
            return $this->fetchJobsViaApiClient($this->source);
        }

        $cronTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_cron_records');
        $sql = sprintf(
            'SELECT `id`, `name`, `label`, `command_class`, `expression`, `timeout_seconds`, '
            . '`is_running`, `last_run_at` FROM %s WHERE `is_active` = 1',
            $cronTable
        );
        $stmt = $this->source->prepare($sql);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $rows;
    }

    private function handleStaleRunningJob(int $jobId, ?string $lastRunAt, int $timeoutSeconds): void
    {
        $lastRunTs = $lastRunAt !== null ? strtotime($lastRunAt) : false;
        if ($lastRunTs !== false && (time() - $lastRunTs) > $timeoutSeconds) {
            $this->dispatchStaleJobUnlock($jobId, time() - $lastRunTs, $timeoutSeconds);
        }
    }

    private function dispatchStaleJobUnlock(int $jobId, int $elapsed, int $timeoutSeconds): void
    {
        $body = ['elapsed' => $elapsed, 'timeout_seconds' => $timeoutSeconds];
        if ($this->source instanceof CronExecutionGatewayInterface) {
            $req = (new Psr17Factory())->createServerRequest('POST', '/api/v1/cron/unlock-timeout/' . $jobId)
                ->withParsedBody($body);
            $this->source->unlockTimeout($req, $jobId);
            return;
        }
        if ($this->source instanceof ApiClientInterface) {
            $this->source->post('/api/v1/cron/unlock-timeout/' . $jobId, $body);
            return;
        }
        CronTimeoutHandler::unlockJob($this->source, $this->tablePrefix, $jobId, $elapsed, $timeoutSeconds);
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function executeJob(array $job): array
    {
        $jobId = (int) $job['id'];
        $name = (string) $job['name'];
        $commandClass = (string) $job['command_class'];
        $lockKey = sprintf('cron:%s%d', $this->tablePrefix, $jobId);
        $skipped = ['job_id' => $jobId, 'name' => $name, 'status' => false, 'duration_ms' => 0];

        /** @var array<string, mixed> */
        return (array) $this->lockService->tryExecute(
            $lockKey,
            fn(): array => $this->runLockedJob($job, $jobId, $name, $commandClass),
            0,
            $skipped
        );
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function runLockedJob(array $job, int $jobId, string $name, string $commandClass): array
    {
        if (!$this->acquireLock($jobId)) {
            return ['job_id' => $jobId, 'name' => $name, 'status' => false, 'duration_ms' => 0];
        }

        $startMemory = memory_get_peak_usage(true);
        $startTime = microtime(true);
        $output = '';
        $errorMessage = null;
        $isSuccess = true;
        $expression = isset($job['expression']) ? (string) $job['expression'] : null;

        try {
            $task = $this->instantiateValidatedTask($commandClass);
            $output = $task->run();
            unset($task);
        } catch (Exception|Error $e) {
            $isSuccess = false;
            $errorMessage = $e->getMessage() . "\n" . $e->getTraceAsString();
        } finally {
            $durationMs = (int) round((microtime(true) - $startTime) * 1000);
            $memoryPeak = memory_get_peak_usage(true) - $startMemory;
            $this->releaseLock($jobId, $isSuccess, $durationMs, $expression);
        }

        $this->writeLog($jobId, $isSuccess, $durationMs, $memoryPeak, $output, $errorMessage);
        $this->cleanupRuntimeMemory();

        return [
            'job_id'      => $jobId,
            'name'        => $name,
            'status'      => $isSuccess,
            'duration_ms' => $durationMs,
            'output'      => $output,
        ];
    }

    private function instantiateValidatedTask(string $commandClass): CronTaskInterface
    {
        $cleanClass = trim($commandClass);
        if (preg_match(self::ALLOWED_TASK_NAMESPACE_REGEX, $cleanClass) !== 1) {
            throw new DomainException(sprintf(
                'Command class "%s" is outside the allowed App\\ namespace.',
                $cleanClass
            ));
        }
        if (!class_exists($cleanClass)) {
            throw new DomainException(sprintf('Command class "%s" not found.', $cleanClass));
        }
        if (!is_subclass_of($cleanClass, CronTaskInterface::class)) {
            throw new DomainException(sprintf(
                'Command class "%s" does not implement CronTaskInterface.',
                $cleanClass
            ));
        }

        return new $cleanClass();
    }

    private function cleanupRuntimeMemory(): void
    {
        $hadDbConfig = (InstallerConfigLoader::load()['db'] ?? []) !== [];
        RuntimeMemoryCleaner::collectAndReset(true);
        if ($hadDbConfig) {
            InstallerConfigLoader::reset();
        }
    }

    /** Atomically acquires DB lock on cron job record. */
    private function acquireLock(int $jobId): bool
    {
        if ($this->source instanceof CronExecutionGatewayInterface) {
            return $this->acquireGatewayLock($this->source, $jobId);
        }
        if ($this->source instanceof ApiClientInterface) {
            return ($this->source->post('/api/v1/cron/lock/' . $jobId)['status'] ?? true) !== false;
        }

        $cronTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_cron_records');
        $sql = sprintf(
            'UPDATE %s SET `is_running` = 1, `last_run_at` = :now WHERE `id` = :id AND `is_running` = 0',
            $cronTable
        );
        $stmt = $this->source->prepare($sql);
        $executed = $stmt->execute([':now' => date(self::DATETIME_FORMAT), ':id' => $jobId]);
        $acquired = $executed && $stmt->rowCount() === 1;
        $stmt->closeCursor();

        return $acquired;
    }

    private function acquireGatewayLock(CronExecutionGatewayInterface $gateway, int $jobId): bool
    {
        $req = (new Psr17Factory())->createServerRequest('POST', '/api/v1/cron/lock/' . $jobId);
        $res = $gateway->lock($jobId, $req);
        if ($res->getStatusCode() < 200 || $res->getStatusCode() >= 300) {
            return false;
        }
        $decoded = json_decode((string) $res->getBody(), true);

        return !is_array($decoded) || ($decoded['status'] ?? true) !== false;
    }

    /** Releases lock on cron job record and computes next scheduled run timestamp. */
    private function releaseLock(int $jobId, bool $isSuccess, int $durationMs, ?string $expression = null): void
    {
        $nextRunAt = $expression !== null
            ? $this->evaluator->computeNextRunAt($expression)?->format(self::DATETIME_FORMAT)
            : null;
        $payload = ['status' => $isSuccess ? 1 : 0, 'duration_ms' => $durationMs, 'next_run_at' => $nextRunAt];

        if ($this->source instanceof CronExecutionGatewayInterface) {
            $req = (new Psr17Factory())->createServerRequest('POST', '/api/v1/cron/unlock/' . $jobId)
                ->withParsedBody($payload);
            $this->source->unlock($req, $jobId);
            return;
        }
        if ($this->source instanceof ApiClientInterface) {
            $this->source->post('/api/v1/cron/unlock/' . $jobId, $payload);
            return;
        }

        $cronTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_cron_records');
        $sql = sprintf(
            'UPDATE %s SET `is_running` = 0, `last_status` = :status, `last_duration_ms` = :duration, '
            . '`next_run_at` = COALESCE(:next_run, `next_run_at`), `updated_at` = :now WHERE `id` = :id',
            $cronTable
        );
        $stmt = $this->source->prepare($sql);
        $stmt->execute([
            ':status' => $isSuccess ? 1 : 0, ':duration' => $durationMs,
            ':next_run' => $nextRunAt, ':now' => date(self::DATETIME_FORMAT), ':id' => $jobId,
        ]);
        $stmt->closeCursor();
    }

    /** Writes execution log record. */
    private function writeLog(
        int $jobId,
        bool $isSuccess,
        int $durationMs,
        int $memoryPeak,
        string $output,
        ?string $errorMessage
    ): void {
        $payload = [
            'job_id'            => $jobId,
            'status'            => $isSuccess ? 1 : 0,
            'duration_ms'       => $durationMs,
            'memory_peak_bytes' => max(0, $memoryPeak),
            'output_log'        => $output !== '' ? $output : null,
            'error_message'     => $errorMessage,
        ];

        if ($this->source instanceof CronExecutionGatewayInterface) {
            $this->source->log((new Psr17Factory())->createServerRequest('POST', '/api/v1/cron/log')
                ->withParsedBody($payload));
            return;
        }
        if ($this->source instanceof ApiClientInterface) {
            $this->source->post('/api/v1/cron/log', $payload);
            return;
        }

        $logTable = SqlIdentifierValidator::quote($this->tablePrefix . 'logs_cron_records');
        $sql = sprintf(
            'INSERT INTO %s (`job_id`, `status`, `duration_ms`, `memory_peak_bytes`, `output_log`, '
            . '`error_message`, `created_at`) '
            . 'VALUES (:job_id, :status, :duration_ms, :mem_peak, :output, :error, :now)',
            $logTable
        );
        $stmt = $this->source->prepare($sql);
        $stmt->execute([
            ':job_id' => $jobId, ':status' => $isSuccess ? 1 : 0, ':duration_ms' => $durationMs,
            ':mem_peak' => max(0, $memoryPeak), ':output' => $output !== '' ? $output : null,
            ':error' => $errorMessage, ':now' => date(self::DATETIME_FORMAT),
        ]);
        $stmt->closeCursor();
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchJobsViaApiClient(ApiClientInterface $client): array
    {
        /** @var array{status?: bool, success?: bool, message?: string, error?: string, data?: mixed} $payload */
        $payload = $client->get('/api/v1/cron/tasks');
        $failed = ($payload['status'] ?? true) === false
            || ($payload['success'] ?? true) === false
            || isset($payload['error']);
        if ($failed) {
            $reason = (string) ($payload['message'] ?? ($payload['error'] ?? 'Unauthorized'));
            throw new DomainException('Cron API tasks request refused: ' . $reason);
        }

        return is_array($payload['data'] ?? null) ? array_values($payload['data']) : [];
    }
}
