<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Infrastructure\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use JsonException;

/**
 * Atomic JSON snapshot disk cache for anonymous Storefront global navigation trees and layout positions.
 */
final class CmsGlobalsDiskCache
{
    /**
     * Reads a non-expired snapshot from `$diskCacheDir` if valid.
     *
     * @return array{
     *     expires_at: int,
     *     menus: array<string, array<int, array<string, mixed>>>,
     *     positions: array<string, string>
     * }|null
     */
    public static function read(string $key, ?string $diskCacheDir, int $now): ?array
    {
        $decoded = ($diskCacheDir !== null && $key !== '')
            ? self::decodeSnapshotFile(SafeStoragePathResolver::resolve($diskCacheDir, $key . '.json'))
            : null;
        if (
            !is_array($decoded)
            || !isset($decoded['expires_at'], $decoded['menus'], $decoded['positions'])
            || !is_int($decoded['expires_at'])
            || $decoded['expires_at'] < $now
            || !is_array($decoded['menus'])
            || !is_array($decoded['positions'])
        ) {
            return null;
        }

        /** @var array<string, array<int, array<string, mixed>>> $menus */
        $menus = $decoded['menus'];
        /** @var array<string, string> $positions */
        $positions = $decoded['positions'];

        return [
            'expires_at' => $decoded['expires_at'],
            'menus'      => $menus,
            'positions'  => $positions,
        ];
    }

    /**
     * Atomically writes a JSON snapshot into `$diskCacheDir` confined by `SafeStoragePathResolver`.
     *
     * @param array<string, array<int, array<string, mixed>>> $menus
     * @param array<string, string>                           $positions
     */
    public static function write(
        string $key,
        int $expiresAt,
        array $menus,
        array $positions,
        ?string $diskCacheDir,
    ): void {
        if ($diskCacheDir === null || $key === '') {
            return;
        }
        $dir = rtrim($diskCacheDir, '/\\');
        if (!SafeDirectory::ensureIfWritable($dir, 0750)) {
            return;
        }
        $target = SafeStoragePathResolver::resolveWritable($dir, $key . '.json');
        if ($target === null) {
            return;
        }
        $payload = json_encode(
            ['expires_at' => $expiresAt, 'menus' => $menus, 'positions' => $positions],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if (is_string($payload)) {
            SafeDirectory::writeFileAtomically($target, $payload, 0640, 0750);
        }
    }

    private static function decodeSnapshotFile(?string $file): mixed
    {
        $raw = ($file !== null && is_file($file)) ? file_get_contents($file) : false;
        if ($raw === false) {
            return null;
        }
        try {
            return json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }
}
