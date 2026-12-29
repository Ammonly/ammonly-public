<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\MultiDbRouter;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Application\Contract\MailSenderServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailSenderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\MailTemplateRenderer;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\SmtpConfigurationNotFoundException;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailInfrastructureProbeRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlMailInfrastructureProbeRepository;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlMailRepository;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use Exception;
use PDO;
use UnexpectedValueException;

/**
 * Background Task Worker for Processing Outgoing Email Queue.
 *
 * Processes pending mail queue items in batches and performs zombie
 * recovery for stuck processing items before each batch run.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Task
 */
final class ProcessMailQueueTask implements CronTaskInterface
{
    private MailRepositoryInterface $repository;
    private MailSenderServiceInterface $sender;
    private ?PDO $pdo;
    private ?MailInfrastructureProbeRepositoryInterface $probeRepo;
    private string $tablePrefix;

    public function __construct(
        ?MailRepositoryInterface $repository = null,
        ?MailSenderServiceInterface $sender = null,
        ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?MailInfrastructureProbeRepositoryInterface $probeRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if ($repository !== null && $sender !== null) {
            $this->pdo = $pdo;
            $this->repository = $repository;
            $this->sender = $sender;
            $this->probeRepo = $probeRepo ?? ($pdo !== null ? new SqlMailInfrastructureProbeRepository($pdo) : null);
            return;
        }

        $resolvedPdo = $pdo ?? $this->resolvePdo();
        $this->pdo = $resolvedPdo;
        $this->probeRepo = $probeRepo ?? new SqlMailInfrastructureProbeRepository($resolvedPdo);
        $this->repository = $repository ?? new SqlMailRepository($resolvedPdo, $this->tablePrefix);
        $this->sender = $sender ?? new MailSenderService($this->repository, new MailTemplateRenderer());
    }

    /**
     * Executes zombie recovery then batch processes pending emails.
     */
    public function run(): string
    {
        $queueTable = $this->tablePrefix . 'mod_mail_queue_records';
        if ($this->probeRepo !== null && !$this->probeRepo->hasTierTable($queueTable)) {
            return sprintf(
                'Mail queue worker skipped: Table "%s" does not exist in this tier.',
                $queueTable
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

        if ($pendingItems === []) {
            return sprintf('Mail queue worker: 0 processed. %d zombie items recovered.', $recovered);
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

    private function resolvePdo(): PDO
    {
        try {
            $config = InstallerConfigLoader::load();
            $dbParams = isset($config['db']) && is_array($config['db']) ? $config['db'] : [];

            return (new MultiDbRouter(['default' => $dbParams]))->getConnection('default');
        } catch (Exception $e) {
            error_log('[ProcessMailQueueTask] Database connection failed: ' . $e->getMessage());
            throw new UnexpectedValueException('Database connection failed: ' . $e->getMessage(), 0, $e);
        }
    }
}
