<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\TierInstallDefinition;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstanceConfigTemplateRenderer;

/**
 * Generates documented `config/settings/database.php` PHP file contents for active installation persistence.
 *
 * @package App\Core\Installer\Service
 */
class InstallerConfigFileGenerator
{
    public function __construct(
        private readonly InstanceConfigTemplateRenderer $renderer = new InstanceConfigTemplateRenderer()
    ) {
    }

    /**
     * Generates documented PHP database configuration file content string.
     *
     * @param array<string, mixed>                 $dbConfig        Database connection parameters.
     * @param array<string, mixed>                 $userOptions     Resolved user options (unused in config file).
     * @param string                               $profile         Active installation profile.
     * @param string                               $defaultMailPass Unused legacy parameter preserved for BC.
     * @param array<string, TierInstallDefinition> $tierDefinitions Optional tier definitions.
     * @return string Valid PHP configuration file code.
     */
    public function generate(
        array $dbConfig,
        array $userOptions,
        string $profile,
        string $defaultMailPass = '',
        array $tierDefinitions = []
    ): string {
        unset($userOptions, $defaultMailPass, $tierDefinitions);
        $normalized = [
            'host' => (string) ($dbConfig['host'] ?? '127.0.0.1'),
            'port' => (int) ($dbConfig['port'] ?? 3306),
            'dbname' => (string) ($dbConfig['dbname'] ?? 'ammonly_dev'),
            'username' => (string) ($dbConfig['username'] ?? 'root'),
            'password' => (string) ($dbConfig['password'] ?? ''),
            'charset' => (string) ($dbConfig['charset'] ?? 'utf8mb4'),
            'table_prefix' => (string) ($dbConfig['table_prefix'] ?? AppTier::fromProfile($profile)->prefix()),
        ];

        /** @var array<string, array<string, mixed>> $tiers */
        $tiers = is_array($dbConfig['tiers'] ?? null) ? $dbConfig['tiers'] : [];

        return $this->renderer->renderDatabaseConfig($normalized, $tiers);
    }
}
