<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Infrastructure\Storage;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use App\Shared\Infrastructure\Filesystem\SafeFilesystemException;
use UnexpectedValueException;

/**
 * Private sandboxed storage manager for transient iCalendar (`.ics`) email attachments.
 *
 * Enforces `SafeStoragePathResolver` boundaries, symlink rejection, `0700` directory mode,
 * `0600` file permissions, and deterministic cleanup without error-suppression operators.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Infrastructure\Storage
 */
final readonly class CalendarIcsTempStorage
{
    private const int STALE_TTL_SECONDS = 900;

    private string $storageDir;

    public function __construct(?string $storageDir = null, ?string $tablePrefix = null)
    {
        $this->storageDir = ($storageDir !== null && trim($storageDir) !== '')
            ? $storageDir
            : $this->resolveDefaultStorageDir($tablePrefix);
    }

    public function getStorageDir(): string
    {
        return $this->storageDir;
    }

    /**
     * Writes an `.ics` payload into a uniquely named `0600` file inside the private storage directory.
     */
    public function write(int $calendarId, string $email, string $content): string
    {
        $icsDir = $this->ensurePrivateStorageDir($this->storageDir);
        $this->pruneStale($icsDir);

        $safePrefix = substr((string) preg_replace('/[^\w-]/', '_', $email), 0, 48);
        $fileName = sprintf('invite_%d_%s_%s.ics', $calendarId, $safePrefix, bin2hex(random_bytes(8)));
        $safePath = SafeStoragePathResolver::resolveWritable($icsDir, $fileName);
        if ($safePath === null) {
            error_log('CalendarIcsTempStorage: SafeStoragePathResolver rejected ICS target path.');
            throw new UnexpectedValueException('Unsafe iCalendar attachment destination.');
        }

        $handle = fopen($safePath, 'xb');
        if ($handle === false) {
            error_log('CalendarIcsTempStorage: Unable to allocate ICS attachment file: ' . $safePath);
            throw new UnexpectedValueException('Unable to allocate temporary iCalendar attachment file.');
        }

        $written = fwrite($handle, $content);
        $closed = fclose($handle);
        if ($written !== strlen($content) || !$closed) {
            $this->cleanup($safePath);
            error_log('CalendarIcsTempStorage: Incomplete ICS write for: ' . $safePath);
            throw new UnexpectedValueException('Unable to write temporary iCalendar attachment file.');
        }

        if (!chmod($safePath, 0600)) {
            error_log('CalendarIcsTempStorage: Failed to apply 0600 permissions on ICS file: ' . $safePath);
        }

        return $safePath;
    }

    /**
     * Removes a batch of temporary `.ics` files residing inside the sandboxed storage directory.
     *
     * @param list<string> $paths
     */
    public function cleanupMany(array $paths): void
    {
        foreach ($paths as $path) {
            $this->cleanup($path);
        }
    }

    /**
     * Removes a single temporary `.ics` file if and only if it resolves within the sandboxed directory.
     */
    public function cleanup(string $path): void
    {
        if ($path === '' || is_link($path) || !is_file($path)) {
            return;
        }
        $safePath = SafeStoragePathResolver::resolve($this->storageDir, basename($path));
        if ($safePath === null || realpath($path) !== $safePath) {
            return;
        }
        if (!unlink($safePath)) {
            error_log('CalendarIcsTempStorage: Failed to remove temporary ICS file: ' . $safePath);
        }
    }

    private function resolveDefaultStorageDir(?string $tablePrefix): string
    {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolvedPrefix) ?? (new TierPrefixResolver())->resolveTier();
        $projectRoot = dirname(__DIR__, 7);

        return (new TierStoragePathResolver())->getRuntimeCachePath($projectRoot, $tier) . '/calendar_ics';
    }

    private function ensurePrivateStorageDir(string $icsDir): string
    {
        if (is_link($icsDir) || (file_exists($icsDir) && !is_dir($icsDir))) {
            error_log('CalendarIcsTempStorage: Refusing unsafe ICS storage path: ' . $icsDir);
            throw new UnexpectedValueException('Invalid or symlinked iCalendar attachment storage directory.');
        }

        if (!is_dir($icsDir)) {
            try {
                SafeDirectory::ensure($icsDir, 0700);
            } catch (SafeFilesystemException $e) {
                error_log('CalendarIcsTempStorage: Failed to create ICS storage directory: ' . $e->getMessage());
                throw new UnexpectedValueException(
                    'Unable to create private iCalendar attachment storage directory.',
                    0,
                    $e
                );
            }
            if (!chmod($icsDir, 0700)) {
                error_log('CalendarIcsTempStorage: Failed to apply 0700 permissions on ICS storage dir: ' . $icsDir);
            }
        }

        clearstatcache(true, $icsDir);
        if (is_link($icsDir) || !is_dir($icsDir)) {
            throw new UnexpectedValueException('Invalid iCalendar attachment storage directory.');
        }

        return $icsDir;
    }

    private function pruneStale(string $storageDir): void
    {
        if (is_link($storageDir) || !is_dir($storageDir)) {
            return;
        }
        $files = glob(rtrim($storageDir, '/\\') . '/invite_*.ics');
        if (!is_array($files)) {
            return;
        }

        $cutoff = time() - self::STALE_TTL_SECONDS;
        foreach ($files as $file) {
            $safeFile = SafeStoragePathResolver::resolve($storageDir, basename($file));
            if ($safeFile === null) {
                continue;
            }
            $mtime = filemtime($safeFile);
            if ($mtime !== false && $mtime < $cutoff && !unlink($safeFile)) {
                error_log('CalendarIcsTempStorage: Failed to prune stale ICS file: ' . $safeFile);
            }
        }
    }
}
