<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Repository\ApiLoggerInterface;
use App\Core\Api\Infrastructure\Repository\SqlApiLoggerRepository;
use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\MultiDbRouter;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use PDO;

/**
 * Cleanup Old API Access Logs Background Task Service reading retention windows from `#8 settings_parameters`
 * (`api_log_retention_days`, `api_error_log_retention_days`).
 *
 * @package App\Core\Cron\Application\Task
 */
readonly class CleanupApiLogsTask implements CronTaskInterface
{
    public function __construct(
        private ApiLoggerInterface|PDO|null $logger = null,
        private ?int $standardRetentionDays = null,
        private ?int $errorRetentionDays = null,
    ) {
    }

    /** {@inheritdoc} */
    public function run(): string
    {
        $source = $this->logger ?? $this->resolveLogger();
        $pdo = $source instanceof PDO ? $source : null;
        $standardDays = $this->standardRetentionDays
            ?? RuntimeSettingResolver::getInt('api_log_retention_days', $pdo, AppTier::panel()->prefix(), 3650);
        $errorDays = $this->errorRetentionDays
            ?? RuntimeSettingResolver::getInt('api_error_log_retention_days', $pdo, AppTier::panel()->prefix(), 3650);

        $logger = $source instanceof PDO ? new SqlApiLoggerRepository($source) : $source;
        $deleted = $logger->purgeExpiredLogs($standardDays, $errorDays);

        return sprintf(
            'Cleaned up %d expired API request log(s) (Standard retention: %dd, Error retention: %dd).',
            $deleted,
            $standardDays,
            $errorDays
        );
    }

    private function resolveLogger(): PDO
    {
        $config = InstallerConfigLoader::load();
        $dbParams = $config['db'] ?? [];
        $router = new MultiDbRouter(['default' => $dbParams]);

        return $router->getConnection('default');
    }
}
