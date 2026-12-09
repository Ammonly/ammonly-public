<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Wizard\ConsoleWizardPrompter;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use App\Shared\Infrastructure\Config\InstanceConfigWriter;

/**
 * Resolves CLI and environment credentials and persists per-tier runtime database configurations.
 *
 * @package App\Core\Installer\Service
 */
final readonly class CliOptionCredentialResolver
{
    /**
     * Parses raw `getopt()` options for `bin/install`.
     *
     * @param list<string> $availableTierNames
     * @return array<string, mixed>
     */
    public function parseCliOptions(array $availableTierNames): array
    {
        $long = [
            'default', 'agent', 'wizard', 'config:', 'secrets:', 'export-config:', 'non-interactive',
            'tiers:', 'topology:', 'runtime:', 'join-token', 'url:', 'ttl:', 'tls-fingerprint:', 'raw',
            'status', 'json', 'blueprint', 'languages:', 'templates:',
            'cleanup-installer', 'no-cleanup', 'with-optional', 'with-extensions', 'without-extensions',
            'with-test', 'with-demo', 'without-test', 'without-demo', 'sync-cross-tier', 'skip-initial-cron',
            'force', 'help', 'profile:', 'db:', 'package:', 'allow-unsupported-jump', 'allow-unsigned',
            'interactive', 'i', 'verbose', 'v', 'check', 'dry-run', 'tier:', 'table-prefix:',
            'no-drop', 'keep-db', 'host:', 'db-host:', 'port:', 'db-port:', 'db-name:',
            'db-admin-user:', 'db-admin-pass:', 'pass-stdin', 'insecure-cli-secrets',
            'admin-user:', 'admin-email:', 'admin-pass:', 'agent-user:', 'agent-email:', 'agent-pass:',
            'user:', 'email:', 'pass:',
        ];
        foreach ($availableTierNames as $name) {
            array_push($long, $name . '-user:', $name . '-email:', $name . '-pass:');
        }

        $restIndex = 0;
        $parsed = getopt('oftp:d:iv', $long, $restIndex) ?: [];
        if (!isset($parsed['package'])) {
            $rawArgv = is_array($_SERVER['argv'] ?? null) ? array_slice($_SERVER['argv'], max(1, $restIndex)) : [];
            foreach ($rawArgv as $arg) {
                if (is_string($arg) && !str_starts_with($arg, '-') && str_ends_with(strtolower(trim($arg)), '.zip')) {
                    $parsed['package'] = trim($arg);
                    break;
                }
            }
        }

        return $parsed;
    }

    /**
     * Merges CLI and environment database connection overrides into the base DB config array.
     *
     * @param array<string, mixed> $dbConfig
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function resolveDatabaseConfig(array $dbConfig, array $options): array
    {
        $rawHost = trim((string) ($options['host'] ?? $options['db-host'] ?? ''));
        if ($rawHost !== '') {
            $dbConfig['host'] = $rawHost;
        }
        $rawPort = (int) ($options['port'] ?? $options['db-port'] ?? 0);
        if ($rawPort > 0) {
            $dbConfig['port'] = $rawPort;
        }

        $customDb = trim((string) ($options['db'] ?? $options['db-name'] ?? ($options['d'] ?? '')));
        if ($customDb !== '') {
            $dbConfig['dbname'] = $customDb;
        }

        $adminDbUser = trim((string) ($options['db-admin-user'] ?? $this->readEnv('AMMONLY_DB_ADMIN_USER')));
        if ($adminDbUser !== '') {
            $dbConfig['username'] = $adminDbUser;
        }

        $envDbPass = $this->readEnv('AMMONLY_DB_ADMIN_PASS');
        $allowInlineSecrets = isset($options['insecure-cli-secrets']) || !empty($options['_internal_resolved_secrets']);
        if (array_key_exists('db-admin-pass', $options) && trim((string) $options['db-admin-pass']) !== '') {
            if (!$allowInlineSecrets) {
                throw new \InvalidArgumentException(
                    'Passing --db-admin-pass via CLI flag is refused because command-line arguments are exposed in '
                    . 'process lists. Use AMMONLY_DB_ADMIN_PASS or pass --insecure-cli-secrets.'
                );
            }
            $dbConfig['password'] = (string) $options['db-admin-pass'];
        } elseif ($envDbPass !== '') {
            $dbConfig['password'] = $envDbPass;
        }

        return $dbConfig;
    }

    /**
     * Lists CLI password flags supplied without `--insecure-cli-secrets`.
     *
     * @param array<string, mixed> $options
     * @param list<string>         $availableTierNames
     * @return list<string>
     */
    public function findForbiddenCliSecretFlags(array $options, array $availableTierNames = []): array
    {
        if (isset($options['insecure-cli-secrets']) || !empty($options['_internal_resolved_secrets'])) {
            return [];
        }
        $secretKeys = ['db-admin-pass', 'admin-pass', 'agent-pass', 'pass'];
        foreach ($availableTierNames as $tierName) {
            $secretKeys[] = $tierName . '-pass';
        }
        $violations = [];
        foreach (array_values(array_unique($secretKeys)) as $key) {
            if (isset($options[$key]) && is_string($options[$key]) && trim($options[$key]) !== '') {
                $violations[] = '--' . $key;
            }
        }

        return $violations;
    }

    /**
     * Validates and normalizes initial administrator / agent credentials from CLI flags, env vars, or STDIN.
     *
     * @param array<string, mixed> $options
     * @param list<string>         $availableTierNames
     * @param resource|null        $stdinStream
     * @return array<string, mixed>|null
     */
    public function normalizeAndValidateCredentials(
        array $options,
        array $availableTierNames,
        bool $isAgent,
        string $rootDir,
        mixed $stdinStream = null
    ): ?array {
        $forbiddenFlags = $this->findForbiddenCliSecretFlags($options, $availableTierNames);
        if ($forbiddenFlags !== []) {
            fwrite(
                STDERR,
                sprintf(
                    'Error: Passing secrets via CLI flags (%s) is refused because process arguments are exposed in '
                    . 'process lists. Use --pass-stdin, AMMONLY_ADMIN_PASS / AMMONLY_DB_ADMIN_PASS environment '
                    . "variables, or pass --insecure-cli-secrets to override.\n",
                    implode(', ', $forbiddenFlags)
                )
            );

            return null;
        }
        if ($isAgent) {
            return $this->populateAgentModeCredentials($options, $availableTierNames, $rootDir);
        }

        return $this->populateProductionAdminCredentials($options, $stdinStream);
    }

    /**
     * @param array<string, mixed> $options
     * @param resource|null        $stdinStream
     * @return array<string, mixed>|null
     */
    private function populateProductionAdminCredentials(array $options, mixed $stdinStream): ?array
    {
        $options['default_mode'] = true;
        $adminEmail = trim((string) (
            $options['email'] ?? $options['admin-email'] ?? $options['panel-email']
            ?? $options['user'] ?? $options['admin-user'] ?? $options['panel-user']
            ?? $this->readEnv('AMMONLY_ADMIN_EMAIL')
        ));

        $adminPass = $this->resolveAdminPassword($options, $stdinStream);
        $validationError = $this->validateAdminCredentials($adminEmail, $adminPass);
        if ($validationError !== null) {
            fwrite(STDERR, $validationError);
            return null;
        }

        foreach (['panel-user', 'panel-email', 'admin-user', 'admin-email'] as $emailKey) {
            $options[$emailKey] = $adminEmail;
        }
        $options['panel-pass'] = $adminPass;
        $options['admin-pass'] = $adminPass;

        return $options;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $availableTierNames
     * @return array<string, mixed>
     */
    private function populateAgentModeCredentials(array $options, array $availableTierNames, string $rootDir): array
    {
        $offUsers = (array) (WorkspaceExtensionBridge::loadConfig($rootDir)['users'] ?? []);
        $options['agent'] = true;
        $options['agent_mode'] = true;
        $options['with-optional'] = true;
        foreach ($availableTierNames as $tName) {
            $tCfg = is_array($offUsers[$tName] ?? null) ? $offUsers[$tName] : [];
            $options[$tName . '-user'] ??= (string) ($tCfg['username'] ?? $tName);
            $options[$tName . '-email'] ??= (string) ($tCfg['email'] ?? "{$tName}@localhost.localdomain");
            $options[$tName . '-pass'] ??= (string) ($tCfg['password'] ?? '');
        }
        $aCfg = is_array($offUsers['agent'] ?? null) ? $offUsers['agent'] : [];
        $options['agent-user'] ??= (string) ($aCfg['username'] ?? '');
        $options['agent-email'] ??= (string) ($aCfg['email'] ?? '');
        $options['agent-pass'] ??= (string) ($aCfg['password'] ?? '');

        return $options;
    }

    private function validateAdminCredentials(string $adminEmail, string $adminPass): ?string
    {
        if ($adminEmail === '' || filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false || $adminPass === '') {
            return "Error: Initial administrator login (valid email address via --email or AMMONLY_ADMIN_EMAIL) "
                . "and password (--pass-stdin or AMMONLY_ADMIN_PASS) are required.\n";
        }
        if (!(new ConsoleWizardPrompter())->meetsPasswordPolicy($adminPass)) {
            return "Error: Initial administrator password does not meet security policy "
                . "(minimum 8 characters with uppercase, lowercase, and a digit).\n";
        }

        return null;
    }

    /**
     * Persists provisioned least-privilege `usr_*` credentials into `config/settings/database.php`,
     * writing `schema_admin` exclusively when the host profile is `panel`.
     *
     * @param array<string, mixed> $dbConfig
     * @param array<string, array{user: string, status: string, configured_password?: string}> $privSummary
     */
    public function persistTierRuntimeCredentials(
        string $rootDir,
        array $dbConfig,
        array $privSummary,
        string $defaultMailPass = '',
        InstallerConfigFileGenerator $generator = new InstallerConfigFileGenerator(),
        ?string $explicitHostProfile = null,
    ): void {
        unset($defaultMailPass, $generator);
        if (!is_file(InstanceConfigPaths::databaseFile($rootDir))) {
            return;
        }

        $hostProfile = $this->resolveHostProfile($privSummary, $explicitHostProfile);
        $sanitizedBase = $dbConfig;
        unset($sanitizedBase['pdo'], $sanitizedBase['tiers'], $sanitizedBase['schema_admin']);
        $tierOverrides = [];
        $primaryDb = $sanitizedBase;
        $updatePrimary = false;
        $schemaAdminDb = $this->extractSchemaAdminDb($sanitizedBase, $privSummary, $hostProfile);

        foreach ($privSummary as $tierKey => $info) {
            $tierDbConfig = $this->buildTierDbConfig($sanitizedBase, $tierKey, $info);
            if ($tierDbConfig === null) {
                continue;
            }
            $tierOverrides[$tierKey] = $tierDbConfig;
            if ($tierKey === $hostProfile) {
                $primaryDb = $tierDbConfig;
                $updatePrimary = true;
            }
        }

        if ($tierOverrides !== [] || $schemaAdminDb !== null) {
            (new InstanceConfigWriter())->writeDatabaseConfig(
                $rootDir,
                $primaryDb,
                $tierOverrides,
                $updatePrimary,
                $schemaAdminDb
            );
        }
    }

    /**
     * @param array<string, array{user: string, status: string, configured_password?: string}> $privSummary
     */
    private function resolveHostProfile(array $privSummary, ?string $explicitHostProfile = null): string
    {
        $explicit = ($explicitHostProfile !== null && trim($explicitHostProfile) !== '')
            ? AppTier::tryFromProfile($explicitHostProfile)?->profileName()
            : null;
        $envProfile = strtolower(trim($this->readEnv('AMMONLY_APP_PROFILE')));
        if ($explicit !== null || $envProfile !== '') {
            return $explicit ?? $envProfile;
        }

        $provisionedTiers = array_values(array_filter(
            array_keys($privSummary),
            static fn(string $k): bool => $k !== 'schema_admin' && AppTier::tryFromProfile($k) !== null
        ));
        if (count($provisionedTiers) === 1 || !in_array('panel', $provisionedTiers, true)) {
            return $provisionedTiers[0] ?? 'panel';
        }

        return 'panel';
    }

    /**
     * @param array<string, mixed> $sanitizedBase
     * @param array{user: string, status: string, configured_password?: string} $info
     * @return array<string, mixed>|null
     */
    private function buildTierDbConfig(array $sanitizedBase, string $tierKey, array $info): ?array
    {
        if ($tierKey === 'schema_admin') {
            return null;
        }
        $configuredPass = (string) ($info['configured_password'] ?? '');
        $tierEnum = AppTier::tryFromProfile($tierKey);
        if ($configuredPass === '' || $tierEnum === null) {
            return null;
        }

        return [
            ...$sanitizedBase,
            'username' => $info['user'],
            'password' => $configuredPass,
            'table_prefix' => $tierEnum->prefix(),
        ];
    }

    /**
     * @param array<string, mixed> $sanitizedBase
     * @param array<string, array{user: string, status: string, configured_password?: string}> $privSummary
     * @return array<string, mixed>|null
     */
    private function extractSchemaAdminDb(array $sanitizedBase, array $privSummary, string $hostProfile): ?array
    {
        if ($hostProfile !== 'panel') {
            return [];
        }
        $info = $privSummary['schema_admin'] ?? null;
        $configuredPass = is_array($info) ? (string) ($info['configured_password'] ?? '') : '';
        if ($info === null || $configuredPass === '') {
            return null;
        }
        $schemaAdminBase = $sanitizedBase;
        unset($schemaAdminBase['table_prefix']);

        return [
            ...$schemaAdminBase,
            'username' => $info['user'],
            'password' => $configuredPass,
            'charset'  => (string) ($sanitizedBase['charset'] ?? 'utf8mb4'),
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @param resource|null        $stdinStream
     */
    private function resolveAdminPassword(array $options, mixed $stdinStream): string
    {
        $explicit = trim((string) ($options['pass'] ?? $options['admin-pass'] ?? $options['panel-pass'] ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }

        if (isset($options['pass-stdin'])) {
            $stream = is_resource($stdinStream) ? $stdinStream : STDIN;
            $rawStdin = stream_get_contents($stream);
            return is_string($rawStdin) ? trim($rawStdin, "\r\n") : '';
        }

        return trim($this->readEnv('AMMONLY_ADMIN_PASS'));
    }

    private function readEnv(string $key): string
    {
        $candidates = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key) ?: null];
        foreach ($candidates as $val) {
            if (is_string($val) && $val !== '') {
                return $val;
            }
        }

        return '';
    }
}
