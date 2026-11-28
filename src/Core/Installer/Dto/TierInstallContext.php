<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\InstallerLogger;
use App\Core\Installer\Service\SqlDatasetImporter;

/**
 * Context object bundling runtime parameters for single-tier installation execution.
 *
 * @package App\Core\Installer\Dto
 */
final readonly class TierInstallContext
{
    /**
     * @param array<string, mixed> $options CLI input options.
     * @param array<string, mixed> $config Global system config.
     * @param array<string, mixed> $dbConfig Database connection parameters.
     * @param array<string, TierInstallDefinition> $allTierDefs All discovered tiers.
     * @param SqlDatasetImporter $datasetImporter Dataset migration service.
     * @param InstallerLogger $logger Diagnostic logger.
     * @param string $sharedApiToken Cluster shared API token.
     */
    public function __construct(
        public array $options,
        public array $config,
        public array $dbConfig,
        public array $allTierDefs,
        public SqlDatasetImporter $datasetImporter,
        public InstallerLogger $logger,
        public string $sharedApiToken
    ) {
    }
}
