<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\InstallBlueprintDto;
use App\Core\Installer\InstallerException;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use RuntimeException;

/**
 * Persists and loads runtime deployment topology metadata (`storage/topology.php`).
 */
final readonly class TopologyManifestWriter
{
    public const string RELATIVE_PATH = '/storage/topology.php';

    public function write(string $rootDir, InstallBlueprintDto $blueprint): string
    {
        $targetPath = rtrim($rootDir, '/\\') . self::RELATIVE_PATH;
        $dir = dirname($targetPath);
        try {
            SafeDirectory::ensure($dir, 0750);
        } catch (RuntimeException $e) {
            throw new InstallerException(sprintf("Failed to create storage directory '%s'.", $dir), 0, $e);
        }

        $manifest = [
            'mode' => $blueprint->topologyMode,
            'runtime' => $blueprint->runtimeMode,
            'routing' => $blueprint->routingMode,
            'base_domain' => $blueprint->baseDomain,
            'enabled_tiers' => $blueprint->enabledTiers,
            'domains' => $blueprint->tierDomains,
            'tls_mode' => $blueprint->tlsMode,
            'generated_at' => gmdate('c'),
        ];

        $exported = var_export($manifest, true);
        $phpContent = "<?php\n\ndeclare(strict_types=1);\n\n"
            . "/** @license For full copyright and license information, please see the LICENSE.md file. */\n\n"
            . "defined('AMMONLY_APP') || exit('Direct script access is forbidden.');\n\n"
            . 'return ' . $exported . ";\n";

        $tmpPath = $targetPath . '.tmp.' . bin2hex(random_bytes(4));
        $written = self::invokeQuietly(static fn(): int|false => file_put_contents($tmpPath, $phpContent));
        $renamed = $written !== false && self::invokeQuietly(static fn(): bool => rename($tmpPath, $targetPath));
        if (!$renamed) {
            self::invokeQuietly(static fn(): bool => is_file($tmpPath) && unlink($tmpPath));
            throw new InstallerException(sprintf("Failed to write topology manifest '%s'.", $targetPath));
        }
        self::invokeQuietly(static fn(): bool => chmod($targetPath, 0640));

        return $targetPath;
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function invokeQuietly(callable $operation): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function load(string $rootDir): ?array
    {
        $path = rtrim($rootDir, '/\\') . self::RELATIVE_PATH;
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $loaded = require $path;
        return is_array($loaded) ? $loaded : null;
    }

    /**
     * Derives canonical per-tier URL maps from a persisted topology manifest array.
     *
     * @param array<string, mixed> $manifest
     * @return array<string, array{web_url: string, api_base_url: string, api_doc_url: string}>
     */
    public static function buildTierUrlsFromManifest(array $manifest): array
    {
        $tiers = is_array($manifest['enabled_tiers'] ?? null) ? $manifest['enabled_tiers'] : [];
        $domains = is_array($manifest['domains'] ?? null) ? $manifest['domains'] : [];
        $baseDomain = is_string($manifest['base_domain'] ?? null) ? $manifest['base_domain'] : 'localhost';
        $routing = (string) ($manifest['routing'] ?? InstallBlueprintDto::ROUTING_PATHS);

        $urls = [];
        foreach ($tiers as $rawTier) {
            $tier = (string) $rawTier;
            $domain = is_string($domains[$tier] ?? null) && $domains[$tier] !== ''
                ? $domains[$tier]
                : $baseDomain;
            $urls[$tier] = $routing === InstallBlueprintDto::ROUTING_SUBDOMAINS
                ? [
                    'web_url'      => "https://{$domain}",
                    'api_base_url' => "https://{$domain}/api/v1/{$tier}",
                    'api_doc_url'  => "https://{$domain}/api",
                ]
                : [
                    'web_url'      => "/{$tier}",
                    'api_base_url' => "/api/v1/{$tier}",
                    'api_doc_url'  => "/{$tier}/api",
                ];
        }

        return $urls;
    }
}
