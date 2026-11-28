<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Cache Clear Console Command.
 *
 * Clears runtime metadata cache, translation file cache, and compiled Twig
 * template cache. Also invalidates OPcache entries for cleared translation files.
 *
 * @package App\Core\Console\Command
 */
final class CacheClearCommand extends Command
{
    /** @var string Command name identifier. */
    private const string COMMAND_NAME = 'cache:clear';

    /**
     * CacheClearCommand constructor.
     *
     * @param string $basePath Base application directory.
     */
    public function __construct(private readonly string $basePath)
    {
        parent::__construct(self::COMMAND_NAME);
    }

    /** {@inheritdoc} */
    protected function configure(): void
    {
        $this->setDescription('Clears runtime metadata, translations, Twig template and file caches.');
    }

    /** {@inheritdoc} */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $cleared = 0;
        $cleared += $this->clearDirectory($this->basePath . '/storage/runtime/cache', $output, 'runtime', true);
        $transDir = $this->basePath . '/storage/cache/translations';
        $cleared += $this->clearDirectory($transDir, $output, 'translations', true);
        $cleared += $this->clearDirectory($this->basePath . '/storage/cache/twig', $output, 'twig', true);

        $output->writeln(sprintf('<info>Cache cleared: %d files removed across all cache stores.</info>', $cleared));
        return Command::SUCCESS;
    }

    /**
     * Clears all files in a given cache directory without Alpine/musl-incompatible GLOB_BRACE.
     *
     * @param string          $directory   Absolute path to cache directory.
     * @param OutputInterface $output      Console output instance.
     * @param string          $label       Human-readable label for output messages.
     * @param bool            $recursive   Whether to delete recursively (for Twig sub-dirs).
     * @return int Number of files removed.
     */
    private function clearDirectory(
        string $directory,
        OutputInterface $output,
        string $label,
        bool $recursive = false
    ): int {
        if (!is_dir($directory)) {
            $output->writeln(sprintf('<comment>%s cache directory not found, skipping.</comment>', ucfirst($label)));
            return 0;
        }

        $count = 0;
        $entries = $recursive
            ? new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            )
            : new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);

        /** @var SplFileInfo $entry */
        foreach ($entries as $entry) {
            $count += $this->removeCacheEntry($entry, $recursive);
        }

        $output->writeln(sprintf('<info>%s cache cleared: %d files removed.</info>', ucfirst($label), $count));
        return $count;
    }

    private function removeCacheEntry(SplFileInfo $entry, bool $recursive): int
    {
        $filePath = $entry->getPathname();
        $removed = 0;
        if ($entry->isLink()) {
            $removed = $this->removeSymlinkQuietly($filePath) ? 1 : 0;
        } elseif ($entry->isFile() && $this->runQuietly(static fn(): bool => unlink($filePath))) {
            $removed = 1;
            if (function_exists('opcache_invalidate')) {
                $this->runQuietly(static fn(): bool => opcache_invalidate($filePath, true));
            }
        } elseif ($recursive && $entry->isDir()) {
            $this->runQuietly(static fn(): bool => rmdir($filePath));
        }

        return $removed;
    }

    private function removeSymlinkQuietly(string $path): bool
    {
        return $this->runQuietly(static fn(): bool => unlink($path))
            || $this->runQuietly(static fn(): bool => rmdir($path));
    }

    /**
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
