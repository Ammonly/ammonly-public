<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\MultiDbRouter;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Engine\Infrastructure\Settings\EngineSettings;
use App\Core\Event\SystemEventDispatcher;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Application\Listener\WorkflowRecordLifecycleListener;
use App\Modules\Automation\Application\Service\WorkflowDagEngine;
use App\Modules\Automation\Infrastructure\Repository\SqlWorkflowRepository;
use App\Modules\Mail\Application\Contract\InboundEmailSyncServiceInterface;
use App\Modules\Mail\Application\Service\InboundEmailSyncService;
use App\Modules\Mail\Infrastructure\Protocol\MailProtocolDriverRegistry;
use App\Modules\Mail\Infrastructure\Repository\SqlMailRepository;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use PDO;
use Exception;

/**
 * Background Cron Task for Inbound Email Polling & Workflow Triggering.
 *
 * Connects to active inbound mailboxes over IMAP, creates email records,
 * and triggers automated workflows for incoming support tickets.
 *
 * @package App\Modules\Mail\Application\Task
 */
final class InboundEmailSyncTask implements CronTaskInterface
{
    private InboundEmailSyncServiceInterface $syncService;
    private ?PDO $pdo = null;
    private string $tablePrefix;

    /**
     * @param InboundEmailSyncServiceInterface|null $syncService Optional sync service instance.
     * @param PDO|null                              $pdo         Optional database connection.
     * @param string|null                           $tablePrefix Database table prefix (resolves dynamically if null).
     */
    public function __construct(
        ?InboundEmailSyncServiceInterface $syncService = null,
        ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = $prefix;
        $this->pdo = $pdo;
        if ($syncService !== null) {
            $this->syncService = $syncService;
            return;
        }

        $resolvedPdo = $pdo ?? $this->resolvePdo();
        $this->pdo = $resolvedPdo;
        $mailRepo = new SqlMailRepository($resolvedPdo, $prefix);
        $encryption = new AesGcmEncryptionService();
        $driverRegistry = new MailProtocolDriverRegistry();

        $auditRepo = new SqlAuditRepository($resolvedPdo, $prefix);
        $engineSettings = new EngineSettings($resolvedPdo, $prefix);
        $workflowRepo = new SqlWorkflowRepository($resolvedPdo, $prefix);
        $workflowEngine = new WorkflowDagEngine($workflowRepo, $resolvedPdo, $prefix);
        $workflowListener = new WorkflowRecordLifecycleListener($workflowEngine);
        $dispatcher = new SystemEventDispatcher($auditRepo, $engineSettings, null, $workflowListener);

        $this->syncService = new InboundEmailSyncService(
            $resolvedPdo,
            $mailRepo,
            $encryption,
            $driverRegistry,
            $dispatcher,
            $prefix
        );
    }

    /**
     * Executes inbound mailbox synchronization.
     *
     * @return string Execution summary message.
     */
    public function run(): string
    {
        if ($this->pdo !== null
            && !$this->tableExists($this->pdo, $this->tablePrefix . 'mod_user_mailboxes_records')
        ) {
            return sprintf(
                'Inbound email sync skipped: Table "%smod_user_mailboxes_records" does not exist in this tier.',
                $this->tablePrefix
            );
        }
        $result = $this->syncService->syncInboundMailboxes();
        $checked = $result['mailboxes_checked'];
        $imported = $result['emails_imported'];
        $merged = $result['duplicates_merged'] ?? 0;
        $errors = $result['errors'];

        $summary = sprintf(
            'Inbound email sync: %d mailboxes checked, %d emails imported, %d co-owners merged.',
            $checked,
            $imported,
            $merged
        );

        if (!empty($errors)) {
            $summary .= sprintf(' Errors: %s', implode('; ', $errors));
        }

        return $summary;
    }

    /**
     * Resolves default PDO connection using installer config.
     *
     * @return PDO Database handle.
     */
    private function resolvePdo(): PDO
    {
        try {
            $config = InstallerConfigLoader::load();
            $dbParams = $config['db'] ?? [];

            $router = new MultiDbRouter(['default' => $dbParams]);
            return $router->getConnection('default');
        } catch (Exception $e) {
            error_log('[InboundEmailSyncTask] Database connection failed: ' . $e->getMessage());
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
            error_log('[InboundEmailSyncTask] tableExists check failed: ' . $e->getMessage());
            return false;
        }
    }
}
