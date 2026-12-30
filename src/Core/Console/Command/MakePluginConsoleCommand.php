<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Scaffolds a clean independent Page Plugin package in `extensions/custom/overlay/Plugins/<Group>/<Plugin>/`.
 */
final class MakePluginConsoleCommand extends Command
{
    private const string COMMAND_NAME = 'make:plugin';
    private const string PASCAL_RE = '/\A[A-Z][A-Za-z0-9]{1,48}\z/';
    private const string SNAKE_RE = '/\A[a-z][a-z0-9_]{1,48}\z/';

    public function __construct(private readonly string $basePath)
    {
        parent::__construct(self::COMMAND_NAME);
    }

    /** {@inheritdoc} */
    protected function configure(): void
    {
        $this->setDescription('Scaffolds an independent custom Page Plugin in extensions/custom/overlay/Plugins/.')
            ->addArgument('group', InputArgument::REQUIRED, 'PascalCase plugin group (e.g. Commerce, Content, Shell)')
            ->addArgument('name', InputArgument::REQUIRED, 'PascalCase plugin folder name (e.g. RoiCalculator)')
            ->addOption('key', null, InputOption::VALUE_REQUIRED, 'Explicit snake_case plugin key')
            ->addOption('profiles', null, InputOption::VALUE_REQUIRED, 'Comma-separated tier profiles', 'cms')
            ->addOption('shortcode', null, InputOption::VALUE_NONE, 'Enable {{ plugin:<key> }} inline shortcode');
    }

    /** {@inheritdoc} */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $group = trim((string) $input->getArgument('group'));
        $name = trim((string) $input->getArgument('name'));
        if (preg_match(self::PASCAL_RE, $group) !== 1 || preg_match(self::PASCAL_RE, $name) !== 1) {
            $output->writeln('<error>Both <group> and <name> must be valid PascalCase identifiers.</error>');

            return Command::FAILURE;
        }

        $defaultKey = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
        $key = strtolower(trim((string) ($input->getOption('key') ?: $defaultKey)));
        $profiles = array_values(array_filter(array_map(
            static fn(string $p): string => strtolower(trim($p)),
            explode(',', (string) $input->getOption('profiles')),
        )));
        $targetDir = rtrim(str_replace('\\', '/', $this->basePath), '/')
            . "/extensions/custom/overlay/Plugins/{$group}/{$name}";

        if (preg_match(self::SNAKE_RE, $key) !== 1 || $profiles === [] || is_dir($targetDir)) {
            $output->writeln('<error>Invalid key/profiles or directory already exists: ' . $targetDir . '</error>');

            return Command::FAILURE;
        }

        $this->writePluginPackage($targetDir, $group, $name, $key, $profiles, (bool) $input->getOption('shortcode'));
        $output->writeln("<info>Scaffolded custom plugin '{$key}' at {$targetDir}</info>");

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $profiles
     */
    private function writePluginPackage(
        string $targetDir,
        string $group,
        string $name,
        string $key,
        array $profiles,
        bool $shortcode,
    ): void {
        mkdir($targetDir . '/Config', 0750, true);
        mkdir($targetDir . '/Presentation/Block', 0750, true);
        mkdir($targetDir . '/Resources/views', 0750, true);

        $blockShort = $name . 'PluginBlock';
        $namespace = "App\\Plugins\\{$group}\\{$name}\\Presentation\\Block";
        $profilesExport = "['" . implode("', '", $profiles) . "']";
        $scLine = $shortcode ? "    'shortcode'        => ['enabled' => true],\n" : '';
        $humanLabel = trim((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $name));

        file_put_contents(
            $targetDir . '/Config/plugin.php',
            "<?php\n\ndeclare(strict_types=1);\n\n"
            . "defined('AMMONLY_APP') || exit('Direct script access is forbidden.');\n\n"
            . "use {$namespace}\\{$blockShort};\n\n"
            . "return [\n"
            . "    'key'              => '{$key}',\n"
            . "    'origin'           => 'custom',\n"
            . "    'version'          => '1.0.0',\n"
            . "    'profiles'         => {$profilesExport},\n"
            . "    'group'            => '{$group}',\n"
            . "    'plugin_type'      => 'content',\n"
            . "    'editor_archetype' => 'dynamic_config',\n"
            . "    'label'            => '{$humanLabel}',\n"
            . "    'summary'          => 'Custom {$humanLabel} page plugin.',\n"
            . "    'icon'             => 'bi bi-puzzle',\n"
            . "    'block_class'      => {$blockShort}::class,\n"
            . $scLine
            . "    'variants'         => {$blockShort}::SUPPORTED_VARIANTS,\n"
            . "    'default_chrome'   => 'inherited',\n"
            . "    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],\n"
            . "    'parameters'       => [\n"
            . "        'heading' => ['uitype' => 1001, 'label' => 'Heading', 'default' => '', 'max_length' => 160],\n"
            . "    ],\n"
            . "];\n",
        );

        file_put_contents(
            $targetDir . "/Presentation/Block/{$blockShort}.php",
            "<?php\n\ndeclare(strict_types=1);\n\n"
            . "namespace {$namespace};\n\n"
            . "defined('AMMONLY_APP') || exit('Direct script access is forbidden.');\n\n"
            . "use App\\Core\\Layout\\Presentation\\Block\\AbstractConfigurablePluginBlock;\n\n"
            . "final readonly class {$blockShort} extends AbstractConfigurablePluginBlock\n{\n"
            . "    public const array SUPPORTED_VARIANTS = ['default', 'compact'];\n\n"
            . "    public function getLayoutVariants(): array\n    {\n"
            . "        return self::SUPPORTED_VARIANTS;\n    }\n\n"
            . "    /** @param array<string, mixed> \$options */\n"
            . "    public function render(array \$options = []): string\n    {\n"
            . "        \$heading = trim((string) (\$options['heading'] ?? \$options['title'] ?? '{$humanLabel}'));\n\n"
            . "        return \$this->renderPluginTemplate(\n"
            . "            '{$key}',\n"
            . "            [\n"
            . "                'variant' => \$this->resolveVariant(\$options),\n"
            . "                'heading' => \$heading,\n"
            . "            ],\n"
            . "            null,\n"
            . "            dirname(__DIR__, 2) . '/Resources/views',\n"
            . "        );\n    }\n}\n",
        );

        file_put_contents(
            $targetDir . '/Resources/views/default' . '.twig',
            "<section class=\"custom-plugin custom-plugin--{{ variant }}\">\n"
            . "    {% if heading != '' %}\n"
            . "        <h3>{{ heading }}</h3>\n"
            . "    {% endif %}\n"
            . "</section>\n",
        );
    }
}
