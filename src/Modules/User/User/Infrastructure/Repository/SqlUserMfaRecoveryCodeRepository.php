<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\User\Domain\Repository\UserMfaRecoveryCodeRepositoryInterface;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Tier-isolated SQL repository for MFA emergency recovery codes.
 *
 * @package App\Modules\User\Infrastructure\Repository
 */
final readonly class SqlUserMfaRecoveryCodeRepository implements UserMfaRecoveryCodeRepositoryInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s.u';

    private string $quotedTableCodes;

    public function __construct(
        private PDO $pdo,
        ?string $tableCodes = null
    ) {
        $resolvedCodes = $tableCodes ?? AppTier::crm()->moduleSubTable('user_mfa_recovery_codes');
        $prefix = TierRegistry::extractTablePrefix($resolvedCodes);
        if ($prefix === null || AppTier::tryFromPrefix($prefix) === null) {
            throw new InvalidArgumentException(sprintf('Invalid MFA recovery table prefix in "%s".', $resolvedCodes));
        }
        $safeTable = SqlIdentifierValidator::assertIdentifier($resolvedCodes);
        $this->quotedTableCodes = SqlIdentifierValidator::quote($safeTable);
    }

    /** {@inheritdoc} */
    public function hasUnusedCodes(int $userId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->quotedTableCodes} WHERE `user_id` = :uid AND `used_at` IS NULL"
        );
        $stmt->execute([':uid' => $userId]);

        return ((int) $stmt->fetchColumn()) > 0;
    }

    /** {@inheritdoc} */
    public function storeCodeHashes(int $userId, array $codeHashes): void
    {
        $insert = $this->pdo->prepare(
            "INSERT INTO {$this->quotedTableCodes} (`user_id`, `code_hash`) VALUES (:uid, :chash)"
        );
        foreach ($codeHashes as $hash) {
            $insert->execute([':uid' => $userId, ':chash' => $hash]);
        }
    }

    /** {@inheritdoc} */
    public function replaceCodeHashes(int $userId, array $codeHashes): void
    {
        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $del = $this->pdo->prepare("DELETE FROM {$this->quotedTableCodes} WHERE `user_id` = :uid");
            $del->execute([':uid' => $userId]);
            $this->storeCodeHashes($userId, $codeHashes);
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[SqlUserMfaRecoveryCodeRepository] replaceCodeHashes failed: ' . $e->getMessage());
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function consumeCodeHash(int $userId, string $codeHash): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$this->quotedTableCodes} "
            . 'WHERE `user_id` = :uid AND `code_hash` = :hash AND `used_at` IS NULL LIMIT 1'
        );
        $stmt->execute([':uid' => $userId, ':hash' => $codeHash]);
        $recordId = $stmt->fetchColumn();

        if ($recordId === false) {
            return false;
        }

        $upd = $this->pdo->prepare(
            "UPDATE {$this->quotedTableCodes} SET `used_at` = :used_at WHERE `id` = :id AND `used_at` IS NULL"
        );
        $upd->execute([
            ':used_at' => (new DateTimeImmutable())->format(self::DATETIME_FORMAT),
            ':id'      => $recordId,
        ]);

        return $upd->rowCount() > 0;
    }
}
