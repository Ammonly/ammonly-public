<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\MultiDbRouter;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Transaction\SqlTransactionManager;
use App\Core\DataExchange\Application\Security\DataExchangeCapabilityPolicy;
use App\Core\DataExchange\Domain\Contract\ModulePackageExportProviderInterface;
use App\Core\DataExchange\Domain\Model\ImportMappingConfig;
use App\Core\DataExchange\Domain\Model\ImportResultDto;
use App\Core\DataExchange\Domain\Service\ImportRowNormalizer;
use App\Core\DataExchange\Infrastructure\Persistence\SqlImportDeduplicationLookup;
use App\Core\DataExchange\Infrastructure\Reader\CsvTabularStreamReader;
use App\Core\DataExchange\Infrastructure\Reader\JsonXmlTabularStreamReader;
use App\Core\DataExchange\Infrastructure\Reader\TabularStreamReaderInterface;
use App\Core\DataExchange\Infrastructure\Reader\XlsxTabularStreamReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\NestedSetBatchDeferralContext;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Memory\Application\Service\RuntimeMemoryCleaner;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use DomainException;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Application service orchestrating chunked, bounded-memory tabular data imports with mandatory CBAC checks.
 *
 * @package App\Core\DataExchange\Application\Service
 */
final class DataImportService implements DataImportServiceInterface
{
    public const int MAX_SYNC_ROWS = 10000;
    public const int MAX_BACKGROUND_ROWS = 50000;

    private const int IMPORT_CHUNK_SIZE = 500;
    private const int MAX_COLLECTED_ERRORS = 500;
    private const string ERR_IMPORT_PERMISSION = 'User does not have import permission for this module.';

    private readonly ImportRowNormalizer $rowNormalizer;
    private readonly PermissionGuard $guard;
    private readonly SqlImportDeduplicationLookup $dedupLookup;

    /** @param list<ModulePackageExportProviderInterface> $packageProviders */
    public function __construct(
        private readonly UniversalCrudService $crudService,
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
        ?PermissionGuard $guard = null,
        private readonly int $maxSyncRows = self::MAX_SYNC_ROWS,
        private readonly int $maxBackgroundRows = self::MAX_BACKGROUND_ROWS,
        private readonly array $packageProviders = [],
        ?ImportRowNormalizer $rowNormalizer = null,
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $validatedPrefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
        $this->guard = $guard ?? $this->crudService->getPermissionGuard();
        $this->rowNormalizer = $rowNormalizer ?? new ImportRowNormalizer();
        $this->dedupLookup = new SqlImportDeduplicationLookup($this->pdo, $validatedPrefix, $this->guard);
    }

    /** {@inheritdoc} */
    public function analyzeFile(
        string $filePath,
        string $moduleName,
        ?PermissionContext $context = null
    ): array {
        if ($context === null) {
            throw new PermissionDeniedException(self::ERR_IMPORT_PERMISSION);
        }

        $metaRepo = $this->crudService->getMetadataRepository();
        $module = $metaRepo->findModule($moduleName);
        $this->verifyImportPermission($moduleName, $context);

        $reader = $this->resolveReader($filePath, $moduleName);
        $fileHeaders = $reader->getHeaders($filePath);
        $previewRows = [];
        foreach ($reader->iterateRows($filePath) as $rowNum => $row) {
            $previewRows[(int) $rowNum] = $row;
            if (count($previewRows) >= 25) {
                break;
            }
        }
        $sampleRows = array_slice(array_values($previewRows), 0, 3);

        $importableFields = array_values(array_filter(
            $metaRepo->findFields($module->id),
            fn(FieldMetadata $f): bool => (!$f->isSystem || $f->isTitleField())
                && !$f->isReadonly
                && $this->guard->canField($context, $moduleName, $f->fieldKey, 'write')
        ));
        $suggested = $this->rowNormalizer->suggestMapping($fileHeaders, $importableFields);
        $dupPreview = (new ImportDuplicatePreviewService($this->pdo, $this->guard))
            ->previewRowCollisions($moduleName, $previewRows, $suggested, $importableFields, $context);
        $fieldsPayload = array_map(static fn(FieldMetadata $f): array => [
            'key' => $f->fieldKey, 'label' => $f->label, 'uitype' => $f->uitypeName,
            'is_mandatory' => $f->isMandatory, 'is_unique' => $f->isUnique,
        ], $importableFields);

        return [
            'file_headers' => $fileHeaders, 'sample_rows' => $sampleRows, 'module_fields' => $fieldsPayload,
            'suggested_mapping' => $suggested, 'duplicate_preview_rows' => $dupPreview,
        ];
    }

    /** {@inheritdoc} */
    public function executeImport(
        string $moduleName,
        string $filePath,
        ImportMappingConfig $config,
        PermissionContext $context,
        ?callable $onProgress = null
    ): ImportResultDto {
        $metaRepo = $this->crudService->getMetadataRepository();
        $module = $metaRepo->findModule($moduleName);
        $this->verifyImportPermission($moduleName, $context);
        $this->assertImportMfaIfNeeded($config, $context, $moduleName, $module->name);
        $reader = $this->resolveReader($filePath, $moduleName);

        return MultiDbRouter::withStatementTimeoutDisabled(
            $this->pdo,
            fn(): ImportResultDto => $this->streamAndFlushImportRows(
                $moduleName, $module, $reader, $filePath, $config, $context, $onProgress
            )
        );
    }

    private function streamAndFlushImportRows(
        string $moduleName, ModuleMetadata $module, TabularStreamReaderInterface $reader, string $filePath,
        ImportMappingConfig $config, PermissionContext $context, ?callable $onProgress,
    ): ImportResultDto {
        $metaRepo = $this->crudService->getMetadataRepository();
        $fieldsByKey = $this->resolveWritableFieldsByKey($metaRepo->findFields($module->id), $moduleName, $context);
        $maxRows = $onProgress !== null ? $this->maxBackgroundRows : $this->maxSyncRows;
        $counters = ['total' => 0, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];
        /** @var list<array{row: int, message: string}> $errors */
        $errors = [];
        /** @var list<array{row: int, data: array<string, mixed>, uniqueKey: string}> $chunkBuffer */
        $chunkBuffer = [];

        foreach ($reader->iterateRows($filePath) as $rowNumber => $fileRow) {
            $counters['total']++;
            if ($counters['total'] > $maxRows) {
                throw new InvalidArgumentException(sprintf('Import exceeds maximum allowed row limit (%d).', $maxRows));
            }
            $processed = $this->rowNormalizer->normalizeRow($fileRow, $config, $fieldsByKey);
            if ($processed['errors'] !== []) {
                $counters['failed']++;
                $this->appendRowError($errors, $rowNumber, $processed['errors']);
                continue;
            }
            $uniqueKey = $this->rowNormalizer->extractNormalizedUniqueKey($processed['data'], $config);
            $chunkBuffer[] = ['row' => $rowNumber, 'data' => $processed['data'], 'uniqueKey' => $uniqueKey];
            if (count($chunkBuffer) >= self::IMPORT_CHUNK_SIZE) {
                $this->flushImportChunk($moduleName, $module, $chunkBuffer, $config, $context, $counters, $errors);
                $this->reportProgress($onProgress, $counters['total']);
                $chunkBuffer = [];
                RuntimeMemoryCleaner::reclaimUnusedHeap();
            }
        }
        if ($chunkBuffer !== []) {
            $this->flushImportChunk($moduleName, $module, $chunkBuffer, $config, $context, $counters, $errors);
            $this->reportProgress($onProgress, $counters['total']);
        }

        return new ImportResultDto(
            true, $counters['total'], $counters['imported'], $counters['updated'],
            $counters['skipped'], $counters['failed'], $errors
        );
    }

    /**
     * @param list<FieldMetadata> $fields
     * @return array<string, FieldMetadata>
     */
    private function resolveWritableFieldsByKey(array $fields, string $moduleName, PermissionContext $context): array
    {
        $fieldsByKey = [];
        foreach ($fields as $field) {
            if (!$field->isReadonly && $this->guard->canField($context, $moduleName, $field->fieldKey, 'write')) {
                $fieldsByKey[$field->fieldKey] = $field;
            }
        }

        return $fieldsByKey;
    }

    /**
     * @param list<array{row: int, message: string}> $errors
     * @param list<string>                           $rowErrors
     */
    private function appendRowError(array &$errors, int $rowNumber, array $rowErrors): void
    {
        if (count($errors) < self::MAX_COLLECTED_ERRORS) {
            $errors[] = ['row' => $rowNumber, 'message' => implode('; ', $rowErrors)];
        }
    }

    /**
     * @param list<array{row: int, data: array<string, mixed>, uniqueKey: string}> $chunkBuffer
     * @param array<string, int>                                                   $counters
     * @param list<array{row: int, message: string}>                               $errors
     */
    private function flushImportChunk(
        string $moduleName, ModuleMetadata $module, array $chunkBuffer, ImportMappingConfig $config,
        PermissionContext $context, array &$counters, array &$errors
    ): void {
        $chunkKeys = array_values(array_filter(
            array_map(static fn(array $item): string => $item['uniqueKey'], $chunkBuffer),
            static fn(string $k): bool => $k !== ''
        ));
        $existingLookup = $this->dedupLookup->findExistingIdsForChunk(
            $module->tableName, $config, $chunkKeys, $context, $module
        );
        unset($chunkKeys);

        $txManager = SqlTransactionManager::forPdo($this->pdo);
        $state = ['counters' => &$counters, 'errors' => &$errors];
        try {
            NestedSetBatchDeferralContext::runDeferred(function () use (
                $moduleName, $chunkBuffer, &$existingLookup, $config, $context, &$state, $txManager
            ): void {
                foreach ($chunkBuffer as $item) {
                    $this->processImportRow(
                        $moduleName, $item, $existingLookup, $config, $context, $state, $txManager
                    );
                }
            });
        } finally {
            unset($existingLookup);
        }
    }

    /**
     * Processes one import row inside its own savepoint-aware transaction so invalid rows never abort the chunk,
     * prefix locks are released immediately per row, and `afterCommit` sync/workflow listeners fire reliably.
     *
     * @param array{row: int, data: array<string, mixed>, uniqueKey: string} $item
     * @param array<string, int>                                             $existingLookup
     * @param array{counters: array<string, int>, errors: list<array{row: int, message: string}>} $state
     */
    private function processImportRow(
        string $moduleName,
        array $item,
        array &$existingLookup,
        ImportMappingConfig $config,
        PermissionContext $context,
        array &$state,
        SqlTransactionManager $txManager
    ): void {
        try {
            $runner = fn(): string => $this->applyDeduplication(
                $moduleName, $item['data'], $item['uniqueKey'], $existingLookup, $config, $context, $item['row']
            );
            $outcome = $config->isDryRun ? $runner() : $txManager->transactional($runner);
            $state['counters'][$outcome]++;
        } catch (ValidationException $e) {
            $state['counters']['failed']++;
            $this->appendRowError($state['errors'], $item['row'], array_values($e->getErrors()));
        } catch (PermissionDeniedException|InvalidArgumentException|DomainException $e) {
            $state['counters']['failed']++;
            $this->appendRowError($state['errors'], $item['row'], [$e->getMessage()]);
        }
    }

    private function resolveReader(string $filePath, string $moduleName = ''): TabularStreamReaderInterface
    {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        return match ($ext) {
            'xlsx'        => new XlsxTabularStreamReader(),
            'csv', 'txt'  => new CsvTabularStreamReader(),
            'json', 'xml' => new JsonXmlTabularStreamReader($moduleName, $this->packageProviders),
            default       => throw new InvalidArgumentException("Unsupported import format: .{$ext}"),
        };
    }

    private function resolveEffectiveRowStrategy(ImportMappingConfig $config, int $rowNumber): string
    {
        $rowOverride = $rowNumber > 0 ? ($config->rowDecisions[$rowNumber] ?? null) : null;

        return match ($rowOverride) {
            ImportMappingConfig::DECISION_SKIP   => ImportMappingConfig::STRATEGY_SKIP_DUPLICATES,
            ImportMappingConfig::DECISION_UPDATE => ImportMappingConfig::STRATEGY_UPDATE_DUPLICATES,
            ImportMappingConfig::DECISION_CREATE => ImportMappingConfig::STRATEGY_INSERT_ALL,
            default                              => $config->deduplicationStrategy,
        };
    }

    /**
     * @param array<string, mixed> $recordData
     * @param array<string, int>   $existingLookup
     * @return 'skipped'|'updated'|'imported'
     */
    private function applyDeduplication(
        string $moduleName,
        array $recordData,
        string $uniqueKey,
        array &$existingLookup,
        ImportMappingConfig $config,
        PermissionContext $context,
        int $rowNumber = 0,
    ): string {
        $rowOverride = $rowNumber > 0 ? ($config->rowDecisions[$rowNumber] ?? null) : null;
        if ($rowOverride === ImportMappingConfig::DECISION_SKIP) {
            return 'skipped';
        }
        $effectiveStrategy = $this->resolveEffectiveRowStrategy($config, $rowNumber);
        $existingId = $uniqueKey !== '' ? ($existingLookup[$uniqueKey] ?? null) : null;
        if ($existingId !== null && $effectiveStrategy !== ImportMappingConfig::STRATEGY_INSERT_ALL) {
            if ($effectiveStrategy === ImportMappingConfig::STRATEGY_UPDATE_DUPLICATES && !$config->isDryRun) {
                $this->crudService->update($moduleName, $existingId, $recordData, $context);
            }

            return $effectiveStrategy === ImportMappingConfig::STRATEGY_SKIP_DUPLICATES ? 'skipped' : 'updated';
        }

        $this->persistImportedRow($moduleName, $recordData, $uniqueKey, $existingLookup, $config, $context);

        return 'imported';
    }

    /**
     * @param array<string, mixed> $recordData
     * @param array<string, int>   $existingLookup
     */
    private function persistImportedRow(
        string $moduleName,
        array $recordData,
        string $uniqueKey,
        array &$existingLookup,
        ImportMappingConfig $config,
        PermissionContext $context,
    ): void {
        if (!$config->isDryRun) {
            $newId = $this->crudService->create($moduleName, $recordData, $context);
            if ($uniqueKey !== '') {
                $existingLookup[$uniqueKey] = $newId;
            }
            return;
        }
        if ($uniqueKey !== '' && $config->deduplicationStrategy !== ImportMappingConfig::STRATEGY_INSERT_ALL) {
            $existingLookup[$uniqueKey] = -1;
        }
    }

    private function assertImportMfaIfNeeded(
        ImportMappingConfig $config,
        PermissionContext $context,
        string $moduleName,
        string $targetModule,
    ): void {
        if ($config->isDryRun) {
            return;
        }
        DataExchangeCapabilityPolicy::assertImportMfaStepUp(
            $this->guard,
            $context,
            $moduleName,
            $targetModule,
            $config->deduplicationStrategy === ImportMappingConfig::STRATEGY_UPDATE_DUPLICATES
        );
    }

    private function reportProgress(?callable $onProgress, int $processed): void
    {
        if ($onProgress !== null) {
            $onProgress($processed, 0);
        }
    }

    private function verifyImportPermission(string $moduleName, PermissionContext $context): void
    {
        if (!DataExchangeCapabilityPolicy::canImport($this->guard, $context, $moduleName, false)) {
            throw new PermissionDeniedException(self::ERR_IMPORT_PERMISSION);
        }
    }
}
