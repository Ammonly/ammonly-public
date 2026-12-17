<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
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
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Memory\Application\Service\RuntimeMemoryCleaner;
use App\Core\Tier\Application\Service\TierPrefixResolver;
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
        private readonly array $packageProviders = []
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $validatedPrefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
        $this->guard = $guard ?? $this->crudService->getPermissionGuard();
        $this->rowNormalizer = new ImportRowNormalizer();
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
        $sampleRows = $reader->getSampleRows($filePath, 3);

        $importableFields = array_values(array_filter(
            $metaRepo->findFields($module->id),
            fn(FieldMetadata $f): bool => (!$f->isSystem || $f->isTitleField())
                && !$f->isReadonly
                && $this->guard->canField($context, $moduleName, $f->fieldKey, 'write')
        ));

        $fieldsPayload = array_map(
            static fn(FieldMetadata $f): array => [
                'key'          => $f->fieldKey,
                'label'        => $f->label,
                'uitype'       => $f->uitypeName,
                'is_mandatory' => $f->isMandatory,
                'is_unique'    => $f->isUnique,
            ],
            $importableFields
        );

        return [
            'file_headers'      => $fileHeaders,
            'sample_rows'       => $sampleRows,
            'module_fields'     => $fieldsPayload,
            'suggested_mapping' => $this->rowNormalizer->suggestMapping($fileHeaders, $importableFields),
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
        if (!$config->isDryRun) {
            $this->guard->assertActionMfaStepUp($context, 'import', $moduleName);
            $this->guard->assertOperationMfaStepUp($context, $moduleName, 'create', $module->name);
            if ($config->deduplicationStrategy === ImportMappingConfig::STRATEGY_UPDATE_DUPLICATES) {
                $this->guard->assertOperationMfaStepUp($context, $moduleName, 'edit', $module->name);
            }
        }
        $fieldsByKey = $this->resolveWritableFieldsByKey($metaRepo->findFields($module->id), $moduleName, $context);

        $reader = $this->resolveReader($filePath, $moduleName);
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
                $this->flushAndReport($moduleName, $module, $chunkBuffer, $config, $context, $counters, $onProgress);
                $chunkBuffer = [];
                RuntimeMemoryCleaner::reclaimUnusedHeap();
            }
        }

        if ($chunkBuffer !== []) {
            $this->flushAndReport($moduleName, $module, $chunkBuffer, $config, $context, $counters, $onProgress);
        }

        return new ImportResultDto(
            true,
            $counters['total'],
            $counters['imported'],
            $counters['updated'],
            $counters['skipped'],
            $counters['failed'],
            $errors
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
     * @param (callable(int, int):void)|null                                       $onProgress
     */
    private function flushAndReport(
        string $moduleName,
        ModuleMetadata $module,
        array $chunkBuffer,
        ImportMappingConfig $config,
        PermissionContext $context,
        array &$counters,
        ?callable $onProgress
    ): void {
        $this->flushImportChunk($moduleName, $module, $chunkBuffer, $config, $context, $counters);
        if ($onProgress !== null) {
            $onProgress($counters['total'], 0);
        }
    }

    /**
     * @param list<array{row: int, data: array<string, mixed>, uniqueKey: string}> $chunkBuffer
     * @param array<string, int>                                                   $counters
     */
    private function flushImportChunk(
        string $moduleName,
        ModuleMetadata $module,
        array $chunkBuffer,
        ImportMappingConfig $config,
        PermissionContext $context,
        array &$counters
    ): void {
        $chunkKeys = array_values(array_filter(
            array_map(static fn(array $item): string => $item['uniqueKey'], $chunkBuffer),
            static fn(string $k): bool => $k !== ''
        ));
        $existingLookup = $this->dedupLookup->findExistingIdsForChunk(
            $module->tableName,
            $config,
            $chunkKeys,
            $context,
            $module
        );
        unset($chunkKeys);

        SqlAuditRepository::beginBatchHashChain();
        try {
            NestedSetBatchDeferralContext::runDeferred(function () use (
                $moduleName, $chunkBuffer, &$existingLookup, $config, $context, &$counters
            ): void {
                $startedTx = !$config->isDryRun && !$this->pdo->inTransaction() && $this->pdo->beginTransaction();
                try {
                    foreach ($chunkBuffer as $item) {
                        $outcome = $this->applyDeduplication(
                            $moduleName, $item['data'], $item['uniqueKey'], $existingLookup, $config, $context
                        );
                        $counters[$outcome]++;
                    }
                    if ($startedTx) {
                        $this->pdo->commit();
                    }
                } catch (\Exception|\Error $e) {
                    if ($startedTx && $this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                    throw $e;
                }
            });
        } finally {
            SqlAuditRepository::endBatchHashChain();
            unset($existingLookup);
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
        PermissionContext $context
    ): string {
        $existingId = ($uniqueKey !== '' && isset($existingLookup[$uniqueKey])) ? $existingLookup[$uniqueKey] : null;

        if ($existingId !== null) {
            if ($config->deduplicationStrategy === ImportMappingConfig::STRATEGY_SKIP_DUPLICATES) {
                return 'skipped';
            }

            if ($config->deduplicationStrategy === ImportMappingConfig::STRATEGY_UPDATE_DUPLICATES) {
                if (!$config->isDryRun) {
                    $this->crudService->update($moduleName, $existingId, $recordData, $context);
                }

                return 'updated';
            }
        }

        if (!$config->isDryRun) {
            $newId = $this->crudService->create($moduleName, $recordData, $context);
            if ($uniqueKey !== '') {
                $existingLookup[$uniqueKey] = $newId;
            }
        } elseif ($uniqueKey !== '' && $config->deduplicationStrategy !== ImportMappingConfig::STRATEGY_INSERT_ALL) {
            $existingLookup[$uniqueKey] = -1;
        }

        return 'imported';
    }

    private function verifyImportPermission(string $moduleName, PermissionContext $context): void
    {
        if (!$context->isAuthenticated() || !$this->guard->canAction($context, 'import', $moduleName)) {
            throw new PermissionDeniedException(self::ERR_IMPORT_PERMISSION);
        }
    }
}
