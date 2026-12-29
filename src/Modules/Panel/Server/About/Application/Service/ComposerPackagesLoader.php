<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Utils\JsonArrayHelper;

/**
 * Composer Installed Packages Loader.
 *
 * Reads and parses installed.json metadata.
 *
 * @package App\Modules\Panel\Server\About\Application\Service
 */
final class ComposerPackagesLoader
{
    private const string INSTALLED_JSON_REL_PATH = '/vendor/composer/installed.json';

    /**
     * Parses installed.json and returns Composer packages.
     *
     * @param string|null $installedJsonPath Optional explicit path.
     * @return array<int, array<string, mixed>> List of parsed packages.
     */
    public static function load(?string $installedJsonPath = null): array
    {
        $path = self::resolveInstalledJsonPath($installedJsonPath);
        if ($path === null) {
            return [];
        }

        $content = file_get_contents($path);
        if ($content === false) {
            return [];
        }

        /** @var array{packages?: array<int, array<string, mixed>>} $data */
        $data = JsonArrayHelper::decode($content);
        $rawPackages = $data['packages'] ?? $data;

        return self::transformPackages((array) $rawPackages);
    }

    /**
     * Resolves the installed.json file path from candidates.
     */
    private static function resolveInstalledJsonPath(?string $path): ?string
    {
        if ($path !== null && file_exists($path)) {
            return $path;
        }

        $candidates = [
            dirname(__DIR__, 7) . self::INSTALLED_JSON_REL_PATH,
            dirname(__DIR__, 6) . self::INSTALLED_JSON_REL_PATH,
            dirname(__DIR__, 5) . self::INSTALLED_JSON_REL_PATH,
        ];

        return array_find(
            $candidates,
            static fn(string $candidate): bool => file_exists($candidate)
        );
    }

    /**
     * Transforms raw package metadata into structured presentation format.
     *
     * @param array<int|string, mixed> $rawPackages
     * @return array<int, array<string, mixed>>
     */
    private static function transformPackages(array $rawPackages): array
    {
        $packages = [];
        $id = 1;

        foreach ($rawPackages as $pkg) {
            if (!is_array($pkg) || empty($pkg['name'])) {
                continue;
            }

            $licenses = (array) ($pkg['license'] ?? ['Proprietary']);
            $licenseStr = implode(', ', $licenses);

            $packages[] = [
                'id'          => (string) $id++,
                'name'        => (string) $pkg['name'],
                'version'     => (string) ($pkg['version_normalized'] ?? ($pkg['version'] ?? 'dev')),
                'license'     => $licenseStr !== '' ? $licenseStr : 'Proprietary',
                'description' => (string) ($pkg['description'] ?? ''),
                'type'        => (string) ($pkg['type'] ?? 'library'),
                'homepage'    => (string) ($pkg['homepage'] ?? ($pkg['source']['url'] ?? '')),
            ];
        }

        return $packages;
    }

    /**
     * Evaluates package matching against column criteria.
     */
    public static function matchPackageFilter(array $pkg, string $col, string $val): bool
    {
        $fieldVal = (string) ($pkg[$col] ?? '');
        if ($col === 'id') {
            return $fieldVal === $val;
        }
        if ($col === 'license') {
            return strcasecmp($fieldVal, $val) === 0 || stripos($fieldVal, $val) !== false;
        }

        return stripos($fieldVal, $val) !== false;
    }
}
