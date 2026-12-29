<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * System Unified Libraries Loader.
 *
 * Aggregates runtime backend PHP Composer packages and bundled frontend UI/JS/CSS libraries.
 *
 * @package App\Modules\Panel\Server\About\Application\Service
 */
final class SystemLibrariesLoader
{
    /**
     * Loads unified list of software libraries used across the application.
     *
     * @param string|null $installedJsonPath Optional explicit path to Composer installed.json.
     * @param bool        $includeFrontend   Whether to merge bundled frontend libraries.
     * @return array<int, array<string, mixed>> Combined list of library items.
     */
    public static function load(?string $installedJsonPath = null, bool $includeFrontend = true): array
    {
        $composerPackages = ComposerPackagesLoader::load($installedJsonPath);
        $backendRows = [];

        foreach ($composerPackages as $pkg) {
            $pkg['category'] = 'backend';
            $backendRows[] = $pkg;
        }

        $frontendRows = [];
        if ($includeFrontend) {
            $frontendRows = FrontendLibrariesLoader::load();
        }

        $combined = array_merge($frontendRows, $backendRows);
        $result = [];
        $id = 1;

        foreach ($combined as $item) {
            $item['id'] = (string) $id++;
            $result[] = $item;
        }

        return $result;
    }

    /**
     * Evaluates package matching against specific column filter criteria.
     *
     * @param array<string, mixed> $pkg Package row data.
     * @param string               $col Column identifier.
     * @param string               $val Filter search query.
     * @return bool True if criteria matches, false otherwise.
     */
    public static function matchPackageFilter(array $pkg, string $col, string $val): bool
    {
        $fieldVal = (string) ($pkg[$col] ?? '');

        return match ($col) {
            'id'       => $fieldVal === $val,
            'license'  => strcasecmp($fieldVal, $val) === 0 || stripos($fieldVal, $val) !== false,
            'category' => strcasecmp($fieldVal, $val) === 0,
            default    => stripos($fieldVal, $val) !== false,
        };
    }
}
