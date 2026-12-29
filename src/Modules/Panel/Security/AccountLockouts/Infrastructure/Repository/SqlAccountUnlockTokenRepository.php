<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Security\AccountLockouts\Domain\Model\AccountUnlockToken;
use App\Modules\Panel\Security\AccountLockouts\Domain\Repository\AccountUnlockTokenRepositoryInterface;
use DateTimeImmutable;
use Exception;
use PDO;

/**
 * SQL Implementation of AccountUnlockTokenRepositoryInterface.
 */
final readonly class SqlAccountUnlockTokenRepository implements AccountUnlockTokenRepositoryInterface
{
    private const string MICROSECOND_FORMAT = 'Y-m-d H:i:s.u';
    private const string SELECT_COLUMNS =
        'id, subject_type, subject_id, lockout_id, token_hash, created_at, expires_at, consumed_at';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public function save(AccountUnlockToken $token): int
    {
        if ($token->getId() === null) {
            return $this->insertToken($token);
        }

        $this->updateToken($token);
        return (int) $token->getId();
    }

    public function findByTokenHash(string $tokenHash): ?AccountUnlockToken
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_unlock_tokens');
        $now = (new DateTimeImmutable())->format(self::MICROSECOND_FORMAT);
        $sql = 'SELECT ' . self::SELECT_COLUMNS . " FROM {$table} " .
               'WHERE token_hash = :hash AND consumed_at IS NULL AND expires_at > :now ' .
               'LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':hash' => $tokenHash, ':now' => $now]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !hash_equals((string) ($row['token_hash'] ?? ''), $tokenHash)) {
            return null;
        }

        return $this->mapRowToToken($row);
    }

    public function consumeTokenByHash(string $tokenHash, DateTimeImmutable $now): ?AccountUnlockToken
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_unlock_tokens');
        $nowStr = $now->format(self::MICROSECOND_FORMAT);
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $select = $this->pdo->prepare(
                'SELECT ' . self::SELECT_COLUMNS . " FROM {$table} "
                . 'WHERE token_hash = :hash AND consumed_at IS NULL AND expires_at > :now LIMIT 1'
            );
            $select->execute([':hash' => $tokenHash, ':now' => $nowStr]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || !hash_equals((string) ($row['token_hash'] ?? ''), $tokenHash)) {
                if ($ownTx) {
                    $this->pdo->rollBack();
                }

                return null;
            }

            $upd = $this->pdo->prepare(
                "UPDATE {$table} SET consumed_at = :now "
                . 'WHERE id = :id AND token_hash = :hash AND consumed_at IS NULL AND expires_at > :now2'
            );
            $upd->execute([
                ':now'  => $nowStr,
                ':id'   => (int) $row['id'],
                ':hash' => $tokenHash,
                ':now2' => $nowStr,
            ]);
            if ($upd->rowCount() !== 1) {
                if ($ownTx) {
                    $this->pdo->rollBack();
                }

                return null;
            }
            if ($ownTx) {
                $this->pdo->commit();
            }

            $row['consumed_at'] = $nowStr;

            return $this->mapRowToToken($row);
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function invalidateTokensForLockout(int $lockoutId): void
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_unlock_tokens');
        $now = (new DateTimeImmutable())->format(self::MICROSECOND_FORMAT);
        $sql = "UPDATE {$table} SET consumed_at = :now " .
               'WHERE lockout_id = :lid AND consumed_at IS NULL';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':lid' => $lockoutId, ':now' => $now]);
    }

    private function insertToken(AccountUnlockToken $token): int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_unlock_tokens');
        $sql = "INSERT INTO {$table} " .
               '(subject_type, subject_id, lockout_id, token_hash, created_at, expires_at, consumed_at) ' .
               'VALUES (:stype, :sid, :lid, :hash, :cat, :eat, :conat)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':stype' => $token->getSubjectType(),
            ':sid'   => $token->getSubjectId(),
            ':lid'   => $token->getLockoutId(),
            ':hash'  => $token->getTokenHash(),
            ':cat'   => $token->getCreatedAt()->format(self::MICROSECOND_FORMAT),
            ':eat'   => $token->getExpiresAt()->format(self::MICROSECOND_FORMAT),
            ':conat' => $token->getConsumedAt()?->format(self::MICROSECOND_FORMAT),
        ]);

        $newId = (int) $this->pdo->lastInsertId();
        $token->setId($newId);

        return $newId;
    }

    private function updateToken(AccountUnlockToken $token): void
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'sys_account_unlock_tokens');
        $sql = "UPDATE {$table} SET consumed_at = :conat WHERE id = :id";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':conat' => $token->getConsumedAt()?->format(self::MICROSECOND_FORMAT),
            ':id'    => $token->getId(),
        ]);
    }

    /**
     * Maps database row to AccountUnlockToken domain entity.
     *
     * @param array<string, mixed> $row
     */
    private function mapRowToToken(array $row): AccountUnlockToken
    {
        return new AccountUnlockToken(
            id:          (int) $row['id'],
            subjectType: (string) $row['subject_type'],
            subjectId:   (int) $row['subject_id'],
            lockoutId:   (int) $row['lockout_id'],
            tokenHash:   (string) $row['token_hash'],
            createdAt:   new DateTimeImmutable((string) $row['created_at']),
            expiresAt:   new DateTimeImmutable((string) $row['expires_at']),
            consumedAt:  $row['consumed_at'] !== null ? new DateTimeImmutable((string) $row['consumed_at']) : null
        );
    }
}
