<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Model\ImportMappingConfig;
use App\Core\DataExchange\Domain\Model\ImportResultDto;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Service contract orchestrating multi-step tabular data imports.
 *
 * @package App\Core\DataExchange\Application\Service
 */
interface DataImportServiceInterface
{
    /**
     * Analyzes an uploaded file, extracts header metadata, sample rows, and suggests field mappings.
     *
     * @param string                 $filePath   Absolute path to uploaded spreadsheet file.
     * @param string                 $moduleName Target module machine name.
     * @param PermissionContext|null $context    Optional caller security context for writable field filtering.
     * @return array{
     *     file_headers: list<string>,
     *     sample_rows: list<array<string, string>>,
     *     module_fields: list<array{key: string, label: string, uitype: string, is_mandatory: bool, is_unique: bool}>,
     *     suggested_mapping: array<string, string>
     * }
     */
    public function analyzeFile(string $filePath, string $moduleName, ?PermissionContext $context = null): array;

    /**
     * Executes data import streaming with strict UiType validation and deduplication strategies.
     *
     * @param string                         $moduleName  Target module machine name.
     * @param string                         $filePath    Path to source tabular file.
     * @param ImportMappingConfig            $config      Import configuration and column mapping rules.
     * @param PermissionContext              $context     User security context.
     * @param (callable(int, int):void)|null $onProgress  Optional progress callback ($processed, $totalEstimate).
     * @return ImportResultDto Summary metrics and row error details.
     */
    public function executeImport(
        string $moduleName,
        string $filePath,
        ImportMappingConfig $config,
        PermissionContext $context,
        ?callable $onProgress = null
    ): ImportResultDto;
}
