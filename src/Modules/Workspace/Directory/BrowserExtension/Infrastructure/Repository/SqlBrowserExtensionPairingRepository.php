<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Exception\BrowserExtensionException;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Model\BrowserExtensionPairing;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Repository\BrowserExtensionPairingRepositoryInterface;
use PDO;

/**
 * MariaDB repository for `c_mod_browser_extension_pairings` enforcing AEAD AAD key encryption,
 * atomic `SELECT ... FOR UPDATE` device quota enforcement, and strict BOLA `user_id` isolation.
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Infrastructure\Repository
 */
final readonly class SqlBrowserExtensionPairingRepository implements BrowserExtensionPairingRepositoryInterface
{
    private const string TABLE_SUFFIX = 'mod_browser_extension_pairings';
    private const string SELECT_COLUMNS = '`id`, `user_id`, `pairing_id`, `device_label`, `key_hint`, '
        . '`encrypted_hmac_key`, `last_handshake_at`, `imported_contacts_count`, `special_access`, `created_at`';

    private AesGcmEncryptionService $encryption;
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo,
        ?AesGcmEncryptionService $encryption = null,
        string $tablePrefix = AppTier::PREFIX_WORKSPACE,
    ) {
        $this->encryption = $encryption ?? AesGcmEncryptionService::fromEnvironment();
        $this->tablePrefix = $tablePrefix !== '' ? $tablePrefix : AppTier::PREFIX_WORKSPACE;
    }

    /** {@inheritdoc} */
    public function listActiveByUser(int $userId): array
    {
        $table = $this->resolveQuotedTable();
        if ($userId <= 0 || $table === null || $this->pdo === null) {
            return [];
        }

        $sql = 'SELECT ' . self::SELECT_COLUMNS . " FROM {$table}"
            . ' WHERE `user_id` = :userId AND `special_access` = :active ORDER BY `id` DESC LIMIT 20';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':userId' => $userId, ':active' => SpecialAccess::AVAILABLE]);

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = $this->hydrateRow($row);
        }

        return $items;
    }

    /** {@inheritdoc} */
    public function findActiveByUserAndPairingId(int $userId, string $pairingId): ?BrowserExtensionPairing
    {
        $table = $this->resolveQuotedTable();
        $cleanId = trim($pairingId);
        if ($userId <= 0 || $cleanId === '' || $table === null || $this->pdo === null) {
            return null;
        }

        $sql = 'SELECT ' . self::SELECT_COLUMNS . " FROM {$table}"
            . ' WHERE `user_id` = :userId AND `pairing_id` = :pairingId AND `special_access` = :active LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':userId'    => $userId,
            ':pairingId' => $cleanId,
            ':active'    => SpecialAccess::AVAILABLE,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrateRow($row) : null;
    }

    /** {@inheritdoc} */
    public function createPairing(
        int $userId,
        string $pairingId,
        string $deviceLabel,
        string $keyHint,
        string $derivedHmacKeyHex,
    ): BrowserExtensionPairing {
        $table = $this->resolveQuotedTable();
        if ($userId <= 0 || $table === null || $this->pdo === null) {
            throw new BrowserExtensionException('Browser extension pairing storage is unavailable.');
        }

        $aad = BrowserExtensionPairing::formatAad($userId, $pairingId);
        $ciphertext = $this->encryption->encrypt($derivedHmacKeyHex, $aad);
        $startedTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();

        try {
            $countSql = "SELECT COUNT(`id`) FROM {$table}"
                . ' WHERE `user_id` = :userId AND `special_access` = :active FOR UPDATE';
            $countStmt = $this->pdo->prepare($countSql);
            $countStmt->execute([':userId' => $userId, ':active' => SpecialAccess::AVAILABLE]);
            if ((int) $countStmt->fetchColumn() >= self::MAX_PAIRINGS_PER_USER) {
                throw BrowserExtensionException::quotaExceeded(self::MAX_PAIRINGS_PER_USER);
            }

            $insSql = "INSERT INTO {$table} (`user_id`, `pairing_id`, `device_label`, `key_hint`, "
                . '`encrypted_hmac_key`, `special_access`, `created_by`, `owner`)'
                . ' VALUES (:userId, :pairingId, :label, :hint, :encKey, :active, :createdBy, :owner)';
            $insStmt = $this->pdo->prepare($insSql);
            $insStmt->execute([
                ':userId'    => $userId,
                ':pairingId' => $pairingId,
                ':label'     => $deviceLabel,
                ':hint'      => $keyHint,
                ':encKey'    => $ciphertext,
                ':active'    => SpecialAccess::AVAILABLE,
                ':createdBy' => $userId,
                ':owner'     => $userId,
            ]);
            $id = (int) $this->pdo->lastInsertId();
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (\Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }

        return new BrowserExtensionPairing(
            id: $id,
            userId: $userId,
            pairingId: $pairingId,
            deviceLabel: $deviceLabel,
            keyHint: $keyHint,
            encryptedHmacKey: $ciphertext,
            lastHandshakeAt: null,
            importedContactsCount: 0,
            specialAccess: SpecialAccess::AVAILABLE,
        );
    }

    /** {@inheritdoc} */
    public function decryptHmacKeyHex(BrowserExtensionPairing $pairing): string
    {
        return $this->encryption->decrypt($pairing->encryptedHmacKey, $pairing->buildEncryptionAad());
    }

    /** {@inheritdoc} */
    public function recordActivity(int $userId, string $pairingId, int $importedCount = 0): void
    {
        $table = $this->resolveQuotedTable();
        if ($userId <= 0 || $pairingId === '' || $table === null || $this->pdo === null) {
            return;
        }

        $delta = max(0, $importedCount);
        $sql = "UPDATE {$table} SET `last_handshake_at` = CURRENT_TIMESTAMP(6),"
            . ' `imported_contacts_count` = `imported_contacts_count` + :delta'
            . ' WHERE `user_id` = :userId AND `pairing_id` = :pairingId AND `special_access` = :active';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':delta'     => $delta,
            ':userId'    => $userId,
            ':pairingId' => $pairingId,
            ':active'    => SpecialAccess::AVAILABLE,
        ]);
    }

    /** {@inheritdoc} */
    public function revokeByIdAndUser(int $id, int $userId): bool
    {
        $table = $this->resolveQuotedTable();
        if ($id <= 0 || $userId <= 0 || $table === null || $this->pdo === null) {
            return false;
        }

        $sql = "UPDATE {$table} SET `special_access` = :deleted"
            . ' WHERE `id` = :id AND `user_id` = :userId AND `special_access` = :active';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':deleted' => SpecialAccess::DELETED,
            ':id'      => $id,
            ':userId'  => $userId,
            ':active'  => SpecialAccess::AVAILABLE,
        ]);

        return $stmt->rowCount() > 0;
    }

    private function resolveQuotedTable(): ?string
    {
        if ($this->pdo === null) {
            return null;
        }
        $rawTable = $this->tablePrefix . self::TABLE_SUFFIX;
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable) === []) {
            return null;
        }

        return SqlIdentifierValidator::quote($rawTable);
    }

    /** @param array<string, mixed> $row */
    private function hydrateRow(array $row): BrowserExtensionPairing
    {
        return new BrowserExtensionPairing(
            id: (int) ($row['id'] ?? 0),
            userId: (int) ($row['user_id'] ?? 0),
            pairingId: (string) ($row['pairing_id'] ?? ''),
            deviceLabel: (string) ($row['device_label'] ?? ''),
            keyHint: (string) ($row['key_hint'] ?? ''),
            encryptedHmacKey: (string) ($row['encrypted_hmac_key'] ?? ''),
            lastHandshakeAt: isset($row['last_handshake_at']) ? (string) $row['last_handshake_at'] : null,
            importedContactsCount: (int) ($row['imported_contacts_count'] ?? 0),
            specialAccess: (int) ($row['special_access'] ?? SpecialAccess::AVAILABLE),
            createdAt: isset($row['created_at']) ? (string) $row['created_at'] : null,
        );
    }
}
