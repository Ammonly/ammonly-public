<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\ApiClientInterface;
use App\Core\Cron\Application\Contract\CronExecutionGatewayInterface;
use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Cron\Infrastructure\Repository\SqlCronMaintenanceRepository;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;

/**
 * Cleanup Old Cron Logs Background Task Service reading retention days from `#8 settings_parameters`
 * (`cron_log_retention_days`).
 *
 * @package App\Core\Cron\Application\Task
 */
readonly class CleanupCronLogsTask implements CronTaskInterface
{
    private string $tablePrefix;

    public function __construct(
        private CronExecutionGatewayInterface|ApiClientInterface|PDO|null $source = null,
        ?string $tablePrefix = null,
        private ?int $retentionDays = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /** {@inheritdoc} */
    public function run(): string
    {
        $source = $this->source ?? $this->resolvePdo();
        $pdo = $source instanceof PDO ? $source : null;
        $resolvedDays = $this->retentionDays
            ?? RuntimeSettingResolver::getInt('cron_log_retention_days', $pdo, $this->tablePrefix, 3650);
        $retentionDays = max(1, $resolvedDays);

        $apiResult = $this->runViaApi($source, $retentionDays);
        if ($apiResult !== null) {
            return $apiResult;
        }

        if ($source instanceof PDO) {
            $cutoffDate = date('Y-m-d H:i:s', time() - ($retentionDays * 86400));
            $deletedCount = (new SqlCronMaintenanceRepository($source))->deleteLogsOlderThan(
                $this->tablePrefix,
                $cutoffDate
            );

            return sprintf(
                'Cleaned up %d old cron execution log(s) older than %d day(s) (Cutoff: %s).',
                $deletedCount,
                $retentionDays,
                $cutoffDate
            );
        }

        return 'Cleanup skipped: No database or API connection available.';
    }

    private function runViaApi(mixed $source, int $retentionDays): ?string
    {
        if ($source instanceof CronExecutionGatewayInterface) {
            $factory = new Psr17Factory();
            $req = $factory->createServerRequest('POST', '/api/v1/cron/tasks/cleanup-logs')
                ->withParsedBody(['retention_days' => $retentionDays]);
            $response = $source->cleanupLogs($req);
            $data = (array) json_decode((string) $response->getBody(), true);

            return (string) ($data['message'] ?? 'Cleanup executed via API.');
        }

        if ($source instanceof ApiClientInterface) {
            $data = $source->post('/api/v1/cron/tasks/cleanup-logs', [
                'retention_days' => $retentionDays,
            ]);

            return (string) ($data['message'] ?? 'Cleanup executed via API.');
        }

        return null;
    }

    private function resolvePdo(): ?PDO
    {
        return FallbackPdoResolver::resolveDefaultConnection();
    }
}
