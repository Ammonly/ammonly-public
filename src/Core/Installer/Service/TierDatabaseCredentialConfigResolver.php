<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;

/**
 * Resolves runtime per-tier and schema-admin MySQL credentials from overrides, env vars,
 * preserved `config/settings/database.php`, or CSPRNG password generation.
 */
final readonly class TierDatabaseCredentialConfigResolver
{
    public function __construct(private ?string $rootDir = null)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function loadExistingDatabaseConfig(): array
    {
        if ($this->rootDir === null || trim($this->rootDir) === '') {
            return [];
        }

        $dbFile = InstanceConfigPaths::databaseFile($this->rootDir);
        if (!is_file($dbFile)) {
            return [];
        }

        $loaded = (static fn(string $f): mixed => require $f)($dbFile);

        return is_array($loaded) && is_array($loaded['db'] ?? null) ? $loaded['db'] : [];
    }

    /**
     * @param array<string, mixed> $customConfigs
     * @param array<string, mixed> $existingDb
     * @return array<string, array{user: string, password: string, prefixes: list<string>}>
     */
    public function resolveTierConfigs(array $customConfigs, array $existingDb): array
    {
        $matrix = $this->buildTierMatrix($customConfigs);
        $resolved = [];
        foreach ($matrix as $tierKey => $meta) {
            $override = is_array($customConfigs[$tierKey] ?? null) ? $customConfigs[$tierKey] : [];
            $user = $this->resolveUsername($override, $meta['user']);
            $customPass = $this->extractNonEmptyString($override, 'password');
            $password = $customPass !== ''
                ? $customPass
                : $this->resolveTierPassword($tierKey, $user, $meta['env'], $existingDb);
            /** @var list<string> $prefixes */
            $prefixes = is_array($override['prefixes'] ?? null)
                ? array_values(array_map('strval', $override['prefixes']))
                : $meta['p'];

            $resolved[$tierKey] = [
                'user'     => $user,
                'password' => $password,
                'prefixes' => $prefixes,
            ];
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $customConfigs
     * @return array<string, array{user: string, env: list<string>, p: list<string>}>
     */
    private function buildTierMatrix(array $customConfigs): array
    {
        $legacyEnv = [
            'panel'    => ['SQL_PASS_PANEL', 'SQL_PASS_PLATFORM'],
            'helpdesk' => ['SQL_PASS_HELPDESK', 'SQL_PASS_TENANT'],
            'crm'      => ['SQL_PASS_CRM', 'SQL_PASS_USER'],
            'shop'     => ['SQL_PASS_SHOP'],
        ];
        $matrix = [];
        foreach (TierRegistry::all($this->rootDir) as $tierKey => $desc) {
            $slug = str_replace('-', '_', $tierKey);
            $matrix[$tierKey] = [
                'user' => 'usr_' . $slug,
                'env'  => $legacyEnv[$tierKey] ?? ['SQL_PASS_' . strtoupper($slug)],
                'p'    => [$desc->prefix],
            ];
        }
        foreach ($customConfigs as $extraKey => $extraVal) {
            if ($extraKey !== 'schema_admin' && !isset($matrix[$extraKey]) && is_array($extraVal)) {
                $slug = str_replace('-', '_', strtolower(trim((string) $extraKey)));
                $matrix[$extraKey] = [
                    'user' => 'usr_' . $slug,
                    'env'  => ['SQL_PASS_' . strtoupper($slug)],
                    'p'    => [],
                ];
            }
        }

        return $matrix;
    }

    /**
     * @param array<string, mixed> $override
     */
    public function resolveUsername(array $override, string $default): string
    {
        $candidate = isset($override['user']) && is_string($override['user']) ? trim($override['user']) : '';

        return $candidate !== '' ? $candidate : $default;
    }

    /**
     * @param array<string, mixed> $override
     * @param array<string, mixed> $existingDb
     */
    public function resolveSchemaAdminPassword(array $override, array $existingDb): string
    {
        $schemaCfg = is_array($existingDb['schema_admin'] ?? null) ? $existingDb['schema_admin'] : [];
        $candidates = [
            $this->extractNonEmptyString($override, 'password'),
            $this->resolveEnvPassword(['SQL_PASS_SCHEMA_ADMIN', 'AMMONLY_DB_SCHEMA_PASS']),
            $this->extractNonEmptyString($schemaCfg, 'password'),
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return bin2hex(random_bytes(16));
    }

    /**
     * @param list<string>         $envKeys
     * @param array<string, mixed> $existingDb
     */
    private function resolveTierPassword(
        string $tierKey,
        string $username,
        array $envKeys,
        array $existingDb
    ): string {
        $tiers = is_array($existingDb['tiers'] ?? null) ? $existingDb['tiers'] : [];
        $tierEntry = is_array($tiers[$tierKey] ?? null) ? $tiers[$tierKey] : [];
        $primaryUser = $this->extractNonEmptyString($existingDb, 'username');
        $primaryPass = $primaryUser === $username ? $this->extractNonEmptyString($existingDb, 'password') : '';
        $candidates = [
            $this->resolveEnvPassword($envKeys),
            $this->extractNonEmptyString($tierEntry, 'password'),
            $primaryPass,
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return bin2hex(random_bytes(16));
    }

    /** @param array<string, mixed> $source */
    private function extractNonEmptyString(array $source, string $key): string
    {
        return isset($source[$key]) && is_string($source[$key]) ? trim($source[$key]) : '';
    }

    /**
     * @param list<string> $keys Candidate environment variable names.
     */
    private function resolveEnvPassword(array $keys): string
    {
        foreach ($keys as $key) {
            $candidates = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key) ?: null];
            foreach ($candidates as $val) {
                if (is_string($val) && trim($val) !== '') {
                    return $val;
                }
            }
        }

        return '';
    }
}
