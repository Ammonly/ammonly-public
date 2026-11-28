<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Model\ExportConfigDto;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Optional adapter allowing specialized modules to export/import rich declarative JSON/XML packages via CRUD Exchange.
 */
interface ModulePackageExportProviderInterface
{
    /**
     * Returns true when this provider handles declarative package export/import for the given module and format.
     */
    public function supports(string $moduleName, string $format): bool;

    /**
     * Writes the declarative package file to `$outputPath` and returns download metadata.
     *
     * @return array{file_name: string, mime_type: string, total_rows: int}
     */
    public function exportPackage(
        string $moduleName,
        ExportConfigDto $config,
        PermissionContext $context,
        string $outputPath
    ): array;

    /**
     * Parses a declarative package payload into normalized flat associative rows for CRUD import, or null if tabular.
     *
     * @return list<array<string, string>>|null
     */
    public function tryParseImportRows(string $moduleName, string $rawContent, string $format): ?array;
}
