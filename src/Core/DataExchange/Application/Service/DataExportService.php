<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\MultiDbRouter;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\DataExchange\Application\Security\DataExchangeCapabilityPolicy;
use App\Core\DataExchange\Domain\Contract\ModulePackageExportProviderInterface;
use App\Core\DataExchange\Domain\Model\ExportConfigDto;
use App\Core\DataExchange\Infrastructure\Writer\CsvTabularStreamWriter;
use App\Core\DataExchange\Infrastructure\Writer\JsonTabularStreamWriter;
use App\Core\DataExchange\Infrastructure\Writer\TabularStreamWriterInterface;
use App\Core\DataExchange\Infrastructure\Writer\XlsxTabularStreamWriter;
use App\Core\DataExchange\Infrastructure\Writer\XmlTabularStreamWriter;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PolymorphicRelationLabelResolver;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalRecordEnricher;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;
use App\Core\Memory\Application\Service\RuntimeMemoryCleaner;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Memory-efficient streaming export of module records with mandatory CBAC field/action checks
 * and sandboxed export storage under `storage/runtime/exports`.
 *
 * @package App\Core\DataExchange\Application\Service
 */
final class DataExportService implements DataExportServiceInterface
{
    private const int CHUNK_SIZE = 250;
    private const string ERR_EXPORT_PERMISSION = 'User does not have export permission for this module.';

    private readonly PermissionGuard $guard;
    private readonly ExportStorageManager $storageManager;

    /** @param list<ModulePackageExportProviderInterface> $packageProviders */
    public function __construct(
        private readonly UniversalCrudService $crudService,
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
        ?PermissionGuard $guard = null,
        private readonly array $packageProviders = [],
        ?ExportStorageManager $storageManager = null
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        SqlIdentifierValidator::assertIdentifier($rawPrefix);
        $this->guard = $guard ?? $this->crudService->getPermissionGuard();
        $this->storageManager = $storageManager ?? new ExportStorageManager();
    }

    public function hasPackageExport(string $moduleName): bool
    {
        return $this->findPackageProvider($moduleName, 'json') !== null;
    }

    /** {@inheritdoc} */
    public function export(
        string $moduleName,
        ExportConfigDto $config,
        PermissionContext $context,
        ?GridRequest $gridRequest = null
    ): array {
        $metaRepo = $this->crudService->getMetadataRepository();
        $module = $metaRepo->findModule($moduleName);
        $this->verifyExportPermission($moduleName, $context);

        $outputPath = $this->storageManager->allocateExportFilePath($moduleName, $config->format, $context);
        $pkgProvider = $this->findPackageProvider($moduleName, $config->format);
        if ($pkgProvider !== null) {
            return $this->exportPackageResult($pkgProvider, $moduleName, $config, $context, $outputPath);
        }

        $exportFields = $this->resolveExportFields(
            $metaRepo->findFields($module->id),
            $config->selectedColumns,
            $moduleName,
            $context
        );
        $writer = $this->createWriter($config, $outputPath);

        try {
            $writer->writeHeaders(array_map(static fn(FieldMetadata $f): string => $f->label, $exportFields));
            $pkKey = $module->primaryKey !== '' ? $module->primaryKey : 'id';
            $totalRows = MultiDbRouter::withStatementTimeoutDisabled(
                $this->pdo,
                fn(): int => $this->streamRecords(
                    $moduleName, $pkKey, $exportFields, $config, $context, $gridRequest, $writer
                )
            );
        } catch (Exception $e) {
            $writer->close();
            $this->storageManager->deleteExportFile($outputPath);
            throw $e;
        }
        $writer->close();

        return [
            'file_path'  => $outputPath,
            'file_name'  => sprintf('%s_export_%s.%s', $moduleName, date('Y-m-d_His'), $writer->getFileExtension()),
            'mime_type'  => $writer->getMimeType(),
            'total_rows' => $totalRows,
            'size_bytes' => is_file($outputPath) ? (int) filesize($outputPath) : 0,
        ];
    }

    /**
     * @return array{file_path: string, file_name: string, mime_type: string, total_rows: int, size_bytes: int}
     */
    private function exportPackageResult(
        ModulePackageExportProviderInterface $provider,
        string $moduleName,
        ExportConfigDto $config,
        PermissionContext $context,
        string $outputPath
    ): array {
        try {
            $pkg = MultiDbRouter::withStatementTimeoutDisabled(
                $this->pdo,
                static fn(): array => $provider->exportPackage($moduleName, $config, $context, $outputPath)
            );
        } catch (Exception $e) {
            $this->storageManager->deleteExportFile($outputPath);
            throw $e;
        }

        return [
            'file_path'  => $outputPath,
            'file_name'  => $pkg['file_name'],
            'mime_type'  => $pkg['mime_type'],
            'total_rows' => $pkg['total_rows'],
            'size_bytes' => is_file($outputPath) ? (int) filesize($outputPath) : 0,
        ];
    }

    private function findPackageProvider(string $moduleName, string $format): ?ModulePackageExportProviderInterface
    {
        foreach ($this->packageProviders as $provider) {
            if ($provider->supports($moduleName, $format)) {
                return $provider;
            }
        }

        return null;
    }

    private function verifyExportPermission(string $moduleName, PermissionContext $context): void
    {
        if (!DataExchangeCapabilityPolicy::canExport($this->guard, $context, $moduleName, false)) {
            throw new PermissionDeniedException(self::ERR_EXPORT_PERMISSION);
        }
        DataExchangeCapabilityPolicy::assertExportMfaStepUp($this->guard, $context, $moduleName);
    }

    /**
     * @param list<FieldMetadata> $allFields
     * @param list<string>        $requestedFieldKeys
     * @return list<FieldMetadata>
     */
    private function resolveExportFields(
        array $allFields,
        array $requestedFieldKeys,
        string $moduleName,
        PermissionContext $context
    ): array {
        $readableFields = array_filter(
            $allFields,
            fn(FieldMetadata $f): bool => $this->guard->canField($context, $moduleName, $f->fieldKey, 'read')
        );
        if ($requestedFieldKeys !== []) {
            $lookup = array_flip($requestedFieldKeys);

            return array_values(array_filter(
                $readableFields,
                static fn(FieldMetadata $f): bool => isset($lookup[$f->fieldKey])
            ));
        }

        return array_values(array_filter($readableFields, static fn(FieldMetadata $f): bool => !$f->isSystem));
    }

    private function createWriter(ExportConfigDto $config, string $outputPath): TabularStreamWriterInterface
    {
        return match ($config->format) {
            'xlsx'  => new XlsxTabularStreamWriter($outputPath),
            'csv'   => new CsvTabularStreamWriter($outputPath, $config->csvDelimiter, $config->includeBom),
            'json'  => new JsonTabularStreamWriter($outputPath),
            'xml'   => new XmlTabularStreamWriter($outputPath),
            default => throw new InvalidArgumentException("Unsupported export format: {$config->format}"),
        };
    }

    private function assertFilteredScopeCriteria(ExportConfigDto $config, GridRequest $req): void
    {
        if ($config->scope === ExportConfigDto::SCOPE_FILTERED && $req->filters === [] && $config->filterId === null) {
            throw new InvalidArgumentException('Filtered export requires either filters or filter_id.');
        }
    }

    /** @param list<FieldMetadata> $exportFields */
    private function streamRecords(
        string $moduleName,
        string $primaryKey,
        array $exportFields,
        ExportConfigDto $config,
        PermissionContext $context,
        ?GridRequest $gridRequest,
        TabularStreamWriterInterface $writer
    ): int {
        if ($config->scope === 'selected') {
            return $config->recordIds === []
                ? 0
                : $this->streamSelectedRecords($moduleName, $exportFields, $config->recordIds, $context, $writer);
        }

        $req = $gridRequest ?? new GridRequest(limit: self::CHUNK_SIZE, filters: $config->filters);
        $this->assertFilteredScopeCriteria($config, $req);
        $baseFilters = $this->buildBaseExportFilters($config, $req, $exportFields);
        $useKeysetCursor = $this->shouldUseKeysetCursor($config, $req, $primaryKey);
        $totalWritten = 0;
        $page = 1;
        $lastCursorId = 0;

        while (true) {
            $pageReq = $this->buildChunkGridRequest(
                $req, $primaryKey, $baseFilters, $useKeysetCursor, $page, $lastCursorId
            );
            $result = $this->crudService->list($moduleName, $pageReq, $context, $config->filterId);
            $rows = $result->rows;
            $totalPages = $result->totalPages;
            unset($result, $pageReq);
            if ($rows === []) {
                break;
            }

            $chunkCount = count($rows);
            $maxRowId = $this->writeChunkRows($rows, $primaryKey, $lastCursorId, $exportFields, $writer);
            $totalWritten += $chunkCount;
            unset($rows);
            $this->reclaimChunkMemory();

            if ($useKeysetCursor) {
                if ($chunkCount < self::CHUNK_SIZE || $maxRowId <= $lastCursorId) {
                    break;
                }
                $lastCursorId = $maxRowId;
                continue;
            }
            if ($page >= $totalPages) {
                break;
            }
            $page++;
        }

        return $totalWritten;
    }

    private function shouldUseKeysetCursor(ExportConfigDto $config, GridRequest $req, string $primaryKey): bool
    {
        return $config->scope === 'all'
            || !$req->hasExplicitSort
            || ($req->sortColumn === $primaryKey && strtoupper($req->sortDirection) === 'ASC');
    }

    /**
     * @param list<FieldMetadata> $exportFields
     * @return array<string, mixed>
     */
    private function buildBaseExportFilters(ExportConfigDto $config, GridRequest $req, array $exportFields): array
    {
        $exportKeys = implode(',', array_map(static fn(FieldMetadata $f): string => $f->fieldKey, $exportFields));
        $baseFilters = $config->scope === 'filtered' ? $req->filters : [];
        if ($exportKeys !== '') {
            $baseFilters['_export_columns'] = $exportKeys;
        }

        return $baseFilters;
    }

    /** @param array<string, mixed> $baseFilters */
    private function buildChunkGridRequest(
        GridRequest $req, string $primaryKey, array $baseFilters, bool $useKeysetCursor, int $page, int $lastCursorId
    ): GridRequest {
        $filters = $baseFilters;
        if ($useKeysetCursor && $lastCursorId > 0) {
            $filters['_after_id'] = (string) $lastCursorId;
        }

        return new GridRequest(
            page: $useKeysetCursor ? 1 : $page,
            limit: self::CHUNK_SIZE,
            sortColumn: $useKeysetCursor ? $primaryKey : $req->sortColumn,
            sortDirection: $useKeysetCursor ? 'ASC' : $req->sortDirection,
            filters: $filters,
            hasExplicitSort: $useKeysetCursor || $req->hasExplicitSort,
            hasExplicitDirection: $useKeysetCursor || $req->hasExplicitDirection,
            recordStatus: $req->recordStatus,
            specialAccess: $req->specialAccess,
            level: $req->level
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $exportFields
     */
    private function writeChunkRows(
        array $rows, string $primaryKey, int $lastCursorId, array $exportFields, TabularStreamWriterInterface $writer
    ): int {
        $maxRowId = $lastCursorId;
        foreach ($rows as $row) {
            $rowId = isset($row[$primaryKey]) ? (int) $row[$primaryKey] : (int) ($row['id'] ?? 0);
            if ($rowId > $maxRowId) {
                $maxRowId = $rowId;
            }
            $writer->writeRow($this->formatExportRow($row, $exportFields));
        }

        return $maxRowId;
    }

    /**
     * @param list<FieldMetadata> $exportFields
     * @param list<int>           $selectedIds
     */
    private function streamSelectedRecords(
        string $moduleName,
        array $exportFields,
        array $selectedIds,
        PermissionContext $context,
        TabularStreamWriterInterface $writer
    ): int {
        $written = 0;
        $exportKeys = implode(',', array_map(static fn(FieldMetadata $f): string => $f->fieldKey, $exportFields));

        foreach (array_chunk($selectedIds, self::CHUNK_SIZE) as $chunkIds) {
            $filters = ['id' => implode(',', $chunkIds)];
            if ($exportKeys !== '') {
                $filters['_export_columns'] = $exportKeys;
            }
            $chunkReq = new GridRequest(limit: count($chunkIds), filters: $filters);
            $result = $this->crudService->list($moduleName, $chunkReq, $context);
            $rows = $result->rows;
            unset($result, $chunkReq);

            foreach ($rows as $row) {
                $writer->writeRow($this->formatExportRow($row, $exportFields));
                $written++;
            }
            unset($rows);
            $this->reclaimChunkMemory();
        }

        return $written;
    }

    private function reclaimChunkMemory(): void
    {
        UniversalRecordEnricher::clearRelationLabelCache();
        PolymorphicRelationLabelResolver::clearCache();
        RuntimeMemoryCleaner::reclaimUnusedHeap();
    }

    /**
     * @param array<string, mixed> $row
     * @param list<FieldMetadata>  $fields
     * @return list<string>
     */
    private function formatExportRow(array $row, array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            $raw = $row[$field->fieldKey] ?? null;
            if (is_scalar($raw)) {
                $values[] = (string) $raw;
            } else {
                $values[] = $raw === null ? '' : (string) json_encode($raw);
            }
        }

        return $values;
    }
}
