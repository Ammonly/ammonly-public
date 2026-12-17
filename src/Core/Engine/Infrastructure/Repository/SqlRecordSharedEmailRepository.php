<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Transformer\SharedEmailsTransformer;
use App\Core\Engine\Domain\Repository\RecordSharedEmailRepositoryInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use PDO;

/**
 * SQL repository managing dedicated per-module `{records_table}_shared` rows for UIType 7009 (`shared_with`)
 * strictly isolated to the active tier prefix and guarded by atomic transactions.
 */
final class SqlRecordSharedEmailRepository implements RecordSharedEmailRepositoryInterface, ResettableCacheInterface
{
    private readonly string $tablePrefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public static function clearTableCache(): void
    {
        RecordCompanionTableResolver::clearCache();
    }

    public static function resetMemoryState(): void
    {
        self::clearTableCache();
    }

    /** {@inheritdoc} */
    public function findSharedEmails(string $moduleName, int $recordId): array
    {
        $target = $this->resolveTarget($moduleName, null, false);
        if ($target['table'] === null || $recordId <= 0) {
            return [];
        }

        $safeTable = SqlIdentifierValidator::quote($target['table']);
        if ($target['isDedicated']) {
            $stmt = $this->pdo->prepare(
                "SELECT `first_name`, `last_name`, `email` FROM {$safeTable} "
                . 'WHERE `record_id` = :rid ORDER BY `id` ASC'
            );
            $stmt->execute([':rid' => $recordId]);
        } else {
            $stmt = $this->pdo->prepare(
                "SELECT `first_name`, `last_name`, `email` FROM {$safeTable} "
                . 'WHERE `module_name` = :mod AND `record_id` = :rid ORDER BY `id` ASC'
            );
            $stmt->execute([':mod' => $moduleName, ':rid' => $recordId]);
        }

        $entries = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (is_array($row) && isset($row['email']) && (string) $row['email'] !== '') {
                $entries[] = [
                    'first_name' => (string) ($row['first_name'] ?? ''),
                    'last_name'  => (string) ($row['last_name'] ?? ''),
                    'email'      => strtolower((string) $row['email']),
                ];
            }
        }

        return $entries;
    }

    /** {@inheritdoc} */
    public function syncSharedEmails(string $moduleName, int $recordId, array $entries): void
    {
        if ($recordId <= 0 || trim($moduleName) === '') {
            return;
        }
        $target = $this->resolveTarget($moduleName, null, !$this->pdo->inTransaction());
        if ($target['table'] === null) {
            return;
        }

        $normalized = SharedEmailsTransformer::parseEntries($entries);
        $startedTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
        try {
            $this->deleteForRecordOnTable($target['table'], $target['isDedicated'], $moduleName, $recordId);
            if ($normalized !== []) {
                $this->insertSharedEmails(
                    $target['table'], $target['isDedicated'], $moduleName, $recordId, $normalized
                );
            }
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function hasSharedEmail(string $moduleName, int $recordId, string $email): bool
    {
        $cleanEmail = strtolower(trim($email));
        $target = $this->resolveTarget($moduleName, null, false);
        if ($target['table'] === null || $recordId <= 0 || $cleanEmail === '') {
            return false;
        }

        $safeTable = SqlIdentifierValidator::quote($target['table']);
        if ($target['isDedicated']) {
            $stmt = $this->pdo->prepare(
                "SELECT 1 FROM {$safeTable} WHERE `email` = :email AND `record_id` = :rid LIMIT 1"
            );
            $stmt->execute([':email' => $cleanEmail, ':rid' => $recordId]);

            return $stmt->fetchColumn() !== false;
        }

        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$safeTable} WHERE `email` = :email AND `module_name` = :mod AND `record_id` = :rid LIMIT 1"
        );
        $stmt->execute([':email' => $cleanEmail, ':mod' => $moduleName, ':rid' => $recordId]);

        return $stmt->fetchColumn() !== false;
    }

    /** {@inheritdoc} */
    public function deleteForRecord(string $moduleName, int $recordId): void
    {
        $target = $this->resolveTarget($moduleName, null, false);
        if ($target['table'] === null || $recordId <= 0) {
            return;
        }

        $this->deleteForRecordOnTable($target['table'], $target['isDedicated'], $moduleName, $recordId);
    }

    public function resolveTable(?string $moduleName = null, ?string $explicitPrefix = null): ?string
    {
        return $this->resolveTarget($moduleName, $explicitPrefix, false)['table'];
    }

    /** @return array{table: string|null, isDedicated: bool} */
    public function resolveTarget(
        ?string $moduleName = null,
        ?string $explicitPrefix = null,
        bool $autoCreate = false,
    ): array {
        $fallbackPrefix = $this->tablePrefix !== ''
            ? $this->tablePrefix
            : (new TierPrefixResolver())->resolvePrefix($moduleName);
        $prefix = $explicitPrefix ?? $fallbackPrefix;
        if (!TierRegistry::isValidPrefix((string) $prefix)) {
            return ['table' => null, 'isDedicated' => false];
        }

        return RecordCompanionTableResolver::resolveSharedEmailsTarget(
            $this->pdo,
            (string) $prefix,
            (string) ($moduleName ?? ''),
            null,
            $autoCreate
        );
    }

    /**
     * @param list<array{first_name: string, last_name: string, email: string}> $entries
     */
    private function insertSharedEmails(
        string $table,
        bool $isDedicated,
        string $moduleName,
        int $recordId,
        array $entries,
    ): void {
        $safeTable = SqlIdentifierValidator::quote($table);
        if ($isDedicated) {
            $ins = $this->pdo->prepare(
                "INSERT INTO {$safeTable} (`record_id`, `email`, `first_name`, `last_name`) "
                . 'VALUES (:rid, :email, :fname, :lname)'
            );
            foreach ($entries as $entry) {
                $ins->execute([
                    ':rid'   => $recordId,
                    ':email' => $entry['email'],
                    ':fname' => $entry['first_name'],
                    ':lname' => $entry['last_name'],
                ]);
            }

            return;
        }

        $ins = $this->pdo->prepare(
            "INSERT INTO {$safeTable} (`module_name`, `record_id`, `email`, `first_name`, `last_name`) "
            . 'VALUES (:mod, :rid, :email, :fname, :lname)'
        );
        foreach ($entries as $entry) {
            $ins->execute([
                ':mod'   => $moduleName,
                ':rid'   => $recordId,
                ':email' => $entry['email'],
                ':fname' => $entry['first_name'],
                ':lname' => $entry['last_name'],
            ]);
        }
    }

    private function deleteForRecordOnTable(
        string $table,
        bool $isDedicated,
        string $moduleName,
        int $recordId,
    ): void {
        $safeTable = SqlIdentifierValidator::quote($table);
        if ($isDedicated) {
            $this->pdo->prepare("DELETE FROM {$safeTable} WHERE `record_id` = :rid")
                ->execute([':rid' => $recordId]);

            return;
        }

        $this->pdo->prepare("DELETE FROM {$safeTable} WHERE `module_name` = :mod AND `record_id` = :rid")
            ->execute([':mod' => $moduleName, ':rid' => $recordId]);
    }
}
