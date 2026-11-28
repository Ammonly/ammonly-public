<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\UserDefaultAvatarGenerator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Provisions baseline system users with dynamic bcrypt password hashing and audit log tracking.
 *
 * Coordinates required system daemon, administrator, user, and agent accounts during installation,
 * registering immutable CREATE audit log entries with cryptographic hash chaining for full CRUD traceability.
 *
 * @package App\Core\Installer\Service
 */
class InitialUserProvisioner implements ResettableCacheInterface
{
    private const int BCRYPT_COST = 10;

    public static function resetMemoryState(): void
    {
        // Stateless: passwords are never cached in PHP memory to prevent plaintext exposure and salt reuse.
    }

    private static function resolveBcryptCost(): int
    {
        return defined('PHPUNIT_COMPOSER_INSTALL') ? 4 : self::BCRYPT_COST;
    }

    private readonly InitialUserAuditLogger $auditLogger;
    private readonly InitialUserTableWriter $tableWriter;
    private readonly UserDefaultAvatarGenerator $avatarGenerator;

    /**
     * InitialUserProvisioner constructor.
     *
     * @param InitialUserAuditLogger|null     $auditLogger     Audit logger service.
     * @param InitialUserTableWriter|null     $tableWriter     User table writer service.
     * @param UserDefaultAvatarGenerator|null $avatarGenerator Avatar generator service.
     */
    public function __construct(
        ?InitialUserAuditLogger $auditLogger = null,
        ?InitialUserTableWriter $tableWriter = null,
        ?UserDefaultAvatarGenerator $avatarGenerator = null
    ) {
        $this->auditLogger = $auditLogger ?? new InitialUserAuditLogger();
        $this->tableWriter = $tableWriter ?? new InitialUserTableWriter();
        $this->avatarGenerator = $avatarGenerator ?? new UserDefaultAvatarGenerator(
            dirname(__DIR__, 4) . '/public'
        );
    }

    /**
     * Provisions baseline accounts in user records tables with strict tier isolation and audit trail creation.
     *
     * @param PDO                                                          $pdo             Active PDO connection.
     * @param string                                                       $profile         Installation profile.
     * @param array<string, mixed>                                         $options         Custom credentials options.
     * @param array<string, \App\Core\Installer\Dto\TierInstallDefinition> $tierDefinitions Available tier definitions.
     * @return array<string, array{id: int, username: string, email: string, audit_verified: bool}> Provision summary.
     */
    public function provision(
        PDO $pdo,
        string $profile,
        array $options = [],
        array $tierDefinitions = []
    ): array {
        $this->tableWriter->resetCache();
        $this->ensureSystemDaemon($pdo, $profile);

        $defs = $tierDefinitions !== []
            ? array_values($tierDefinitions)
            : array_values((new TierInstallCatalog())->discover(dirname(__DIR__, 4)));

        $canonicalProfile = AppTier::tryFromProfile($profile)?->profileName() ?? strtolower(trim($profile));
        $activeTierDef = array_find(
            $defs,
            static fn($d): bool => $d->name === $canonicalProfile
        );

        $withTest = !empty($options['with_test']) || !empty($options['agent_mode']);
        $isDefaultMode = !empty($options['default_mode']) && !$withTest;

        $summary = [];
        if ($activeTierDef !== null) {
            $name = $activeTierDef->name;
            $hasExplicitTierCreds = !empty($options[$name . '_pass'])
                || !empty($options[$name . '_user'])
                || !empty($options[$name . '_email']);
            $shouldProvisionTierUser = ($name === 'panel') || $withTest || (!$isDefaultMode && $hasExplicitTierCreds);

            if ($shouldProvisionTierUser) {
                $summary[$name] = $this->provisionTierUser($pdo, $canonicalProfile, $activeTierDef, $options);
            }
        }

        return $summary;
    }

    /**
     * Provisions baseline user account for specified tier definition.
     *
     * @param PDO                                            $pdo     Active PDO connection.
     * @param string                                         $profile Active installation profile.
     * @param \App\Core\Installer\Dto\TierInstallDefinition $tierDef Target tier installation definition.
     * @param array<string, string>                          $options Credentials options.
     * @return array{id: int, username: string, email: string, audit_verified: bool}
     */
    public function provisionTierUser(
        PDO $pdo,
        string $profile,
        \App\Core\Installer\Dto\TierInstallDefinition $tierDef,
        array $options
    ): array {
        $name = $tierDef->name;
        $identity = $this->resolveTierUserIdentity($tierDef, $options);

        $res = $this->insertUser($pdo, $profile, [
            'username'      => $identity['username'],
            'email'         => $identity['email'],
            'plainPassword' => $identity['password'],
            'firstName'     => $identity['firstName'],
            'lastName'      => $identity['lastName'],
            'initials'      => $identity['initials'],
            'title'         => $identity['title'],
            'isSuperuser'   => AppTier::fromProfile($profile)->isPanel(),
            'color'         => $identity['color'],
        ]);

        $this->syncProvisionedActor($pdo, $name, (int) $res['id'], $identity, $options);

        return [
            'id'             => $res['id'],
            'username'       => $identity['username'],
            'email'          => $identity['email'],
            'plain_password' => $identity['password'],
            'audit_verified' => $res['audit_verified'],
        ];
    }

    /**
     * @param array<string, string> $options
     * @return array{
     *     username: string, email: string, password: string, firstName: string,
     *     lastName: string, rawFirstName: string, rawLastName: string,
     *     initials: string, title: string, color: string
     * }
     */
    private function resolveTierUserIdentity(
        \App\Core\Installer\Dto\TierInstallDefinition $tierDef,
        array $options,
    ): array {
        $name = $tierDef->name;
        $def = $tierDef->defaultUser;
        $defUser = (string) ($def['username'] ?? $name);
        $defEmail = (string) ($def['email'] ?? "{$name}@localhost.localdomain");
        $defPass = (string) ($def['password'] ?? '');

        $isPanel = $name === 'panel';
        $legacyUser = $isPanel ? ($options['admin_user'] ?? null) : null;
        $legacyEmail = $isPanel ? ($options['admin_email'] ?? null) : null;
        $legacyPass = $isPanel ? ($options['admin_pass'] ?? null) : null;

        $user = trim((string) ($options[$name . '_user'] ?? $legacyUser ?? $defUser));
        $email = trim((string) ($options[$name . '_email'] ?? $legacyEmail ?? $defEmail));
        $pass = (string) ($options[$name . '_pass'] ?? $legacyPass ?? $defPass);

        $rawFirst = trim((string) ($options[$name . '_first_name'] ?? ($def['first_name'] ?? 'Ammonly')));
        $rawLast = trim((string) ($options[$name . '_last_name'] ?? ($def['last_name'] ?? ucfirst($name))));
        $firstName = $rawFirst !== '' ? $rawFirst : 'Ammonly';
        $lastName = $rawLast !== '' ? $rawLast : ucfirst($name);

        $initFirst = mb_substr($rawFirst !== '' ? $rawFirst : 'A', 0, 1);
        $initLast = mb_substr($rawLast !== '' ? $rawLast : 'U', 0, 1);

        return [
            'username'     => $user !== '' ? $user : $defUser,
            'email'        => $email !== '' ? $email : $defEmail,
            'password'     => $pass !== '' ? $pass : $this->generateSecurePassword(),
            'firstName'    => $firstName,
            'lastName'     => $lastName,
            'rawFirstName' => $rawFirst,
            'rawLastName'  => $rawLast,
            'initials'     => strtoupper($initFirst . $initLast),
            'title'        => trim(
                (string) ($options[$name . '_title'] ?? ($def['title'] ?? ($rawFirst . ' ' . $rawLast)))
            ),
            'color'        => (string) ($def['color'] ?? 'primary'),
        ];
    }

    /**
     * @param array<string, string> $identity
     * @param array<string, string> $options
     */
    private function syncProvisionedActor(
        PDO $pdo,
        string $tierName,
        int $userId,
        array $identity,
        array $options,
    ): void {
        if ($tierName !== 'panel' && empty($options['sync_cross_tier'])) {
            return;
        }
        try {
            $actorRepo = new \App\Core\Sync\Infrastructure\Repository\SqlSyncActorRepository($pdo);
            $fullName = trim($identity['rawFirstName'] . ' ' . $identity['rawLastName']) ?: $identity['username'];
            $actorRepo->upsertActor(new \App\Core\Sync\Domain\DTO\SyncActorPayloadDto(
                tier: $tierName,
                entityType: ($tierName === 'helpdesk') ? 'helpdesk_user' : 'user',
                entityId: $userId,
                fullName: $fullName,
                firstName: $identity['rawFirstName'],
                lastName: $identity['rawLastName'],
                email: $identity['email']
            ));
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }
    }

    public function generateSecurePassword(): string
    {
        return 'A' . bin2hex(random_bytes(6)) . '!' . random_int(10, 99);
    }

    public function formatSummary(array $summary): string
    {
        $lines = [];
        foreach ($summary as $role => $info) {
            $tag = !empty($info['audit_verified']) ? ' | Audit: verified' : '';
            $passInfo = !empty($info['plain_password']) ? ", pass='***'" : '';
            $lines[] = sprintf(
                "  - [%s] (ID: %d): username='%s', email='%s'%s%s",
                strtoupper($role), $info['id'], $info['username'], $info['email'], $passInfo, $tag
            );
        }
        return implode("\n", $lines) . "\n";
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
        return $this->auditLogger->hasAuditLog($pdo, $moduleName, $recordId, $prefix);
    }

    /**
     * Inserts or updates an individual user record into present user tables and logs creation audit.
     *
     * @param PDO                  $pdo     Active connection.
     * @param string               $profile Active profile.
     * @param array<string, mixed> $data    User data.
     * @return array{id: int, audit_verified: bool}
     */
    private function insertUser(PDO $pdo, string $profile, array $data): array
    {
        $plain = (string) $data['plainPassword'];
        $cost = self::resolveBcryptCost();
        $hash = password_hash($plain, PASSWORD_BCRYPT, ['cost' => $cost]);
        $cCn = trim($data['firstName'] . ' ' . $data['lastName']);
        $now = date('Y-m-d H:i:s');

        $isUser = AppTier::fromProfile($profile)->isCrm();
        $recordData = [
            'username' => $data['username'], 'first_name' => $data['firstName'],
            'last_name' => $data['lastName'], 'c_cn' => $cCn, 'parent_id' => null,
            'email' => $data['email'], 'password_hash' => $hash,
            'dav_account' => $isUser ? $data['email'] : null, 'has_dav_account' => $isUser ? 1 : 0,
            'phone' => '+48 22 100 20 00', 'job_title' => $data['title'],
            'avatar_url' => $this->avatarGenerator->generateForUser($data['username'], $cCn),
            'initials' => (string) ($data['initials'] ?? self::extractInitials(
                $data['firstName'], $data['lastName'], $data['username']
            )),
            'status' => 'active', 'special_access' => 1, 'profile_id' => 1,
            'access_id' => 1, 'hide_pinned_menu' => 1,
            'is_superuser' => !empty($data['isSuperuser']) ? 1 : 0,
            'color' => (string) ($data['color'] ?? 'primary'),
            'created_by' => 1, 'owner' => isset($data['id']) ? (int) $data['id'] : 0,
            'created_at' => $now, 'updated_at' => $now,
        ];

        if (isset($data['id'])) {
            $recordData['id'] = (int) $data['id'];
            $recordData['owner'] = (int) $data['id'];
        }

        $userId = $this->tableWriter->writeToTierUserTable($pdo, $profile, $recordData);
        $recordData['id'] = $userId;
        $recordData['owner'] = $userId;

        $auditOk = $this->auditLogger->logUserCreation($pdo, $profile, $recordData, $cCn, $now);

        return [
            'id'             => $userId,
            'audit_verified' => $auditOk,
        ];
    }

    /**
     * Guarantees presence of system internal daemon with id=1 and per-tier random password, logging creation audit.
     *
     * @param PDO    $pdo     Active connection.
     * @param string $profile Active profile.
     */
    private function ensureSystemDaemon(PDO $pdo, string $profile): void
    {
        $randomSecret = bin2hex(random_bytes(32));
        $dummyHash = password_hash(
            $randomSecret,
            PASSWORD_BCRYPT,
            ['cost' => self::resolveBcryptCost()]
        );
        unset($randomSecret);
        $now = date('Y-m-d H:i:s');

        $daemonData = [
            'id' => 1, 'username' => 'system', 'first_name' => 'System', 'last_name' => 'Internal',
            'c_cn' => 'System Internal', 'initials' => 'SYS', 'email' => 'system@localhost.localdomain',
            'password_hash' => $dummyHash, 'status' => 'inactive', 'special_access' => 0,
            'profile_id' => 1, 'access_id' => 1, 'is_superuser' => 1, 'color' => 'secondary',
            'created_by' => 1, 'owner' => 1, 'co_owners' => null, 'created_at' => $now, 'updated_at' => $now,
        ];

        $this->tableWriter->writeToTierUserTable($pdo, $profile, $daemonData);

        $this->auditLogger->logDaemonCreation($pdo, $profile, $daemonData);
    }

    /**
     * Extracts uppercase user initials from first and last names or fallback username.
     */
    public static function extractInitials(string $firstName, string $lastName, string $username = ''): string
    {
        $f = mb_substr(trim($firstName), 0, 1);
        $l = mb_substr(trim($lastName), 0, 1);
        $res = mb_strtoupper($f . $l);
        if ($res === '') {
            $res = mb_strtoupper(mb_substr(trim($username), 0, 2));
        }

        return $res !== '' ? $res : 'U';
    }
}
