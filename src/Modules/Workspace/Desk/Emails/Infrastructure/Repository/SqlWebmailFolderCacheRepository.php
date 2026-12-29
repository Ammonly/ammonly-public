<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailFolderCacheRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation for mailbox folder hierarchy cache, special-folder mapping, and folder ordering persistence.
 */
final class SqlWebmailFolderCacheRepository implements WebmailFolderCacheRepositoryInterface, ResettableCacheInterface
{
    private const int MAX_VERIFIED_TABLES = 256;

    /** @var array<string, bool> */
    private static array $verifiedTables = [];

    public static function resetMemoryState(): void
    {
        self::$verifiedTables = [];
    }

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?string $tierPrefix = null,
    ) {
    }

    public function readCachedFoldersJson(int $mailboxId): ?string
    {
        $tbl = $this->resolveMailboxesTable();
        if ($tbl === null) {
            return null;
        }
        $quotedTbl = SqlIdentifierValidator::quote($tbl);
        $stmt = $this->pdo->prepare("SELECT `cached_folders` FROM {$quotedTbl} WHERE `id` = :id");
        if ($stmt === false) {
            return null;
        }
        $stmt->execute([':id' => $mailboxId]);
        $val = $stmt->fetchColumn();

        return is_string($val) && $val !== '' ? $val : null;
    }

    public function writeCachedFoldersJson(int $mailboxId, ?string $json): void
    {
        $tbl = $this->resolveMailboxesTable();
        if ($tbl === null) {
            return;
        }
        $quotedTbl = SqlIdentifierValidator::quote($tbl);
        if ($json === null) {
            $stmt = $this->pdo->prepare("UPDATE {$quotedTbl} SET `cached_folders` = NULL WHERE `id` = :id");
            if ($stmt !== false) {
                $stmt->execute([':id' => $mailboxId]);
            }
            return;
        }

        $stmt = $this->pdo->prepare("UPDATE {$quotedTbl} SET `cached_folders` = :folders WHERE `id` = :id");
        if ($stmt !== false) {
            $stmt->execute([':folders' => $json, ':id' => $mailboxId]);
        }
    }

    public function updateSpecialFoldersMapping(int $mailboxId, array $mapping): void
    {
        $tbl = $this->resolveMailboxesTable();
        if ($tbl === null) {
            return;
        }
        $quotedTbl = SqlIdentifierValidator::quote($tbl);
        $sql = "UPDATE {$quotedTbl} SET "
            . '`folder_inbox` = :inbox, `folder_sent` = :sent, `folder_drafts` = :drafts, '
            . '`folder_trash` = :trash, `folder_spam` = :spam, `folder_archive` = :archive '
            . 'WHERE `id` = :id';

        $resolveNullable = static fn(?string $val): ?string => ($val !== null && $val !== '') ? $val : null;
        $stmt = $this->pdo->prepare($sql);
        if ($stmt !== false) {
            $stmt->execute([
                ':inbox'   => (string) ($mapping['inbox'] ?? 'INBOX'),
                ':sent'    => $resolveNullable($mapping['sent'] ?? null),
                ':drafts'  => $resolveNullable($mapping['drafts'] ?? null),
                ':trash'   => $resolveNullable($mapping['trash'] ?? null),
                ':spam'    => $resolveNullable($mapping['spam'] ?? null),
                ':archive' => $resolveNullable($mapping['archive'] ?? null),
                ':id'      => $mailboxId,
            ]);
        }
    }

    public function updateFolderOrderJson(int $mailboxId, string $orderJson): void
    {
        $tbl = $this->resolveMailboxesTable();
        if ($tbl === null) {
            return;
        }
        $quotedTbl = SqlIdentifierValidator::quote($tbl);
        $stmt = $this->pdo->prepare("UPDATE {$quotedTbl} SET `folder_order` = :order WHERE `id` = :id");
        if ($stmt !== false) {
            $stmt->execute([':order' => $orderJson, ':id' => $mailboxId]);
        }
    }

    private function resolveMailboxesTable(): ?string
    {
        $prefix = (new TierPrefixResolver())->resolvePrefix($this->tierPrefix);
        $tbl = $prefix . 'mod_user_mailboxes_records';
        $cacheKey = spl_object_id($this->pdo) . ':' . $tbl;
        if (BoundedLruMap::has(self::$verifiedTables, $cacheKey)) {
            return BoundedLruMap::get(self::$verifiedTables, $cacheKey) === true ? $tbl : null;
        }

        $exists = false;
        try {
            $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            if (in_array($driver, ['mysql', 'sqlite'], true)) {
                $exists = SqlTableSchemaHelper::tableExists($this->pdo, $tbl);
            } else {
                $quotedTbl = SqlIdentifierValidator::quote($tbl);
                $exists = $this->pdo->query("SELECT 1 FROM {$quotedTbl} LIMIT 1") !== false;
            }
        } catch (Exception $e) {
            error_log('[SqlWebmailFolderCacheRepository] probeMailboxesTable notice: ' . $e->getMessage());
        }

        BoundedLruMap::put(self::$verifiedTables, $cacheKey, $exists, self::MAX_VERIFIED_TABLES, self::class);

        return $exists ? $tbl : null;
    }
}
