<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Model\MigrationPreflightReportDto;
use App\Core\DataExchange\Domain\Model\MigrationRunContextDto;
use App\Core\DataExchange\Domain\Model\MigrationVerifyReportDto;
use App\Core\DataExchange\Domain\Repository\ExternalIdMapRepositoryInterface;

/**
 * Vendor-neutral contract implemented by workspace extensions to plug an external source migration
 * pipeline into `php bin/yii data:migrate`.
 */
interface ExternalMigrationPluginInterface
{
    /**
     * Canonical lowercase identifier of the external source system.
     */
    public function getSourceSystemKey(): string;

    /**
     * Runs read-only source connectivity, permissions, and schema drift preflight diagnostics.
     */
    public function preflight(MigrationRunContextDto $context): MigrationPreflightReportDto;

    /**
     * Returns all migration steps belonging to this source pipeline.
     *
     * @return list<ExternalMigrationStepInterface>
     */
    public function getSteps(): array;

    /**
     * Reconciles migrated target records and external ID mappings against the source dataset.
     */
    public function verify(
        MigrationRunContextDto $context,
        ExternalIdMapRepositoryInterface $idMap,
    ): MigrationVerifyReportDto;
}
