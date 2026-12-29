<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\MultiDbRouter;
use App\Core\Event\SystemEventDispatcherFactory;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Application\Contract\InboundEmailSyncServiceInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\InboundEmailSyncService;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailInfrastructureProbeRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\MailProtocolDriverRegistry;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlMailInfrastructureProbeRepository;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlMailRepository;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use Exception;
use PDO;
use UnexpectedValueException;

/**
 * Background Cron Task for Inbound Email Polling & Workflow Triggering.
 *
 * Connects to active inbound mailboxes over IMAP, creates email records,
 * and triggers automated workflows for incoming support tickets.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Task
 */
final class InboundEmailSyncTask implements CronTaskInterface
{
    private InboundEmailSyncServiceInterface $syncService;
    private ?MailInfrastructureProbeRepositoryInterface $probeRepo;
    private string $tablePrefix;

    public function __construct(
        ?InboundEmailSyncServiceInterface $syncService = null,
        ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?MailInfrastructureProbeRepositoryInterface $probeRepo = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = $prefix;
        if ($syncService !== null) {
            $this->syncService = $syncService;
            $this->probeRepo = $probeRepo ?? ($pdo !== null ? new SqlMailInfrastructureProbeRepository($pdo) : null);
            return;
        }

        $resolvedPdo = $pdo ?? $this->resolvePdo();
        $this->probeRepo = $probeRepo ?? new SqlMailInfrastructureProbeRepository($resolvedPdo);
        $this->syncService = new InboundEmailSyncService(
            $resolvedPdo,
            new SqlMailRepository($resolvedPdo, $prefix),
            new AesGcmEncryptionService(),
            new MailProtocolDriverRegistry(),
            SystemEventDispatcherFactory::createForPdo($resolvedPdo, $prefix),
            $prefix
        );
    }

    /**
     * Executes inbound mailbox synchronization.
     */
    public function run(): string
    {
        $mailboxesTable = $this->tablePrefix . 'mod_user_mailboxes_records';
        if ($this->probeRepo !== null && !$this->probeRepo->hasTierTable($mailboxesTable)) {
            return sprintf(
                'Inbound email sync skipped: Table "%s" does not exist in this tier.',
                $mailboxesTable
            );
        }

        $result = $this->syncService->syncInboundMailboxes();
        $summary = sprintf(
            'Inbound email sync: %d mailboxes checked, %d emails imported, %d co-owners merged.',
            $result['mailboxes_checked'],
            $result['emails_imported'],
            $result['duplicates_merged'] ?? 0
        );

        if (!empty($result['errors'])) {
            $summary .= sprintf(' Errors: %s', implode('; ', $result['errors']));
        }

        return $summary;
    }

    private function resolvePdo(): PDO
    {
        try {
            $config = InstallerConfigLoader::load();
            $dbParams = $config['db'] ?? [];

            return (new MultiDbRouter(['default' => $dbParams]))->getConnection('default');
        } catch (Exception $e) {
            error_log('[InboundEmailSyncTask] Database connection failed: ' . $e->getMessage());
            throw new UnexpectedValueException('Database connection failed: ' . $e->getMessage(), 0, $e);
        }
    }
}
