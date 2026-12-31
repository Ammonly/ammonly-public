<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use PDO;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Dto\{ConversionRequestDto, ConversionResultDto};
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\{PermissionDeniedException, RecordConversionException, RecordNotFoundException};
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Repository\{SqlConversionMappingRepository, SqlEngineBulkAndConversionRepository};
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Log\LoggerInterface;

/**
 * Unified declarative workflow conversion pipeline driven by `#1019 data_mapping`,
 * protected by transactional `SELECT ... FOR UPDATE` row locking and sanitized domain errors.
 */
final readonly class RecordConversionPipelineService implements RecordConversionPipelineServiceInterface
{
    private const string GENERIC_CONVERSION_ERROR = 'Failed to convert record.';

    /** @var list<string> Source status/link columns refreshed under the transactional row lock. */
    private const array LOCK_STATE_COLUMNS = [
        'special_access', 'order_id', 'quote_id', 'opportunity_id', 'converted_order_id',
        'is_converted', 'quote_stage', 'quote_status', 'cart_status', 'inquiry_status',
    ];

    private string $tablePrefix;
    private SalesConversionExecutor $executor;

    public function __construct(
        private UniversalCrudServiceInterface $crudService,
        private LineItemsApplicationService $inventoryService,
        private MetadataRepositoryInterface $metadataRepo,
        private ?DataMappingApplicationService $dataMappingService = null,
        ?CartConversionCatalogPricer $catalogPricer = null,
        ?SoldItemsProvisioner $soldItemsProvisioner = null,
        ?CartConversionNotifierInterface $cartConversionNotifier = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?OpportunityRelationLinker $opportunityLinker = null,
        ?SalesConversionPayloadBuilder $payloadBuilder = null,
        ?SalesConversionExecutor $executor = null,
        private ?LoggerInterface $logger = null,
    ) {
        $panelPrefix = AppTier::panel()->prefix();
        $activePrefix = (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix();
        $this->tablePrefix = $tablePrefix ?? ($activePrefix !== $panelPrefix
            ? $activePrefix
            : (new TierPrefixResolver())->resolvePrefix('workspace'));
        $this->executor = $executor ?? new SalesConversionExecutor(
            crudService: $this->crudService,
            lineItemsService: $this->inventoryService,
            metadataRepo: $this->metadataRepo,
            catalogPricer: $catalogPricer ?? new CartConversionCatalogPricer(tablePrefix: $this->tablePrefix),
            soldItemsProvisioner: $soldItemsProvisioner ?? new SoldItemsProvisioner($this->tablePrefix),
            opportunityLinker: $opportunityLinker ?? new OpportunityRelationLinker($this->tablePrefix),
            payloadBuilder: $payloadBuilder
                ?? new SalesConversionPayloadBuilder(
                    $this->dataMappingService,
                    $this->pdo,
                    $this->tablePrefix,
                    $this->metadataRepo
                ),
            cartConversionNotifier: $cartConversionNotifier,
            pdo: $this->pdo,
            tablePrefix: $this->tablePrefix,
        );
    }

    /**
     * @param (\Closure(array<string, mixed>): void)|null $sourceRecordValidator
     */
    public function convert(
        ConversionRequestDto $request,
        PermissionContext $context,
        ?\Closure $sourceRecordValidator = null
    ): ConversionResultDto {
        if ($request->sourceRecordId <= 0) {
            throw new RecordConversionException('Invalid source record ID.');
        }

        $transitionKey = strtolower(trim($request->sourceModule)) . '->' . strtolower(trim($request->targetModule));
        $spec = SqlConversionMappingRepository::findTransition(
            $request->sourceModule,
            $request->targetModule,
            $this->pdo,
            $this->tablePrefix
        );
        if ($spec === null) {
            throw new RecordConversionException("Unsupported conversion transition: {$transitionKey}.");
        }

        $this->assertConversionPermissions(
            $context,
            $request->sourceModule,
            $request->targetModule,
            (string) $spec['action']
        );

        return $this->runTransactionalConversion($request, $context, $spec, $sourceRecordValidator);
    }

    /** @param list<string> $columns */
    public static function buildSourceLockSql(
        string $driver,
        string $tableName,
        string $primaryKey,
        array $columns
    ): string {
        $quotedCols = implode(', ', array_map(SqlIdentifierValidator::quote(...), $columns));
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $quotedPk = SqlIdentifierValidator::quote($primaryKey);
        $suffix = in_array(strtolower(trim($driver)), ['mysql', 'mariadb', 'pgsql'], true) ? ' FOR UPDATE' : '';

        return "SELECT {$quotedCols} FROM {$quotedTable} WHERE {$quotedPk} = :id LIMIT 1{$suffix}";
    }

    /**
     * @param array<string, mixed>                        $spec
     * @param (\Closure(array<string, mixed>): void)|null $sourceRecordValidator
     */
    private function runTransactionalConversion(
        ConversionRequestDto $request,
        PermissionContext $context,
        array $spec,
        ?\Closure $sourceRecordValidator = null
    ): ConversionResultDto {
        $ownsTransaction = $this->pdo !== null && !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $lockedSnapshot = $this->lockSourceRecordForUpdate($request->sourceModule, $request->sourceRecordId, $spec);
            $sourceRecord = $this->crudService->read($request->sourceModule, $request->sourceRecordId, $context);
            if ($sourceRecord === []) {
                throw new RecordConversionException(
                    "Source {$request->sourceModule} record #{$request->sourceRecordId} was not found."
                );
            }
            if ($lockedSnapshot !== null) {
                $sourceRecord = array_merge($sourceRecord, $lockedSnapshot);
            }
            if ($sourceRecordValidator !== null) {
                $sourceRecordValidator($sourceRecord);
            }
            $this->assertSourceRecordMutable($request, $context, $sourceRecord);
            $this->assertNotAlreadyConverted($request->sourceModule, $request->targetModule, $sourceRecord, $spec);

            $result = $this->executeTransition($request, $context, $sourceRecord, $spec);
            if ($ownsTransaction && $this->pdo !== null && $this->isTransactionOpen()) {
                $this->pdo->commit();
            }

            return $result;
        } catch (PermissionDeniedException | RecordNotFoundException | RecordConversionException $e) {
            $this->rollbackIfOwned($ownsTransaction);
            throw $e;
        } catch (Exception $e) {
            $this->rollbackIfOwned($ownsTransaction);
            $this->logConversionError($request, $e);
            throw new RecordConversionException(self::GENERIC_CONVERSION_ERROR, 0, $e);
        }
    }

    /** @param array<string, mixed> $spec @return array<string, mixed>|null */
    private function lockSourceRecordForUpdate(string $sourceModule, int $sourceRecordId, array $spec): ?array
    {
        if ($this->pdo === null || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return null;
        }

        $target = $this->resolvePhysicalSourceTable($sourceModule);
        if ($target === null) {
            return null;
        }
        [$tableName, $pk, $tableCols] = $target;

        $lockCols = $this->resolveLockSelectColumns($pk, $tableCols, $spec);
        $row = (new SqlEngineBulkAndConversionRepository($this->pdo))
            ->fetchLockedConversionSourceRow($tableName, $pk, $lockCols, $sourceRecordId);

        if (!is_array($row)) {
            throw new RecordConversionException("Source {$sourceModule} record #{$sourceRecordId} was not found.");
        }
        if (array_key_exists('special_access', $row) && (int) $row['special_access'] !== 1) {
            throw new RecordConversionException(
                "Source {$sourceModule} record #{$sourceRecordId} is not available for conversion."
            );
        }

        return $row;
    }

    /** @return array{0: string, 1: string, 2: array<string, mixed>}|null */
    private function resolvePhysicalSourceTable(string $sourceModule): ?array
    {
        if ($this->pdo === null) {
            return null;
        }
        $candidates = $this->collectSourceTableCandidates($sourceModule);
        foreach ($candidates as [$table, $pk]) {
            if ($table === '' || !SqlIdentifierValidator::isValid($table) || !SqlIdentifierValidator::isValid($pk)) {
                continue;
            }
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
            if ($cols !== [] && isset($cols[$pk])) {
                return [$table, $pk, $cols];
            }
        }

        return null;
    }

    /** @return list<array{0: string, 1: string}> */
    private function collectSourceTableCandidates(string $sourceModule): array
    {
        $candidates = [];
        try {
            $metaMod = $this->metadataRepo->findModule($sourceModule);
            if ($metaMod->tableName !== '') {
                $candidates[] = [$metaMod->tableName, $metaMod->primaryKey !== '' ? $metaMod->primaryKey : 'id'];
            }
        } catch (Exception) {
            $candidates = [];
        }

        $cleanMod = strtolower(trim($sourceModule));
        if ($cleanMod !== '' && SqlIdentifierValidator::isValid($this->tablePrefix . 'mod_' . $cleanMod . '_records')) {
            $candidates[] = [$this->tablePrefix . 'mod_' . $cleanMod . '_records', 'id'];
        }

        return $candidates;
    }

    /**
     * @param array<string, mixed> $tableCols
     * @param array<string, mixed> $spec
     * @return list<string>
     */
    private function resolveLockSelectColumns(string $pk, array $tableCols, array $spec): array
    {
        $cols = [$pk];
        $dupField = isset($spec['duplicateGuardField']) && is_string($spec['duplicateGuardField'])
            ? trim($spec['duplicateGuardField'])
            : '';
        if ($dupField !== '' && isset($tableCols[$dupField]) && SqlIdentifierValidator::isValid($dupField)) {
            $cols[] = $dupField;
        }
        foreach (self::LOCK_STATE_COLUMNS as $col) {
            if (isset($tableCols[$col])) {
                $cols[] = $col;
            }
        }

        return array_values(array_unique($cols));
    }

    private function logConversionError(ConversionRequestDto $request, Exception $e): void
    {
        if ($this->logger !== null) {
            $this->logger->error('[RecordConversionPipelineService] Record conversion failed.', [
                'source_module' => $request->sourceModule,
                'source_record_id' => $request->sourceRecordId,
                'target_module' => $request->targetModule,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
            return;
        }

        error_log(sprintf(
            '[RecordConversionPipelineService] Record conversion failed (%s #%d -> %s): %s',
            $request->sourceModule,
            $request->sourceRecordId,
            $request->targetModule,
            $e->getMessage()
        ));
    }

    private function isTransactionOpen(): bool
    {
        if ($this->pdo === null) {
            return false;
        }

        return SqlModuleCatalogReader::isRealDriver($this->pdo) ? $this->pdo->inTransaction() : true;
    }

    private function rollbackIfOwned(bool $ownsTransaction): void
    {
        if ($ownsTransaction && $this->pdo !== null && $this->isTransactionOpen()) {
            $this->pdo->rollBack();
        }
    }

    private function assertConversionPermissions(
        PermissionContext $context,
        string $sourceModule,
        string $targetModule,
        string $actionName
    ): void {
        if ($this->permissionGuard === null || !$this->permissionGuard->canAction($context, 'create', $targetModule)) {
            throw PermissionDeniedException::superuserRequired($targetModule);
        }

        if (
            !$this->permissionGuard->canAction($context, $actionName, $sourceModule)
            && !$this->permissionGuard->canAction($context, 'edit', $sourceModule)
        ) {
            throw PermissionDeniedException::superuserRequired($targetModule);
        }
    }

    /** @param array<string, mixed> $sourceRecord */
    private function assertSourceRecordMutable(
        ConversionRequestDto $request,
        PermissionContext $context,
        array $sourceRecord
    ): void {
        $recordPayload = ['module_name' => $request->sourceModule] + $sourceRecord;
        if ($this->permissionGuard === null || !$this->permissionGuard->canRecord($context, $recordPayload, 'edit')) {
            throw PermissionDeniedException::ownerRequired($request->sourceModule, $request->sourceRecordId);
        }
    }

    /**
     * @param array<string, mixed> $sourceRecord
     * @param array<string, mixed> $spec
     */
    private function assertNotAlreadyConverted(
        string $sourceModule,
        string $targetModule,
        array $sourceRecord,
        array $spec
    ): void {
        $duplicateColumn = isset($spec['duplicateGuardField']) && is_string($spec['duplicateGuardField'])
            ? $spec['duplicateGuardField']
            : null;

        if (
            $duplicateColumn !== null
            && $duplicateColumn !== ''
            && !empty($sourceRecord[$duplicateColumn])
            && (int) $sourceRecord[$duplicateColumn] > 0
        ) {
            throw new RecordConversionException(
                "Source {$sourceModule} record is already linked to {$targetModule}."
            );
        }
    }

    /**
     * @param array<string, mixed> $sourceRecord
     * @param array<string, mixed> $spec
     */
    private function executeTransition(
        ConversionRequestDto $request,
        PermissionContext $context,
        array $sourceRecord,
        array $spec
    ): ConversionResultDto {
        return match (strtolower($request->sourceModule) . '->' . strtolower($request->targetModule)) {
            'inquiries->opportunities' =>
                $this->executor->convertInquiryToOpportunity($request, $context, $sourceRecord, $spec),
            'carts->opportunities' =>
                $this->executor->convertCartToOpportunity($request, $context, $sourceRecord, $spec),
            'carts->quotes', 'carts->orders' =>
                $this->executor->convertCartToDocument($request, $context, $sourceRecord, $spec),
            'quotes->orders' =>
                $this->executor->convertQuoteToOrder($request, $context, $sourceRecord, $spec),
            'opportunities->quotes' =>
                $this->executor->convertOpportunityToQuote($request, $context, $sourceRecord, $spec),
            default =>
                $this->executor->convertGenericRecord($request, $context, $sourceRecord, $spec),
        };
    }
}
