<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use App\Shared\Infrastructure\Filesystem\SafeFile;
use App\Shared\Infrastructure\Filesystem\SafeFilesystemException;

/**
 * Atomically persists compiled PHP metadata cache artifacts inside a sandboxed cache directory.
 *
 * Uses SafeStoragePathResolver containment, unique temporary files, atomic rename(),
 * and explicit error surfacing with zero error-suppression operators.
 */
final readonly class MetadataCacheFileWriter
{
    /**
     * Writes both flat and hierarchical compiled metadata PHP cache files atomically.
     *
     * @param string               $cacheDir Target cache directory root.
     * @param AppTier              $tier     Validated canonical application tier.
     * @param array<string, mixed> $data     Compiled metadata payload.
     * @return string Absolute canonical path to the flat compiled metadata cache file.
     * @throws SafeFilesystemException When directory preparation, path containment, write, or rename fails.
     */
    public function writeCompiledMetadata(string $cacheDir, AppTier $tier, array $data): string
    {
        SafeDirectory::ensure($cacheDir, 0755);

        $profile = $tier->value;
        $content = $this->renderPhpPayload($data);

        $flatRelative = 'metadata_' . $profile . '.php';
        $flatTarget = $this->writeAtomically($cacheDir, $flatRelative, $content);

        $hierarchicalRelative = $this->prepareHierarchicalRelativePath($cacheDir, $profile);
        $this->writeAtomically($cacheDir, $hierarchicalRelative, $content);

        return $flatTarget;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderPhpPayload(array $data): string
    {
        return "<?php\n\n"
            . "declare(strict_types=1);\n\n"
            . "/** @license For full copyright and license information, please see the LICENSE.md file. */\n\n"
            . "defined('AMMONLY_APP') || exit('Direct script access is forbidden.');\n\n"
            . 'return ' . var_export($data, true) . ";\n";
    }

    private function prepareHierarchicalRelativePath(string $cacheDir, string $profile): string
    {
        $normalizedDir = str_replace('\\', '/', rtrim($cacheDir, '/\\'));
        if (str_ends_with($normalizedDir, '/' . $profile)) {
            return 'compiled_metadata.php';
        }

        $subDir = rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . $profile;
        SafeDirectory::ensure($subDir, 0775);

        return $profile . '/compiled_metadata.php';
    }

    private function writeAtomically(string $baseDir, string $relativeTarget, string $content): string
    {
        $targetPath = SafeStoragePathResolver::resolveWritable($baseDir, $relativeTarget);
        if ($targetPath === null) {
            throw new SafeFilesystemException(
                sprintf('Refused unsafe metadata cache destination "%s".', $relativeTarget)
            );
        }

        $tempRelative = $relativeTarget . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $tempPath = SafeStoragePathResolver::resolveWritable($baseDir, $tempRelative);
        if ($tempPath === null) {
            throw new SafeFilesystemException(
                sprintf('Refused unsafe temporary metadata cache path for "%s".', $relativeTarget)
            );
        }

        $this->writeTempFile($tempPath, $content);
        $this->publishAtomically($tempPath, $targetPath);
        $this->invalidateOpcache($targetPath);

        return $targetPath;
    }

    private function writeTempFile(string $tempPath, string $content): void
    {
        try {
            SafeFile::write($tempPath, $content, LOCK_EX);
        } catch (SafeFilesystemException $e) {
            $this->cleanupTempFile($tempPath);
            throw $e;
        }
    }

    private function publishAtomically(string $tempPath, string $targetPath): void
    {
        $lastError = '';
        set_error_handler(static function (int $severity, string $message) use (&$lastError): bool {
            unset($severity);
            $lastError = $message;

            return true;
        });

        try {
            $renamed = rename($tempPath, $targetPath);
        } finally {
            restore_error_handler();
        }

        if (!$renamed) {
            $this->cleanupTempFile($tempPath);
            $detail = $lastError !== '' ? ': ' . $lastError : '';
            throw new SafeFilesystemException(
                sprintf('Failed to atomically publish metadata cache "%s"%s', basename($targetPath), $detail)
            );
        }
    }

    private function cleanupTempFile(string $tempPath): void
    {
        if (!is_file($tempPath) && !is_link($tempPath)) {
            return;
        }

        try {
            SafeFile::remove($tempPath);
        } catch (SafeFilesystemException $e) {
            error_log('[MetadataCacheFileWriter] Failed to remove temp file: ' . $e->getMessage());
        }
    }

    private function invalidateOpcache(string $filePath): void
    {
        $opcacheEnabled = filter_var((string) ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN);
        $opcacheCliEnabled = PHP_SAPI !== 'cli'
            || filter_var((string) ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOLEAN);
        if (function_exists('opcache_invalidate') && $opcacheEnabled && $opcacheCliEnabled) {
            opcache_invalidate($filePath, true);
        }
    }
}
