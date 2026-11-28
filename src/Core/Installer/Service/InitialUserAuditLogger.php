<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use Exception;

/**
 * Dispatches and verifies immutable CREATE audit log entries for initial provisioned users.
 *
 * @package App\Core\Installer\Service
 */
final class InitialUserAuditLogger
{
    public function __construct(
        private readonly ?AuditRepositoryInterface $auditRepository = null
    ) {
    }

    /**
     * Records CREATE audit log entry for provisioned user account.
     *
     * @param PDO                  $pdo        Active connection.
     * @param string               $profile    Active profile ('admin' or 'user').
     * @param array<string, mixed> $recordData User record attributes.
     * @param string|null          $cCn        Optional display name override.
     * @param string|null          $now        Optional creation timestamp override.
     * @return bool True if audit record was successfully written and verified.
     */
    public function logUserCreation(
        PDO $pdo,
        string $profile,
        array $recordData,
        ?string $cCn = null,
        ?string $now = null
    ): bool {
        $tier = AppTier::fromProfile($profile);
        $prefix = $tier->prefix();
        $moduleName = $tier->usersModuleName();
        $payload = $recordData;
        unset($payload['password_hash']);
        if (!$tier->isCrm()) {
            unset($payload['dav_account'], $payload['has_dav_account']);
        }

        if (!isset($payload['c_cn']) && $cCn !== null) {
            $payload['c_cn'] = $cCn;
        }
        if (!isset($payload['created_at']) && $now !== null) {
            $payload['created_at'] = $now;
        }
        if (isset($recordData['title']) && !isset($payload['job_title'])) {
            $payload['job_title'] = $recordData['title'];
        }
        if (isset($recordData['isSuperuser']) && !isset($payload['is_superuser'])) {
            $payload['is_superuser'] = $recordData['isSuperuser'] ? 1 : 0;
        }

        if (!isset($payload['status'])) {
            $payload['status'] = 'active';
        }

        $recordId = (int) ($recordData['id'] ?? 0);

        return $this->dispatch($pdo, $moduleName, $recordId, $payload, $prefix);
    }

    /**
     * Records CREATE audit log entry for system internal daemon.
     *
     * @param PDO                        $pdo             Active connection.
     * @param string                     $profile         Active profile ('admin' or 'user').
     * @param array<string, mixed>|string $daemonDataOrNow Daemon record attributes or timestamp string.
     * @return bool True if audit record was written.
     */
    public function logDaemonCreation(
        PDO $pdo,
        string $profile,
        array|string $daemonDataOrNow = []
    ): bool {
        $tier = AppTier::fromProfile($profile);
        $prefix = $tier->prefix();
        $moduleName = $tier->usersModuleName();

        if (is_string($daemonDataOrNow)) {
            $now = $daemonDataOrNow;
            $payload = [
                'id'             => 1,
                'username'       => 'system',
                'first_name'     => 'System',
                'last_name'      => 'Internal',
                'c_cn'           => 'System Internal',
                'email'          => 'system@localhost.localdomain',
                'status'         => 'inactive',
                'special_access' => 0,
                'profile_id'     => 1,
                'is_superuser'   => 1,
                'created_by'     => 1,
                'owner'          => 1,
                'co_owners'      => null,
                'created_at'     => $now,
                'updated_at'     => $now,
            ];
        } else {
            $payload = $daemonDataOrNow;
            unset($payload['password_hash']);
        }

        return $this->dispatch($pdo, $moduleName, 1, $payload, $prefix);
    }

    /**
     * Checks if a creation audit entry exists in database for specified user record.
     *
     * @param PDO    $pdo        Active connection.
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Entity primary key ID.
     * @param string $prefix     Table prefix.
     * @return bool True if audit record is confirmed.
     */
    public function hasAuditLog(PDO $pdo, string $moduleName, int $recordId, ?string $prefix = null): bool
    {
        $prefixes = ($prefix !== null && $prefix !== '')
            ? [$prefix]
            : array_unique([
                (new TierPrefixResolver())->resolvePrefix(),
                AppTier::PREFIX_PANEL,
                AppTier::PREFIX_HELPDESK,
                AppTier::PREFIX_CRM,
                AppTier::PREFIX_SHOP,
            ]);
        foreach ($prefixes as $pfx) {
            if (!SqlIdentifierValidator::isValid($pfx)) {
                continue;
            }
            try {
                $table = SqlIdentifierValidator::quote($pfx . 'logs_audit_create_records');
                $stmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE `module_name` = :mod AND `record_id` = :id"
                );
                $stmt->execute([':mod' => $moduleName, ':id' => $recordId]);
                $count = (int) $stmt->fetchColumn();
                if ($count > 0) {
                    return true;
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        return false;
    }

    /**
     * Internal audit log dispatcher.
     *
     * @param PDO                  $pdo        Active connection.
     * @param string               $moduleName Module machine name.
     * @param int                  $recordId   Created record ID.
     * @param array<string, mixed> $payload    Sanitized payload.
     * @param string               $prefix     Table prefix.
     * @return bool True on success.
     */
    private function dispatch(
        PDO $pdo,
        string $moduleName,
        int $recordId,
        array $payload,
        string $prefix
    ): bool {
        try {
            if ($this->auditRepository === null && $this->hasAuditLog($pdo, $moduleName, $recordId, $prefix)) {
                return true;
            }
            $audit = $this->auditRepository ?? new SqlAuditRepository($pdo, $prefix);
            $context = PermissionContext::createSuperuser(1);
            $audit->logCreate($moduleName, $recordId, $payload, $context);
            return $this->hasAuditLog($pdo, $moduleName, $recordId, $prefix);
        } catch (Exception $e) {
            error_log('InitialUserAuditLogger::dispatch audit write failed: ' . $e->getMessage());
            return false;
        }
    }
}
