<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Domain\Repository\RecordPasswordRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * SQL persistence implementation of RecordPasswordRepositoryInterface with strict active-tier isolation
 * and NIST SP 800-53 AU-9 hash-chained password update audit logging.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlRecordPasswordRepository implements RecordPasswordRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
        private ?AuditRepositoryInterface $auditRepo = null,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function updatePassword(string $module, int $id, string $hash, ?string $retainSessionToken = null): bool
    {
        $table = SqlIdentifierValidator::quote($this->resolveTargetTable($module));
        try {
            $stmt = $this->pdo->prepare(sprintf('UPDATE %s SET `password_hash` = :hash WHERE `id` = :id', $table));
            $stmt->execute([':hash' => $hash, ':id' => $id]);

            if ($stmt->rowCount() === 0 && !$this->recordExists($module, $id)) {
                return false;
            }

            $this->invalidateUserSessions($id, $module, $retainSessionToken);

            return true;
        } catch (Exception $e) {
            error_log('[SqlRecordPasswordRepository] updatePassword error: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function verifyCurrentPassword(string $module, int $id, string $plainPassword): bool
    {
        if (trim($plainPassword) === '') {
            return false;
        }

        $verified = false;
        $table = SqlIdentifierValidator::quote($this->resolveTargetTable($module));
        try {
            $stmt = $this->pdo->prepare(sprintf('SELECT `password_hash` FROM %s WHERE `id` = :id LIMIT 1', $table));
            $stmt->execute([':id' => $id]);
            $storedHash = $stmt !== false ? $stmt->fetchColumn() : false;
            if (is_string($storedHash) && $storedHash !== '') {
                $verified = password_verify($plainPassword, $storedHash);
            }
        } catch (Exception $e) {
            error_log('[SqlRecordPasswordRepository] verifyCurrentPassword error: ' . $e->getMessage());
        }

        return $verified;
    }

    /**
     * Revokes active user sessions strictly within the target tier session table upon credential change.
     */
    private function invalidateUserSessions(int $userId, string $module = '', ?string $retainSessionToken = null): void
    {
        $tier = $module !== ''
            ? $this->resolveTargetTier($module)
            : (new TierPrefixResolver())->resolveTier();
        $table = $tier->sessionsTable();

        if ($this->tableExists($table)) {
            $safeTable = SqlIdentifierValidator::quote($table);
            try {
                if ($retainSessionToken !== null && $retainSessionToken !== '') {
                    $delStmt = $this->pdo->prepare(
                        sprintf('DELETE FROM %s WHERE `user_id` = :uid AND `session` != :sess', $safeTable)
                    );
                    $delStmt->execute([':uid' => $userId, ':sess' => $retainSessionToken]);
                } else {
                    $delStmt = $this->pdo->prepare(sprintf('DELETE FROM %s WHERE `user_id` = :uid', $safeTable));
                    $delStmt->execute([':uid' => $userId]);
                }
            } catch (Exception $e) {
                error_log(sprintf('[SqlRecordPasswordRepository] Purge %s error: %s', $table, $e->getMessage()));
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function recordExists(string $module, int $id): bool
    {
        $table = SqlIdentifierValidator::quote($this->resolveTargetTable($module));
        try {
            $stmt = $this->pdo->prepare(sprintf('SELECT 1 FROM %s WHERE `id` = :id LIMIT 1', $table));
            $stmt->execute([':id' => $id]);

            return $stmt !== false && $stmt->fetchColumn() !== false;
        } catch (Exception $e) {
            error_log('[SqlRecordPasswordRepository] recordExists error: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function logPasswordAudit(string $module, int $id, PermissionContext $context): void
    {
        try {
            $pfx = $this->resolveTargetTier($module)->prefix();
            $auditRepo = $this->auditRepo ?? new SqlAuditRepository($this->pdo, $pfx);
            $effectiveContext = $context->actorIp !== ''
                ? $context
                : new PermissionContext(
                    actorUserId: $context->actorUserId,
                    actorIp: '127.0.0.1',
                    isSuperuser: $context->isSuperuser,
                    ownerScopeEnabled: $context->ownerScopeEnabled,
                    requestId: $context->requestId,
                    actorProfileId: $context->actorProfileId,
                    actorAccessId: $context->actorAccessId,
                    actorStructureIds: $context->actorStructureIds,
                    actorTierId: $context->actorTierId,
                    actorCompanyId: $context->actorCompanyId,
                    actorEmail: $context->actorEmail,
                );

            $auditRepo->logUpdate(
                $module,
                $id,
                ['password_hash' => ['old' => 'previous', 'new' => 'updated']],
                $effectiveContext
            );
        } catch (Exception $e) {
            error_log('[SqlRecordPasswordRepository] logPasswordAudit error: ' . $e->getMessage());
        }
    }

    /**
     * Resolves target table name strictly within the resolved tier (zero cross-tier fallback).
     */
    public function resolveTargetTable(string $module): string
    {
        return $this->resolveTargetTier($module)->usersTable();
    }

    private function resolveTargetTier(string $module): AppTier
    {
        if (str_contains($module, '.')) {
            $tierKey = explode('.', $module, 2)[0];
            $tier = AppTier::tryFromProfile($tierKey);
            if ($tier !== null) {
                return $tier;
            }
        }

        $mappedTier = BootstrapModuleCatalogConfig::resolveDefaultPasswordTier($module);
        if ($mappedTier !== null) {
            return $mappedTier;
        }

        return (new TierPrefixResolver())->resolveTier();
    }

    /**
     * Checks whether the given table exists in the database.
     */
    public function tableExists(string $tableName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }
        try {
            $safeTable = SqlIdentifierValidator::quote($tableName);
            $stmt = $this->pdo->query(sprintf('SELECT 1 FROM %s LIMIT 1', $safeTable));

            return $stmt !== false;
        } catch (Exception $e) {
            if (!str_contains($e->getMessage(), 'no such table') && !str_contains($e->getMessage(), "doesn't exist")) {
                error_log("[SqlRecordPasswordRepository] tableExists error: {$tableName} - " . $e->getMessage());
            }

            return false;
        }
    }
}
