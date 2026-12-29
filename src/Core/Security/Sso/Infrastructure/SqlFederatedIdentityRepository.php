<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Infrastructure;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\{
    Application\Service\DefaultUserRoleAssignmentResolver, Infrastructure\Compiler\AccessRuleCompiler
};
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\{
    Password\PasswordTimingEqualizer, Sso\Domain\Repository\FederatedIdentityRepositoryInterface
};
use App\Core\Session\Infrastructure\Handler\SessionLifecycleArchiver;
use App\Core\Tier\{Application\Service\TierPrefixResolver, Domain\Model\AppTier};
use App\Modules\Workspace\Start\Users\Domain\Model\User;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserColumnCapabilityInspector;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\UserEntityHydrator;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;
use UnexpectedValueException;

/** Multi-tier SQL repository for federated identity links and Just-In-Time (JIT) user provisioning. */
final readonly class SqlFederatedIdentityRepository implements FederatedIdentityRepositoryInterface
{
    private const string UTC_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private AppTier $tier;
    private string $linksTable;
    private string $usersTable;

    public function __construct(private PDO $pdo, ?string $tablePrefix = null)
    {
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
        if ($row === false) { return null; }

        return [
            'id' => (int) $row['id'], 'user_id' => (int) $row['user_id'],
            'provider_id' => (int) $row['provider_id'], 'subject_identifier' => (string) $row['subject_identifier'],
            'session_index' => isset($row['session_index']) ? (string) $row['session_index'] : null,
        ];
    }

    /** {@inheritdoc} */
    public function findLinkSpecialAccess(int $providerId, string $subjectIdentifier): ?int
    {
        return $this->findAnyLink($providerId, $subjectIdentifier, false)['special_access'] ?? null;
    }

    /** {@inheritdoc} */
    public function upsertLink(
        int $userId, int $providerId, string $subjectIdentifier,
        ?string $externalEmail, ?string $sessionIndex, array $amr = []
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
                    $userId, $providerId, $cleanSub, $externalEmail, $sessionIndex, $amrJson, $nowStr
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
        int $providerId, ?string $subjectIdentifier = null, ?string $sessionIndex = null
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
        if (count($conditions) === 2) { return []; }
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT `user_id` FROM {$this->linksTable} WHERE " . implode(' AND ', $conditions)
        );
        $stmt->execute($params);
        /** @var list<int|string> $ids */
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_map('intval', $ids));
    }

    /** {@inheritdoc} */
    public function createJitUserAccount(
        string $username, string $email, ?string $firstName, ?string $lastName,
        array $cbacAssignments = [], string $authMode = 'sso_only'
    ): int {
        $nowStr = gmdate(self::UTC_DATETIME_FORMAT);
        $unusableHash = PasswordTimingEqualizer::hashRandomUnusable();
        $uniqueUsername = $this->ensureUniqueUsername($username);
        $cleanEmail = strtolower(trim($email));
        $defaults = DefaultUserRoleAssignmentResolver::resolve($this->pdo, $this->tier);
        $hasVerCol = SqlTableSchemaHelper::hasColumn($this->pdo, $this->tier->usersTable(), 'email_verified_at');
        $verColSql = $hasVerCol ? ', `email_verified_at`' : '';
        $verValSql = $hasVerCol ? ', :evat' : '';

        $sql = "INSERT INTO {$this->usersTable} "
            . '(`username`, `email`, `password_hash`, `first_name`, `last_name`, `status`, `special_access`, '
            . '`profile_id`, `access_id`, `structure_id`, `is_superuser`, `is_mfa_enabled`, `auth_mode`, '
            . "`created_at`, `updated_at`, `created_by`, `owner`{$verColSql}) "
            . 'VALUES (:uname, :email, :phash, :fname, :lname, \'active\', 1, :prof, :acc, :str, 0, 0, :amode, '
            . ":cat, :uat, 1, 1{$verValSql})";

        $params = [
            ':uname' => $uniqueUsername, ':email' => $cleanEmail, ':phash' => $unusableHash,
            ':fname' => $firstName, ':lname' => $lastName,
            ':prof'  => $cbacAssignments['profile_id'] ?? $defaults['profile_id'],
            ':acc'   => $cbacAssignments['access_id'] ?? $defaults['access_id'],
            ':str'   => $cbacAssignments['structure_id'] ?? $defaults['structure_id'],
            ':amode' => $authMode, ':cat' => $nowStr, ':uat' => $nowStr,
        ];
        if ($hasVerCol) {
            $params[':evat'] = $nowStr;
        }
        $this->pdo->prepare($sql)->execute($params);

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
        array $existing, int $userId, ?string $externalEmail, ?string $sessionIndex, ?string $amrJson, string $nowStr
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
            ':email' => $externalEmail, ':sidx' => $sessionIndex, ':amr' => $amrJson,
            ':llog' => $nowStr, ':uat' => $nowStr, ':id' => $existing['id'], ':uid' => $userId,
        ]);
    }

    private function insertLinkOrResolveRace(
        int $userId, int $providerId, string $cleanSub,
        ?string $externalEmail, ?string $sessionIndex, ?string $amrJson, string $nowStr
    ): void {
        $ins = $this->pdo->prepare(
            "INSERT INTO {$this->linksTable} "
            . '(`user_id`, `provider_id`, `subject_identifier`, `external_email`, `session_index`, '
            . '`last_amr_json`, `last_login_at`, `special_access`, `created_at`, `updated_at`) '
            . 'VALUES (:uid, :pid, :sub, :email, :sidx, :amr, :llog, 1, :cat, :uat)'
        );
        try {
            $ins->execute([
                ':uid' => $userId, ':pid' => $providerId, ':sub' => $cleanSub, ':email' => $externalEmail,
                ':sidx' => $sessionIndex, ':amr' => $amrJson, ':llog' => $nowStr, ':cat' => $nowStr, ':uat' => $nowStr,
            ]);
            $this->neutralizeUnverifiedLocalPreRegistration($userId);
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

    public function findVirtualUserByEmail(string $email): ?User
    {
        $rawTable = $this->tier->usersTable();
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'status')) {
            return null;
        }
        $authCol = SqlUserColumnCapabilityInspector::projectAuthModeColumn($this->pdo, $rawTable);
        $aiCol = SqlUserColumnCapabilityInspector::projectAiAgentColumn($this->pdo, $rawTable);
        $locCol = SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'locale') ? '`locale`' : "'en' AS `locale`";
        $profCol = SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'profile_id')
            ? '`profile_id`' : 'NULL AS `profile_id`';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `username`, `email`, `password_hash`, {$locCol}, `status`, `special_access`, "
            . "{$profCol}, {$authCol}, {$aiCol} FROM {$this->usersTable} "
            . "WHERE `email` = :email AND `status` IN ('virtual', 'unverified_guest') AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':email' => strtolower(trim($email))]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? (new UserEntityHydrator())->mapRowToUser($row) : null;
    }

    public function promoteVirtualUserToActive(int $userId): void
    {
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $this->tier->usersTable(), 'status')) {
            return;
        }
        $nowStr = gmdate(self::UTC_DATETIME_FORMAT);
        $hasVerCol = SqlTableSchemaHelper::hasColumn($this->pdo, $this->tier->usersTable(), 'email_verified_at');
        $verSql = $hasVerCol ? ', `email_verified_at` = COALESCE(`email_verified_at`, :evat)' : '';
        $params = [':uat' => $nowStr, ':uid' => $userId] + ($hasVerCol ? [':evat' => $nowStr] : []);
        $this->pdo->prepare(
            "UPDATE {$this->usersTable} SET `status` = 'active', `updated_at` = :uat{$verSql} "
            . "WHERE `id` = :uid AND `status` IN ('virtual', 'unverified_guest') AND `special_access` = 1"
        )->execute($params);
        SqlUserRepository::clearCache();
    }

    private function neutralizeUnverifiedLocalPreRegistration(int $userId): void
    {
        $verTable = $this->tier->prefix() . 'mod_user_email_verifications';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $verTable) === []) {
            return;
        }
        $qVer = SqlIdentifierValidator::quote($verTable);
        $del = $this->pdo->prepare("DELETE FROM {$qVer} WHERE `user_id` = :uid");
        $del->execute([':uid' => $userId]);
        if ($del->rowCount() <= 0) {
            return;
        }
        $uCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tier->usersTable());
        $authSql = isset($uCols['auth_mode']) ? ", `auth_mode` = 'sso_only'" : '';
        $verSql = isset($uCols['email_verified_at'])
            ? ', `email_verified_at` = COALESCE(`email_verified_at`, :evat)'
            : '';
        $params = [
            ':ph' => PasswordTimingEqualizer::hashRandomUnusable(), ':uid' => $userId,
        ] + (isset($uCols['email_verified_at']) ? [':evat' => gmdate(self::UTC_DATETIME_FORMAT)] : []);
        $this->pdo->prepare("UPDATE {$this->usersTable} SET `password_hash` = :ph{$authSql}{$verSql} WHERE `id` = :uid")
            ->execute($params);
        $sessTable = $this->tier->sessionsTable();
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $sessTable) !== []) {
            SessionLifecycleArchiver::archiveUserSessions($this->pdo, $sessTable, $userId, 'sso_prehijack_revoked');
        }
        SqlUserRepository::clearCache();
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
        return $e->getCode() === '23000' || str_contains($msg, 'unique') || str_contains($msg, 'duplicate');
    }

    /** @return array{id: int, user_id: int, special_access: int}|null */
    private function findAnyLink(int $providerId, string $subjectIdentifier, bool $lockForUpdate): ?array
    {
        $forUpdate = ($lockForUpdate && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite')
            ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `user_id`, `special_access` FROM {$this->linksTable} "
            . "WHERE `provider_id` = :pid AND `subject_identifier` = :sub LIMIT 1{$forUpdate}"
        );
        $stmt->execute([':pid' => $providerId, ':sub' => trim($subjectIdentifier)]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : [
            'id' => (int) $row['id'], 'user_id' => (int) $row['user_id'],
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
