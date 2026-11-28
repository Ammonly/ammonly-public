<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\MultiDbRouter;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Application\Contract\MailSenderServiceInterface;
use App\Modules\Mail\Application\Service\MailSenderService;
use App\Modules\Mail\Application\Service\MailTemplateRenderer;
use App\Modules\Mail\Domain\Exception\SmtpConfigurationNotFoundException;
use App\Modules\Mail\Domain\Repository\MailRepositoryInterface;
use App\Modules\Mail\Infrastructure\Repository\SqlMailRepository;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use PDO;
use Exception;

/**
 * Background Task Worker for Processing Outgoing Email Queue.
 *
 * Processes pending mail queue items in batches and performs zombie
 * recovery for stuck processing items before each batch run.
 *
 * @package App\Modules\Mail\Application\Task
 */
final class ProcessMailQueueTask implements CronTaskInterface
{
    private MailRepositoryInterface $repository;
    private MailSenderServiceInterface $sender;
    private ?PDO $pdo = null;
    private string $tablePrefix;

    /**
     * ProcessMailQueueTask constructor.
     *
     * @param MailRepositoryInterface|null    $repository  Optional repository.
     * @param MailSenderServiceInterface|null $sender      Optional sender service.
     * @param PDO|null                        $pdo         Optional PDO connection.
     * @param string|null                     $tablePrefix Optional table prefix.
     */
    public function __construct(
        ?MailRepositoryInterface $repository = null,
        ?MailSenderServiceInterface $sender = null,
        ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->pdo = $pdo;
        if ($repository !== null && $sender !== null) {
            $this->repository = $repository;
            $this->sender = $sender;
            return;
        }

        $resolvedPdo = $pdo ?? $this->resolvePdo();
        $this->pdo = $resolvedPdo;
        $this->repository = $repository ?? new SqlMailRepository($resolvedPdo, $this->tablePrefix);
        $this->sender = $sender ?? new MailSenderService($this->repository, new MailTemplateRenderer());
    }

    /**
     * Executes zombie recovery then batch processes pending emails.
     *
     * @return string Execution summary log message.
     */
    public function run(): string
    {
        if ($this->pdo !== null && !$this->tableExists($this->pdo, $this->tablePrefix . 'mod_mail_queue_records')) {
            return sprintf(
                'Mail queue worker skipped: Table "%smod_mail_queue_records" does not exist in this tier.',
                $this->tablePrefix
            );
        }
        $zombieTimeout = RuntimeSettingResolver::getInt(
            'mail.queue_zombie_timeout_seconds',
            $this->pdo,
            $this->tablePrefix,
            86400
        );
        $batchSize = RuntimeSettingResolver::getInt('mail.queue_batch_size', $this->pdo, $this->tablePrefix, 500);
        $recovered = $this->repository->resetStuckToFailed($zombieTimeout);
        $pendingItems = $this->repository->findPendingQueueItems($batchSize);

        if (empty($pendingItems)) {
            return sprintf(
                'Mail queue worker: 0 processed. %d zombie items recovered.',
                $recovered
            );
        }

        $sentCount = 0;
        $failedCount = 0;

        foreach ($pendingItems as $item) {
            if (!$this->repository->markAsProcessing($item->id)) {
                continue;
            }

            try {
                $smtp = $item->smtpId !== null
                    ? $this->repository->findSmtpById($item->smtpId)
                    : $this->repository->findDefaultSmtp();

                if ($smtp === null) {
                    throw SmtpConfigurationNotFoundException::forMissingConfiguration($item->smtpId);
                }

                $this->sender->sendQueueItem($item, $smtp);
                $this->repository->markAsSent($item->id);
                $sentCount++;
            } catch (Exception $e) {
                $failedCount++;
                $this->repository->markAsFailed($item->id, $e->getMessage());
            }
        }

        return sprintf(
            'Mail queue worker: %d processed (%d sent, %d failed). %d zombie items recovered.',
            count($pendingItems),
            $sentCount,
            $failedCount,
            $recovered
        );
    }

    /**
     * Resolves default PDO database connection handle.
     *
     * @return PDO Database handle.
     */
    private function resolvePdo(): PDO
    {
        try {
            $config = InstallerConfigLoader::load();
            $dbParams = isset($config['db']) && is_array($config['db']) ? $config['db'] : [];

            $router = new MultiDbRouter(['default' => $dbParams]);
            return $router->getConnection('default');
        } catch (Exception $e) {
            error_log('[ProcessMailQueueTask] Database connection failed: ' . $e->getMessage());
            throw new \UnexpectedValueException('Database connection failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Checks if a database table exists in the target database.
     *
     * @param PDO    $pdo       Active PDO database connection.
     * @param string $tableName Name of the table to check.
     * @return bool True if table exists, false otherwise.
     */
    private function tableExists(PDO $pdo, string $tableName): bool
    {
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $pdo->prepare('SELECT 1 FROM sqlite_master WHERE type = \'table\' AND name = :t');
                $stmt->execute([':t' => $tableName]);
                return $stmt->fetchColumn() !== false;
            }

            $stmt = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($tableName));
            return $stmt !== false && $stmt->fetchColumn() !== false;
        } catch (Exception $e) {
            error_log('[ProcessMailQueueTask] tableExists check failed: ' . $e->getMessage());
            return false;
        }
    }
}
