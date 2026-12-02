<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use App\Shared\Infrastructure\Filesystem\SafeFilesystemException;
use DateTimeImmutable;

/**
 * Atomic, permission-hardened writer for instance settings in `config/settings/`.
 *
 * Ensures directory permissions (`0750`), file permissions (`0640`), atomic rename swaps,
 * OPcache invalidation, and non-destructive merging across single-server and multi-server setups.
 *
 * @package App\Shared\Infrastructure\Config
 */
final readonly class InstanceConfigWriter
{
    private const int DIR_MODE = 0750;
    private const int FILE_MODE = 0640;

    public function __construct(
        private InstanceConfigTemplateRenderer $renderer = new InstanceConfigTemplateRenderer()
    ) {
    }

    /**
     * Writes `config/settings/database.php`, preserving or merging existing per-tier SQL accounts.
     *
     * @param array<string, mixed>               $primaryDb     Primary database connection parameters.
     * @param array<string, array<string, mixed>> $tierOverrides Per-tier SQL credential overrides to merge.
     * @param bool                               $updatePrimary Whether to overwrite top-level `db` keys.
     * @param array<string, mixed>|null          $schemaAdmin   Optional schema admin credentials (`[]` clears it).
     * @throws SafeFilesystemException
     */
    public function writeDatabaseConfig(
        string $rootDir,
        array $primaryDb,
        array $tierOverrides = [],
        bool $updatePrimary = true,
        ?array $schemaAdmin = null
    ): string {
        $target = InstanceConfigPaths::databaseFile($rootDir);
        $existing = $this->readPhpArray($target);
        $existingDb = is_array($existing['db'] ?? null) ? $existing['db'] : [];
        $existingTiers = is_array($existingDb['tiers'] ?? null) ? $existingDb['tiers'] : [];
        $existingSchemaAdmin = is_array($existingDb['schema_admin'] ?? null) ? $existingDb['schema_admin'] : [];
        unset($existingDb['tiers'], $existingDb['schema_admin']);

        $effectiveSchemaAdmin = $this->resolveEffectiveSchemaAdmin($primaryDb, $existingSchemaAdmin, $schemaAdmin);
        $effectivePrimary = ($updatePrimary || $existingDb === [])
            ? array_replace($existingDb, $primaryDb)
            : $existingDb;
        unset($effectivePrimary['tiers'], $effectivePrimary['schema_admin']);
        $mergedTiers = $this->mergeTierOverrides($existingTiers, $tierOverrides);

        $written = $this->writeAtomically(
            $target,
            $this->renderer->renderDatabaseConfig($effectivePrimary, $mergedTiers, $effectiveSchemaAdmin)
        );
        InstallerConfigLoader::reset();

        return $written;
    }

    /**
     * @param array<string, mixed>      $primaryDb
     * @param array<string, mixed>      $existingSchemaAdmin
     * @param array<string, mixed>|null $schemaAdmin
     * @return array<string, mixed>
     */
    private function resolveEffectiveSchemaAdmin(
        array $primaryDb,
        array $existingSchemaAdmin,
        ?array $schemaAdmin
    ): array {
        if ($schemaAdmin !== null) {
            return $schemaAdmin;
        }
        if (array_key_exists('schema_admin', $primaryDb)) {
            return is_array($primaryDb['schema_admin']) ? $primaryDb['schema_admin'] : [];
        }

        return $existingSchemaAdmin;
    }

    /**
     * @param array<string, mixed>                $existingTiers
     * @param array<string, array<string, mixed>> $tierOverrides
     * @return array<string, array<string, mixed>>
     */
    private function mergeTierOverrides(array $existingTiers, array $tierOverrides): array
    {
        /** @var array<string, array<string, mixed>> $merged */
        $merged = $existingTiers;
        foreach ($tierOverrides as $tierName => $tierCfg) {
            if (is_array($tierCfg)) {
                $prevTier = is_array($merged[$tierName] ?? null) ? $merged[$tierName] : [];
                $merged[(string) $tierName] = array_replace($prevTier, $tierCfg);
            }
        }

        return $merged;
    }

    /**
     * Ensures `config/settings/security.php` exists with a non-empty 256-bit `app_key` and returns it.
     *
     * @throws SafeFilesystemException
     */
    public function ensureSecurityAppKey(string $rootDir, ?string $preferredKey = null): string
    {
        $target = InstanceConfigPaths::securityFile($rootDir);
        $existing = $this->readPhpArray($target);
        $existingKey = isset($existing['app_key']) && is_string($existing['app_key'])
            ? trim($existing['app_key'])
            : '';
        $cleanPreferred = $preferredKey !== null ? trim($preferredKey) : '';

        if ($existingKey !== '' && $cleanPreferred === '') {
            return $existingKey;
        }

        $appKey = $cleanPreferred !== '' ? $cleanPreferred : bin2hex(random_bytes(32));
        /** @var list<string> $previousKeys */
        $previousKeys = is_array($existing['previous_keys'] ?? null)
            ? array_values(array_filter(array_map('strval', $existing['previous_keys'])))
            : [];
        $tierKeys = $this->extractExistingTierKeys($existing);

        $this->writeSecurityConfig($rootDir, $appKey, $previousKeys, $tierKeys);

        return $appKey;
    }

    /**
     * @param array<string, mixed> $existing
     * @return array<string, string>
     */
    private function extractExistingTierKeys(array $existing): array
    {
        if (!is_array($existing['tier_keys'] ?? null)) {
            return [];
        }
        $tierKeys = [];
        foreach ($existing['tier_keys'] as $k => $v) {
            if (is_string($k) && is_string($v) && trim($v) !== '') {
                $tierKeys[$k] = trim($v);
            }
        }

        return $tierKeys;
    }

    /**
     * Writes `config/settings/security.php` atomically.
     *
     * @param list<string>          $previousKeys
     * @param array<string, string> $tierKeys
     * @throws SafeFilesystemException
     */
    public function writeSecurityConfig(
        string $rootDir,
        string $appKey,
        array $previousKeys = [],
        array $tierKeys = [],
        ?string $actorPrivateKey = null,
        ?string $actorPublicKey = null,
    ): string {
        $target = InstanceConfigPaths::securityFile($rootDir);
        $existing = $this->readPhpArray($target);
        $priv = $this->resolveActorKey($actorPrivateKey, $existing, 'actor_private_key');
        $pub = $this->resolveActorKey($actorPublicKey, $existing, 'actor_public_key');
        if ($priv === '' && $pub === '') {
            $kp = \App\Core\Security\Cryptography\ActorTokenSigner::generateEd25519Keypair();
            $priv = $kp['private_key'];
            $pub = $kp['public_key'];
        }

        return $this->writeAtomically(
            $target,
            $this->renderer->renderSecurityConfig($appKey, $previousKeys, $tierKeys, $priv, $pub)
        );
    }

    /**
     * @param array<string, mixed> $existing
     */
    private function resolveActorKey(?string $explicitValue, array $existing, string $keyName): string
    {
        if ($explicitValue !== null) {
            return trim($explicitValue);
        }

        return is_string($existing[$keyName] ?? null) ? trim($existing[$keyName]) : '';
    }

    /**
     * Writes `config/settings/api.php` while preserving any configured domain/tier URL overrides.
     *
     * @param list<string>|null          $allowedDomains
     * @param array<string, string>|null $tierUrls
     * @throws SafeFilesystemException
     */
    public function writeApiConfig(
        string $rootDir,
        string $systemApiToken,
        ?string $baseUrl = null,
        ?array $allowedDomains = null,
        ?array $tierUrls = null
    ): string {
        $target = InstanceConfigPaths::apiFile($rootDir);
        $existing = $this->readPhpArray($target);
        $domains = is_array($existing['domains'] ?? null) ? $existing['domains'] : [];

        $effectiveBaseUrl = $baseUrl ?? (string) ($domains['base_url'] ?? '');
        /** @var list<string> $effectiveAllowed */
        $effectiveAllowed = $allowedDomains ?? (
            is_array($domains['allowed'] ?? null)
                ? array_values(array_map('strval', $domains['allowed']))
                : []
        );
        /** @var array<string, string> $effectiveTiers */
        $effectiveTiers = $tierUrls ?? [];
        if ($tierUrls === null && is_array($domains['tiers'] ?? null)) {
            foreach ($domains['tiers'] as $t => $u) {
                if (is_string($t) && is_string($u)) {
                    $effectiveTiers[$t] = $u;
                }
            }
        }
        if ($baseUrl === null || $allowedDomains === null || $tierUrls === null) {
            $topo = \App\Core\Installer\Service\TopologyApiDomainsResolver::resolveFromRootDir(
                $rootDir,
                $effectiveBaseUrl,
                $effectiveAllowed,
                $effectiveTiers
            );
            $effectiveBaseUrl = $baseUrl ?? ($topo['base_url'] ?? $effectiveBaseUrl);
            $effectiveAllowed = $allowedDomains ?? ($topo['allowed'] ?? $effectiveAllowed);
            $effectiveTiers = $tierUrls ?? ($topo['tiers'] ?? $effectiveTiers);
        }

        $written = $this->writeAtomically(
            $target,
            $this->renderer->renderApiConfig($systemApiToken, $effectiveBaseUrl, $effectiveAllowed, $effectiveTiers)
        );
        ApiAuthConfigLoader::reset();
        InstallerConfigLoader::reset();

        return $written;
    }

    /**
     * Writes `config/settings/integrations.php` atomically.
     *
     * @param array<string, mixed> $maps
     * @param array<string, mixed> $mail
     * @throws SafeFilesystemException
     */
    public function writeIntegrationsConfig(
        string $rootDir,
        array $maps = [],
        array $mail = [],
        string $updaterPublicKey = ''
    ): string {
        $target = InstanceConfigPaths::integrationsFile($rootDir);
        $written = $this->writeAtomically(
            $target,
            $this->renderer->renderIntegrationsConfig($maps, $mail, $updaterPublicKey)
        );
        InstallerConfigLoader::reset();

        return $written;
    }

    /**
     * Writes `config/settings/installed.php` and merges newly initialized tier names into `installed_tiers`.
     *
     * @param list<string> $newTiers
     * @throws SafeFilesystemException
     */
    public function writeInstalledConfig(
        string $rootDir,
        string $profile,
        array $newTiers = []
    ): string {
        $target = InstanceConfigPaths::installedFile($rootDir);
        $existing = $this->readPhpArray($target);
        $prevTiers = is_array($existing['installed_tiers'] ?? null)
            ? array_values(array_map('strval', $existing['installed_tiers']))
            : [];
        $mergedTiers = array_values(array_unique(array_filter([...$prevTiers, ...$newTiers, $profile])));
        $installedAt = isset($existing['installed_at']) && is_string($existing['installed_at'])
            && trim($existing['installed_at']) !== ''
            ? trim($existing['installed_at'])
            : (new DateTimeImmutable())->format('c');

        return $this->writeAtomically(
            $target,
            $this->renderer->renderInstalledConfig(true, $profile, $mergedTiers, $installedAt)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function readPhpArray(string $filePath): array
    {
        if (!is_file($filePath)) {
            return [];
        }

        $loaded = (static fn(string $path): mixed => require $path)($filePath);

        return is_array($loaded) ? $loaded : [];
    }

    /**
     * @throws SafeFilesystemException
     */
    private function writeAtomically(string $targetPath, string $content): string
    {
        SafeDirectory::ensure(dirname($targetPath), self::DIR_MODE);

        $temporary = $targetPath . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $written = $this->runQuietly(static fn(): int|false => file_put_contents($temporary, $content, LOCK_EX));
        if ($written === false) {
            throw new SafeFilesystemException(sprintf('Configuration file "%s" cannot be written.', $targetPath));
        }

        $chmodOk = $this->runQuietly(static fn(): bool => chmod($temporary, self::FILE_MODE));
        if (!$chmodOk && PHP_OS_FAMILY !== 'Windows') {
            $this->removeTempFile($temporary);
            throw new SafeFilesystemException(sprintf('Failed to secure permissions on "%s".', $targetPath));
        }

        $renamed = $this->runQuietly(static fn(): bool => rename($temporary, $targetPath));
        if (!$renamed) {
            $this->removeTempFile($temporary);
            throw new SafeFilesystemException(sprintf('Failed to finalize configuration file "%s".', $targetPath));
        }

        clearstatcache(true, $targetPath);
        if (function_exists('opcache_invalidate')) {
            $this->runQuietly(static fn(): bool => opcache_invalidate($targetPath, true));
        }

        return $targetPath;
    }

    private function removeTempFile(string $path): void
    {
        if (is_file($path)) {
            $this->runQuietly(static fn(): bool => unlink($path));
        }
    }

    /**
     * Executes a native filesystem call under a scoped error handler instead of `@` suppression.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function runQuietly(callable $operation): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
