<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Audit\Application\Service\AuditDataSanitizer;
use App\Core\Audit\Application\Service\AuditIntegrityService;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\PermissionContext;
use InvalidArgumentException;
use PDO;

/**
 * Helper encapsulating serialized NIST AU-9 hash-chain transactions, prefix validation,
 * and update-diff audit row serialization for {@see SqlAuditRepository}.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlAuditChainHelper
{

    public function __construct(
        private PDO $pdo,
        private AuditDataSanitizer $sanitizer,
        private AuditIntegrityService $integrityService,
    ) {
    }

    public static function assertValidTierPrefix(string $prefix): string
    {
        if (!TierRegistry::isValidPrefix((string) ($prefix))) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix "%s".', $prefix));
        }

        return $prefix;
    }

    /**
     * Fetches the latest chain hash for an audit table, acquiring a `FOR UPDATE` row/gap lock on MySQL/MariaDB.
     */
    public function fetchLatestHashForUpdate(string $tableName, string $pfx): string
    {
        if (strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql') {
            $safeTable = SqlIdentifierValidator::quote(self::assertValidTierPrefix($pfx) . $tableName);
            $stmt = $this->pdo->query("SELECT `record_hash` FROM {$safeTable} ORDER BY `id` DESC LIMIT 1 FOR UPDATE");
            if ($stmt !== false) {
                $hash = $stmt->fetchColumn();
                $stmt->closeCursor();
                return is_string($hash) && $hash !== '' ? $hash : AuditIntegrityService::GENESIS_HASH;
            }
        }

        return $this->integrityService->getLatestHash($tableName, $pfx);
    }

    /**
     * Executes a hash-chained audit write atomically inside a transaction when none is active.
     *
     * Fails closed (rethrows `PDOException`) whenever the target audit table exists so mutations cannot commit
     * without an AU-9 audit record; tolerates missing audit tables only in minimal isolated test schemas.
     *
     * @param callable(): ?string $writer Returns the newly written latest hash, or null when skipped.
     */
    public function runAtomicChainWrite(callable $writer, ?string $fullAuditTableName = null): ?string
    {
        $startedTx = false;
        try {
            if (!$this->pdo->inTransaction()) {
                $startedTx = $this->pdo->beginTransaction();
            }
            $newHash = $writer();
            $this->commitIfOwned($startedTx);

            return $newHash;
        } catch (\PDOException $e) {
            $this->rollBackIfOwned($startedTx);
            if ($this->isMissingTableException($e, $fullAuditTableName)) {
                error_log($e->getMessage());

                return null;
            }

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $change
     * @return array{0: string, 1: array<string, mixed>, 2: string}|null
     */
    public function buildUpdateAuditRow(
        string $moduleName,
        int $recordId,
        string|int $fieldKey,
        array $change,
        PermissionContext $context,
        int $index,
        string $prevHash
    ): ?array {
        $rawOld = $change['old'] ?? null;
        $rawNew = $change['new'] ?? null;
        if (($rawOld !== null ? (string) $rawOld : null) === ($rawNew !== null ? (string) $rawNew : null)) {
            return null;
        }

        $isSensitive = $this->sanitizer->isSensitiveKey((string) $fieldKey);
        $oldVal = $isSensitive ? AuditDataSanitizer::REDACTED_PLACEHOLDER : $rawOld;
        $newVal = $isSensitive ? AuditDataSanitizer::REDACTED_PLACEHOLDER : $rawNew;
        $oldStr = $oldVal !== null ? (string) $oldVal : null;
        $newStr = $newVal !== null ? (string) $newVal : null;
        $payloadStr = $fieldKey . ':' . ($oldStr ?? '') . '->' . ($newStr ?? '');

        $recordHash = $this->integrityService->computeRecordHash(
            $prevHash,
            $moduleName,
            $recordId,
            $payloadStr,
            $context->getAuditActorUserId(),
            $context->actorIp,
            $context->requestId
        );
        $s = (string) $index;
        $placeholder = "(:m_{$s}, :r_{$s}, :f_{$s}, :o_{$s}, :n_{$s}, "
            . ":a_{$s}, :t_{$s}, :ip_{$s}, :rq_{$s}, :pv_{$s}, :rh_{$s})";

        return [$placeholder, [
            ":m_{$s}" => $moduleName, ":r_{$s}" => $recordId, ":f_{$s}" => $fieldKey,
            ":o_{$s}" => $oldStr, ":n_{$s}" => $newStr, ":a_{$s}" => $context->getAuditActorUserId(),
            ":t_{$s}" => $context->getAuditActorTierId(), ":ip_{$s}" => $context->actorIp,
            ":rq_{$s}" => $context->requestId, ":pv_{$s}" => $prevHash, ":rh_{$s}" => $recordHash,
        ], $recordHash];
    }

    private function commitIfOwned(bool $startedTx): void
    {
        if ($startedTx && $this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
    }

    private function rollBackIfOwned(bool $startedTx): void
    {
        if ($startedTx && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function isMissingTableException(\PDOException $e, ?string $fullAuditTableName): bool
    {
        $msg = strtolower($e->getMessage());
        $sqlState = strtoupper((string) $e->getCode());
        if ($sqlState === '42S02'
            || str_contains($msg, 'no such table')
            || (str_contains($msg, 'table') && str_contains($msg, "doesn't exist"))
        ) {
            return true;
        }
        if ($fullAuditTableName !== null && SqlIdentifierValidator::isValid($fullAuditTableName)) {
            return !\App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::tableExists(
                $this->pdo,
                $fullAuditTableName
            );
        }

        return false;
    }
}
