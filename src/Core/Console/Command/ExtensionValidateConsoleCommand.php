<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Catalog\ExtensionApiMethodRegistrar;
use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;
use App\Core\Plugin\Application\Service\PluginManifestLoader;
use App\Core\Plugin\Domain\Exception\InvalidPluginManifestException;
use App\Core\Plugin\Domain\Model\PluginManifest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Validates `extensions/<slug>/` plugin, module, and OpenAPI manifests (`plugin.php`, `module.php`, `api.php`).
 */
final class ExtensionValidateConsoleCommand extends Command
{
    private const string COMMAND_NAME = 'extension:validate';

    public function __construct(private readonly string $basePath)
    {
        parent::__construct(self::COMMAND_NAME);
    }

    /** {@inheritdoc} */
    protected function configure(): void
    {
        $this->setDescription(
            'Validates custom and extension plugin.php, plugin.extend.php, module.php, and api.php manifests.',
        );
    }

    /** {@inheritdoc} */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        unset($input);
        $root = rtrim(str_replace('\\', '/', $this->basePath), '/');
        $extRoot = $root . ExtensionClassOverlayAutoloader::EXTENSIONS_SUBDIR;
        if (!is_dir($extRoot)) {
            $output->writeln('<info>No extensions/ directory present — 0 violations.</info>');

            return Command::SUCCESS;
        }
        if (is_link($extRoot)) {
            $output->writeln('<error>extensions/ root MUST NOT be a symlink.</error>');

            return Command::FAILURE;
        }
        ExtensionClassOverlayAutoloader::register($root);

        $errors = [
            ...$this->validatePluginManifests($extRoot),
            ...$this->validateModuleManifests($extRoot),
            ...$this->validateApiManifests($root),
        ];
        foreach ($errors as $err) {
            $output->writeln('<error>[FAIL] ' . $err . '</error>');
        }
        if ($errors === []) {
            $output->writeln('<info>Extension validation passed (0 violations).</info>');
        }

        return $errors === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /** @return list<string> */
    private function validatePluginManifests(string $extRoot): array
    {
        $loader = new PluginManifestLoader();
        $patterns = [
            $extRoot . '/*/overlay/Plugins/*/*/Config/plugin.php',
            $extRoot . '/*/Plugins/*/*/Config/plugin.php',
        ];
        $errors = [];
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                $defaultOrigin = str_contains(str_replace('\\', '/', $file), '/extensions/custom/')
                    ? PluginManifest::ORIGIN_CUSTOM
                    : PluginManifest::ORIGIN_EXTENSION;
                try {
                    $loader->loadFromFile($file, $defaultOrigin);
                } catch (InvalidPluginManifestException $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }

        return $errors;
    }

    /** @return list<string> */
    private function validateModuleManifests(string $extRoot): array
    {
        $patterns = [
            $extRoot . '/*/overlay/Modules/*/*/*/Config/module.php',
            $extRoot . '/*/Modules/*/*/*/Config/module.php',
        ];
        $errors = [];
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                $err = $this->checkSingleModuleManifest($file);
                if ($err !== null) {
                    $errors[] = $err;
                }
            }
        }

        return $errors;
    }

    private function checkSingleModuleManifest(string $file): ?string
    {
        if (is_link($file) || !is_file($file)) {
            return "{$file}: symlinks are forbidden.";
        }
        $data = (static fn(string $f): mixed => include $f)($file);
        $name = is_array($data) ? trim((string) ($data['name'] ?? '')) : '';
        $pack = is_array($data) ? trim((string) ($data['pack'] ?? '')) : '';
        $profiles = is_array($data) ? ($data['allowed_profiles'] ?? ($data['profiles'] ?? [])) : null;
        $isValid = is_array($data) && $name !== '' && $pack !== '' && is_array($profiles) && $profiles !== [];

        return $isValid
            ? null
            : "{$file}: custom module.php requires an array with non-empty 'name', 'pack', and 'allowed_profiles'.";
    }

    /** @return list<string> */
    private function validateApiManifests(string $root): array
    {
        $errors = [];
        foreach (ExtensionApiMethodRegistrar::collectExtensionApiFiles($root) as $apiFile) {
            $loaded = (static fn(string $f): mixed => include $f)($apiFile);
            if (!is_array($loaded)) {
                $errors[] = "{$apiFile}: api.php must return a list of endpoint definitions.";
                continue;
            }
            foreach ($loaded as $idx => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $path = trim((string) ($entry['route_pattern'] ?? $entry['path'] ?? ''));
                $tiers = $entry['allowed_tiers'] ?? ($entry['profiles'] ?? null);
                if (!str_starts_with($path, '/api/v1/') || !is_array($tiers) || $tiers === []) {
                    $errors[] = "{$apiFile}[{$idx}]: requires '/api/v1/*' route_pattern and non-empty allowed_tiers.";
                }
            }
        }

        return $errors;
    }
}
