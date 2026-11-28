<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Infrastructure;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Compiler\AccessRuleCompiler;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Security\Sso\Domain\Repository\FederatedIdentityRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;
use UnexpectedValueException;

/**
 * Multi-tier SQL repository for federated identity links and Just-In-Time (JIT) user provisioning.
 */
final readonly class SqlFederatedIdentityRepository implements FederatedIdentityRepositoryInterface
{
    private const string UTC_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private AppTier $tier;
    private string $linksTable;
    private string $usersTable;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolvedPrefix);
        if ($tier === null) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s" for SqlFederatedIdentityRepository.', $resolvedPrefix)
            );
        }
        $this->tier = $tier;
        $this->linksTable = SqlIdentifierValidator::quote($this->tier->prefix() . 'mod_user_federated_identities');
        $this->usersTable = SqlIdentifierValidator::quote($this->tier->usersTable());
    }

    /** {@inheritdoc} */
    public function findActiveLink(int $providerId, string $subjectIdentifier): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `user_id`, `provider_id`, `subject_identifier`, `session_index` '
            . "FROM {$this->linksTable} "
            . 'WHERE `provider_id` = :pid AND `subject_identifier` = :sub AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':pid' => $providerId, ':sub' => trim($subjectIdentifier)]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'id'                 => (int) $row['id'],
            'user_id'            => (int) $row['user_id'],
            'provider_id'        => (int) $row['provider_id'],
            'subject_identifier' => (string) $row['subject_identifier'],
            'session_index'      => isset($row['session_index']) ? (string) $row['session_index'] : null,
        ];
    }

    /** {@inheritdoc} */
    public function findLinkSpecialAccess(int $providerId, string $subjectIdentifier): ?int
    {
        $existing = $this->findAnyLink($providerId, $subjectIdentifier, false);

        return $existing !== null ? $existing['special_access'] : null;
    }

    /** {@inheritdoc} */
    public function upsertLink(
        int $userId,
        int $providerId,
        string $subjectIdentifier,
        ?string $externalEmail,
        ?string $sessionIndex,
        array $amr = []
    ): void {
        $cleanSub = trim($subjectIdentifier);
        $nowStr = gmdate(self::UTC_DATETIME_FORMAT);
        $amrJson = $amr !== [] ? (string) json_encode(array_values($amr)) : null;
        $startedTx = !$this->pdo->inTransaction() && $this->pdo->beginTransaction();

        try {
            $existing = $this->findAnyLink($providerId, $cleanSub, true);
            if ($existing !== null) {
                $this->updateVerifiedExistingLink($existing, $userId, $externalEmail, $sessionIndex, $amrJson, $nowStr);
            } else {
                $this->insertLinkOrResolveRace(
                    $userId,
                    $providerId,
                    $cleanSub,
                    $externalEmail,
                    $sessionIndex,
                    $amrJson,
                    $nowStr
                );
            }
            if ($startedTx) {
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
    public function findUserIdsForLogout(
        int $providerId,
        ?string $subjectIdentifier = null,
        ?string $sessionIndex = null
    ): array {
        $conditions = ['`provider_id` = :pid', '`special_access` = 1'];
        $params = [':pid' => $providerId];

        if ($subjectIdentifier !== null && trim($subjectIdentifier) !== '') {
            $conditions[] = '`subject_identifier` = :sub';
            $params[':sub'] = trim($subjectIdentifier);
        }
        if ($sessionIndex !== null && trim($sessionIndex) !== '') {
            $conditions[] = '`session_index` = :sidx';
            $params[':sidx'] = trim($sessionIndex);
        }

        if (count($conditions) === 2) {
            return [];
        }

        $sql = "SELECT DISTINCT `user_id` FROM {$this->linksTable} WHERE " . implode(' AND ', $conditions);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var list<int|string> $ids */
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_map('intval', $ids));
    }

    /** {@inheritdoc} */
    public function createJitUserAccount(
        string $username,
        string $email,
        ?string $firstName,
        ?string $lastName,
        array $cbacAssignments = [],
        string $authMode = 'sso_only'
    ): int {
        $nowStr = gmdate(self::UTC_DATETIME_FORMAT);
        $unusableHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        $uniqueUsername = $this->ensureUniqueUsername($username);
        $cleanEmail = strtolower(trim($email));

        $sql = "INSERT INTO {$this->usersTable} "
            . '(`username`, `email`, `password_hash`, `first_name`, `last_name`, `status`, `special_access`, '
            . '`profile_id`, `access_id`, `structure_id`, `is_superuser`, `is_mfa_enabled`, `auth_mode`, '
            . '`created_at`, `updated_at`, `created_by`, `owner`) '
            . 'VALUES (:uname, :email, :phash, :fname, :lname, \'active\', 1, :prof, :acc, :str, 0, 0, :amode, '
            . ':cat, :uat, 1, 1)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':uname' => $uniqueUsername,
            ':email' => $cleanEmail,
            ':phash' => $unusableHash,
            ':fname' => $firstName,
            ':lname' => $lastName,
            ':prof'  => $cbacAssignments['profile_id'] ?? null,
            ':acc'   => $cbacAssignments['access_id'] ?? null,
            ':str'   => $cbacAssignments['structure_id'] ?? null,
            ':amode' => $authMode,
            ':cat'   => $nowStr,
            ':uat'   => $nowStr,
        ]);

        SqlUserRepository::clearCache();

        return (int) $this->pdo->lastInsertId();
    }

    /** {@inheritdoc} */
    public function syncUserCbacAssignments(
        int $userId,
        ?int $profileId,
        ?int $accessId,
        ?int $structureId
    ): void {
        $sets = [];
        $params = [':uid' => $userId, ':uat' => gmdate(self::UTC_DATETIME_FORMAT)];

        if ($profileId !== null && $profileId > 0) {
            $sets[] = '`profile_id` = :prof';
            $params[':prof'] = $profileId;
        }
        if ($accessId !== null && $accessId > 0) {
            $sets[] = '`access_id` = :acc';
            $params[':acc'] = $accessId;
        }
        if ($structureId !== null && $structureId > 0) {
            $sets[] = '`structure_id` = :str';
            $params[':str'] = $structureId;
        }

        if ($sets === []) {
            return;
        }

        $sets[] = '`updated_at` = :uat';
        $sql = "UPDATE {$this->usersTable} SET " . implode(', ', $sets) . ' WHERE `id` = :uid';
        $this->pdo->prepare($sql)->execute($params);
        SqlUserRepository::clearCache();

        if (($accessId !== null && $accessId > 0) || ($structureId !== null && $structureId > 0)) {
            $this->recompileUserOwnersIfSchemaPresent($userId);
        }
    }

    /**
     * @param array{id: int, user_id: int, special_access: int} $existing
     */
    private function updateVerifiedExistingLink(
        array $existing,
        int $userId,
        ?string $externalEmail,
        ?string $sessionIndex,
        ?string $amrJson,
        string $nowStr
    ): void {
        if ($existing['special_access'] !== 1) {
            throw new UnexpectedValueException(
                'Federated identity link has been administratively disabled or blocked.'
            );
        }
        if ($existing['user_id'] !== $userId) {
            throw new UnexpectedValueException(
                'Federated identity link is already bound to a different user account.'
            );
        }

        $upd = $this->pdo->prepare(
            "UPDATE {$this->linksTable} SET `external_email` = :email, "
            . '`session_index` = :sidx, `last_amr_json` = :amr, `last_login_at` = :llog, '
            . '`updated_at` = :uat WHERE `id` = :id AND `user_id` = :uid AND `special_access` = 1'
        );
        $upd->execute([
            ':email' => $externalEmail,
            ':sidx'  => $sessionIndex,
            ':amr'   => $amrJson,
            ':llog'  => $nowStr,
            ':uat'   => $nowStr,
            ':id'    => $existing['id'],
            ':uid'   => $userId,
        ]);
    }

    private function insertLinkOrResolveRace(
        int $userId,
        int $providerId,
        string $cleanSub,
        ?string $externalEmail,
        ?string $sessionIndex,
        ?string $amrJson,
        string $nowStr
    ): void {
        $ins = $this->pdo->prepare(
            "INSERT INTO {$this->linksTable} "
            . '(`user_id`, `provider_id`, `subject_identifier`, `external_email`, `session_index`, '
            . '`last_amr_json`, `last_login_at`, `special_access`, `created_at`, `updated_at`) '
            . 'VALUES (:uid, :pid, :sub, :email, :sidx, :amr, :llog, 1, :cat, :uat)'
        );
        try {
            $ins->execute([
                ':uid'   => $userId,
                ':pid'   => $providerId,
                ':sub'   => $cleanSub,
                ':email' => $externalEmail,
                ':sidx'  => $sessionIndex,
                ':amr'   => $amrJson,
                ':llog'  => $nowStr,
                ':cat'   => $nowStr,
                ':uat'   => $nowStr,
            ]);
        } catch (PDOException $e) {
            if (!$this->isUniqueConstraintViolation($e)) {
                throw $e;
            }
            $raced = $this->findAnyLink($providerId, $cleanSub, true);
            if ($raced === null) {
                throw $e;
            }
            $this->updateVerifiedExistingLink($raced, $userId, $externalEmail, $sessionIndex, $amrJson, $nowStr);
        }
    }

    private function recompileUserOwnersIfSchemaPresent(int $userId): void
    {
        try {
            (new AccessRuleCompiler($this->pdo, $this->tier->prefix()))->recompileUser($userId);
        } catch (PDOException $e) {
            if (!$this->isMissingAccessSchemaInSqlite($e)) {
                throw $e;
            }
        }
    }

    private function isMissingAccessSchemaInSqlite(PDOException $e): bool
    {
        $msg = strtolower($e->getMessage());
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            && ($e->getCode() === '42S02' || str_contains($msg, 'no such table'));
    }

    private function isUniqueConstraintViolation(PDOException $e): bool
    {
        $msg = strtolower($e->getMessage());
        return $e->getCode() === '23000'
            || str_contains($msg, 'unique')
            || str_contains($msg, 'duplicate');
    }

    /**
     * @return array{id: int, user_id: int, special_access: int}|null
     */
    private function findAnyLink(int $providerId, string $subjectIdentifier, bool $lockForUpdate): ?array
    {
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $forUpdate = ($lockForUpdate && !$isSqlite) ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `user_id`, `special_access` FROM {$this->linksTable} "
            . "WHERE `provider_id` = :pid AND `subject_identifier` = :sub LIMIT 1{$forUpdate}"
        );
        $stmt->execute([':pid' => $providerId, ':sub' => trim($subjectIdentifier)]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'id'             => (int) $row['id'],
            'user_id'        => (int) $row['user_id'],
            'special_access' => (int) ($row['special_access'] ?? 1),
        ];
    }

    private function ensureUniqueUsername(string $candidate): string
    {
        $base = preg_replace('/[^\w.\-]/', '', trim($candidate)) ?: 'sso_user';
        $base = substr($base, 0, 48);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$this->usersTable} WHERE `username` = :uname LIMIT 1");
        $stmt->execute([':uname' => $base]);
        if ($stmt->fetchColumn() === false) {
            return $base;
        }

        return $base . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
    }
}
