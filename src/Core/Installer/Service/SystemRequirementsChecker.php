<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Service evaluating host environment requirements prior to system installation.
 *
 * @package App\Core\Installer\Service
 */
final class SystemRequirementsChecker implements SystemRequirementsCheckerInterface
{
    /** @var list<string> Canonical required PHP runtime extensions. */
    public const array REQUIRED_EXTENSIONS = [
        'pdo_mysql',
        'zip',
        'mbstring',
        'intl',
        'curl',
        'json',
        'openssl',
        'fileinfo',
        'gd',
        'bcmath',
    ];

    /** @var list<string> Writable directories required inside standard and read_only container mounts. */
    private const array WRITABLE_DIRECTORIES = [
        'storage',
        'storage/cache',
        'storage/logs',
        'storage/uploads',
        'storage/temp',
        'storage/runtime',
        'config/settings',
    ];

    /** @var string Minimum supported PHP version. */
    private const string MIN_PHP_VERSION = '8.4.0';

    /** @var int Minimum required PHP memory limit in bytes (128 MiB). */
    private const int MIN_MEMORY_BYTES = 134_217_728;

    public function __construct(private readonly string $projectRoot)
    {
    }

    /**
     * Runs complete pre-flight check suite.
     *
     * @return array{
     *     passed: bool,
     *     php_version: string,
     *     extensions: list<string>,
     *     writable_dirs: list<string>,
     *     checks: array<string, array{status: bool, current: string, required: string}>
     * }
     */
    public function check(): array
    {
        $checks = [];
        $allPassed = true;

        $phpVersion = PHP_VERSION;
        $phpPassed = version_compare($phpVersion, self::MIN_PHP_VERSION, '>=');
        $checks['php_version'] = [
            'status' => $phpPassed,
            'current' => $phpVersion,
            'required' => '>=' . self::MIN_PHP_VERSION,
        ];
        if (!$phpPassed) {
            $allPassed = false;
        }

        $rawMemoryLimit = trim((string) ini_get('memory_limit'));
        $memoryBytes = self::parseMemoryBytes($rawMemoryLimit);
        $memoryPassed = $memoryBytes < 0 || $memoryBytes >= self::MIN_MEMORY_BYTES;
        $checks['memory_limit'] = [
            'status' => $memoryPassed,
            'current' => $rawMemoryLimit === '-1' ? 'Unlimited (-1)' : $rawMemoryLimit,
            'required' => '>=128M (512M recommended)',
        ];
        if (!$memoryPassed) {
            $allPassed = false;
        }

        foreach (self::REQUIRED_EXTENSIONS as $ext) {
            $isLoaded = extension_loaded($ext);
            $checks['ext_' . $ext] = [
                'status' => $isLoaded,
                'current' => $isLoaded ? 'Loaded' : 'Missing',
                'required' => 'Loaded',
            ];
            if (!$isLoaded) {
                $allPassed = false;
            }
        }

        foreach (self::WRITABLE_DIRECTORIES as $dir) {
            $isWritable = $this->ensureAndCheckWritable($this->projectRoot . '/' . $dir);
            $checks['dir_' . $dir] = [
                'status' => $isWritable,
                'current' => $isWritable ? 'Writable' : 'Read-only / Missing',
                'required' => 'Writable',
            ];
            if (!$isWritable) {
                $allPassed = false;
            }
        }

        return [
            'passed' => $allPassed,
            'php_version' => $phpVersion,
            'extensions' => self::REQUIRED_EXTENSIONS,
            'writable_dirs' => self::WRITABLE_DIRECTORIES,
            'checks' => $checks,
        ];
    }

    /**
     * Parses a php.ini memory shorthand value (e.g. '512M', '2G', '131072K', '-1') into bytes.
     */
    public static function parseMemoryBytes(string $raw): int
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || $trimmed === '-1') {
            return -1;
        }

        $unit = strtolower(substr($trimmed, -1));
        $number = (int) $trimmed;

        return match ($unit) {
            'g' => $number * 1_073_741_824,
            'm' => $number * 1_048_576,
            'k' => $number * 1_024,
            default => $number,
        };
    }

    private function ensureAndCheckWritable(string $fullPath): bool
    {
        if (!is_dir($fullPath)) {
            $parent = $this->findExistingParent($fullPath);
            if ($parent !== null && is_writable($parent)) {
                set_error_handler(static fn(): bool => true);
                try {
                    mkdir($fullPath, 0750, true);
                } finally {
                    restore_error_handler();
                }
            }
        }

        return is_dir($fullPath) && is_writable($fullPath);
    }

    private function findExistingParent(string $path): ?string
    {
        $cursor = dirname($path);
        while ($cursor !== '' && $cursor !== '.' && $cursor !== dirname($cursor)) {
            if (is_dir($cursor)) {
                return $cursor;
            }
            $cursor = dirname($cursor);
        }

        return is_dir($cursor) ? $cursor : null;
    }
}
