<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Scaffolds a 3-level custom domain module in `extensions/custom/overlay/Modules/<Tier>/<Pack>/<Module>/`.
 */
final class MakeModuleConsoleCommand extends Command
{
    private const string COMMAND_NAME = 'make:module';
    private const string PASCAL_RE = '/\A[A-Z][A-Za-z0-9]{1,48}\z/';

    public function __construct(private readonly string $basePath)
    {
        parent::__construct(self::COMMAND_NAME);
    }

    /** {@inheritdoc} */
    protected function configure(): void
    {
        $this->setDescription('Scaffolds a custom 3-level module in extensions/custom/overlay/Modules/.')
            ->addArgument('tier', InputArgument::REQUIRED, 'Target tier slug (e.g. workspace, cms, panel)')
            ->addArgument('pack', InputArgument::REQUIRED, 'PascalCase module pack (e.g. Sales, Desk, Ecommerce)')
            ->addArgument('module', InputArgument::REQUIRED, 'PascalCase module name (e.g. Warranties)');
    }

    /** {@inheritdoc} */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tierSlug = strtolower(trim((string) $input->getArgument('tier')));
        $pack = trim((string) $input->getArgument('pack'));
        $modPascal = trim((string) $input->getArgument('module'));
        $tierObj = AppTier::tryFromProfile($tierSlug);

        $validNames = preg_match(self::PASCAL_RE, $pack) === 1
            && preg_match(self::PASCAL_RE, $modPascal) === 1;
        if ($tierObj === null || !$validNames) {
            $output->writeln('<error>Invalid tier slug or non-PascalCase <pack>/<module> name.</error>');

            return Command::FAILURE;
        }

        $tierFolder = ucfirst($tierObj->value);
        $targetDir = rtrim(str_replace('\\', '/', $this->basePath), '/')
            . "/extensions/custom/overlay/Modules/{$tierFolder}/{$pack}/{$modPascal}";
        if (is_dir($targetDir)) {
            $output->writeln('<error>Module directory already exists: ' . $targetDir . '</error>');

            return Command::FAILURE;
        }

        $this->writeModulePackage($targetDir, $tierObj, $pack, $modPascal);
        $output->writeln("<info>Scaffolded custom module '{$modPascal}' at {$targetDir}</info>");

        return Command::SUCCESS;
    }

    private function writeModulePackage(
        string $targetDir,
        AppTier $tier,
        string $pack,
        string $modPascal,
    ): void {
        mkdir($targetDir . '/Config', 0750, true);
        mkdir($targetDir . '/Infrastructure/Sql', 0750, true);

        $modKey = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $modPascal));
        $routeSlug = str_replace('_', '-', $modKey);
        $humanLabel = trim((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $modPascal));
        $tableName = $tier->moduleTable($modKey);
        $alias = substr((string) preg_replace('/[^a-z]/', '', $modKey), 0, 4) ?: 'cmod';

        file_put_contents(
            $targetDir . '/Config/module.php',
            "<?php\n\ndeclare(strict_types=1);\n\n"
            . "defined('AMMONLY_APP') || exit('Direct script access is forbidden.');\n\n"
            . "return [\n"
            . "    'name'             => '{$modKey}',\n"
            . "    'origin'           => 'custom',\n"
            . "    'label'            => '{$humanLabel}',\n"
            . "    'type'             => 'crud',\n"
            . "    'version'          => '1.0.0',\n"
            . "    'tier'             => '{$tier->value}',\n"
            . "    'pack'             => '{$pack}',\n"
            . "    'allowed_profiles' => ['{$tier->value}'],\n"
            . "    'table_name'       => '{$tableName}',\n"
            . "    'table_alias'      => '{$alias}',\n"
            . "    'route_url'        => '/{$routeSlug}',\n"
            . "    'api_endpoint'     => '/api/v1/engine/{$modKey}/list',\n"
            . "    'icon_class'       => 'bi bi-box',\n"
            . "    'description'      => 'Custom {$humanLabel} module',\n"
            . "    'dependencies'     => [],\n"
            . "    'permissions'      => [\n"
            . "        'access' => 'Access {$humanLabel}',\n"
            . "        'create' => 'Create {$humanLabel}',\n"
            . "        'edit'   => 'Edit {$humanLabel}',\n"
            . "        'delete' => 'Delete {$humanLabel}',\n"
            . "    ],\n"
            . "    'assets'           => [],\n"
            . "    'settings'         => [],\n"
            . "    'cron'             => [],\n"
            . "];\n",
        );

        file_put_contents(
            $targetDir . '/Infrastructure/Sql/01_schema.sql',
            "CREATE TABLE IF NOT EXISTS `{$tableName}` (\n"
            . "    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,\n"
            . "    `name` VARCHAR(191) NOT NULL,\n"
            . "    `company_id` INT UNSIGNED DEFAULT NULL,\n"
            . "    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,\n"
            . "    `owner` INT UNSIGNED DEFAULT 1,\n"
            . "    `created_by` INT UNSIGNED DEFAULT 1,\n"
            . "    `updated_by` INT UNSIGNED DEFAULT NULL,\n"
            . "    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
            . "    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n"
            . "    KEY `idx_{$modKey}_access_owner` (`special_access`, `owner`),\n"
            . "    KEY `idx_{$modKey}_company` (`company_id`, `special_access`)\n"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n",
        );

        file_put_contents(
            $targetDir . '/Infrastructure/Sql/05_modules.sql',
            "INSERT INTO `{$tier->prefix()}core_module_records`\n"
            . "(`name`, `label`, `table_name`, `table_alias`, `route_url`, `icon_class`, `origin`, `special_access`)\n"
            . "VALUES ('{$modKey}', '{$humanLabel}', '{$tableName}', '{$alias}',\n"
            . "        '/{$routeSlug}', 'bi bi-box', 'custom', 1)\n"
            . "ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `route_url` = VALUES(`route_url`);\n",
        );

        file_put_contents(
            $targetDir . '/Infrastructure/Sql/06_menu.sql',
            "-- Pack-independent navigation entries for custom module '{$modKey}' (origin = 'custom').\n",
        );
    }
}
