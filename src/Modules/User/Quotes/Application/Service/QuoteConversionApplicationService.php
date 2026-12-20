<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Quotes\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Dto\ConversionRequestDto;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\DataMappingApplicationService;
use App\Core\Engine\Application\Service\InventoryApplicationService;
use App\Core\Engine\Application\Service\RecordConversionPipelineService;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Quotes\Domain\Exception\QuoteConversionException;
use Exception;
use PDO;

/**
 * Application facade converting a Quote to an Order by delegating to `RecordConversionPipelineService` (`#1019`)
 * with explicit CBAC capability, record edit ownership, and idempotency guards.
 */
final readonly class QuoteConversionApplicationService implements QuoteConversionApplicationServiceInterface
{
    private const string MODULE_QUOTES = 'quotes';
    private const string MODULE_ORDERS = 'orders';
    private const array CONVERTED_QUOTE_STAGES = ['converted', 'closed_won'];
    private const array NON_CONVERTIBLE_QUOTE_STAGES = ['rejected', 'cancelled'];

    public function __construct(
        private UniversalCrudServiceInterface $crudService,
        private MetadataRepositoryInterface $metadataRepository,
        private DataMappingApplicationService $mappingService,
        private InventoryApplicationService $inventoryService,
        private ?PDO $pdo = null,
        private ?InstanceContextManagerInterface $instanceManager = null,
        private ?PDO $userPdo = null,
        private ?string $tablePrefix = null,
        private ?RecordConversionPipelineService $pipelineService = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * Converts a Quote into a new Sales Order via the unified `#1019` conversion pipeline.
     *
     * @throws PermissionDeniedException If authentication, CBAC, or BOLA checks fail.
     * @throws RecordNotFoundException If the source quote does not exist.
     * @throws QuoteConversionException If idempotency or conversion fails.
     */
    public function convertQuoteToOrder(int $quoteId, PermissionContext $context): int
    {
        $guard = $this->assertConvertCapability($context);
        $pdo = $this->resolveOptionalPdo();
        $pipeline = $this->pipelineService ?? new RecordConversionPipelineService(
            crudService: $this->crudService,
            inventoryService: $this->inventoryService,
            metadataRepo: $this->metadataRepository,
            dataMappingService: $this->mappingService,
            permissionGuard: $guard,
            pdo: $pdo ?? $this->resolvePdo(),
            tablePrefix: $this->resolveEffectivePrefix(),
        );
        $req = new ConversionRequestDto(self::MODULE_QUOTES, $quoteId, self::MODULE_ORDERS);
        $validator = fn(array $quote) => $this->validateSourceQuote($pdo, $quoteId, $quote, $context, $guard);

        try {
            return $pipeline->convert($req, $context, $validator)->targetRecordId;
        } catch (PermissionDeniedException | RecordNotFoundException | QuoteConversionException $e) {
            throw $e;
        } catch (Exception $e) {
            $prev = $e->getPrevious();
            if (
                $prev instanceof PermissionDeniedException
                || $prev instanceof RecordNotFoundException
                || $prev instanceof QuoteConversionException
            ) {
                throw $prev;
            }
            $reason = $prev?->getMessage() ?? $e->getMessage();
            throw new QuoteConversionException('Conversion failed: ' . $reason, 0, $e);
        }
    }

    private function assertConvertCapability(PermissionContext $context): PermissionGuard
    {
        if (!$context->isAuthenticated()) {
            throw new PermissionDeniedException('Authentication required for quote conversion.');
        }

        $guard = $this->resolvePermissionGuard();
        $canConvert = $guard->canAction($context, 'convert', self::MODULE_QUOTES)
            || $guard->canAction($context, 'convert_to_order', self::MODULE_QUOTES)
            || $guard->canAction($context, 'convert_quote_to_order', self::MODULE_QUOTES);
        if (!$canConvert) {
            throw new PermissionDeniedException('Permission denied: missing convert capability for quotes.');
        }

        if (!$guard->canAction($context, 'create', self::MODULE_ORDERS)) {
            throw new PermissionDeniedException('Permission denied: missing create capability for orders.');
        }

        return $guard;
    }

    /** @param array<string, mixed> $quote */
    private function validateSourceQuote(
        ?PDO $pdo,
        int $quoteId,
        array $quote,
        PermissionContext $context,
        PermissionGuard $guard
    ): void {
        if (!$guard->canRecord($context, ['module_name' => self::MODULE_QUOTES] + $quote, 'edit')) {
            throw new PermissionDeniedException('Permission denied: insufficient access to edit source quote.');
        }

        $orderModule = $this->metadataRepository->findModule(self::MODULE_ORDERS);
        $this->assertQuoteNotAlreadyConverted($pdo, $quoteId, $quote, $orderModule);
    }

    private function resolveOptionalPdo(): ?PDO
    {
        if ($this->instanceManager !== null && $this->instanceManager->isRemote() && $this->userPdo !== null) {
            return $this->userPdo;
        }

        return $this->pdo;
    }

    private function resolvePdo(): PDO
    {
        $pdo = $this->resolveOptionalPdo();
        if ($pdo === null) {
            throw new QuoteConversionException('Database connection is not available for quote conversion.');
        }

        return $pdo;
    }

    /** @param array<string, mixed> $quote */
    private function assertQuoteNotAlreadyConverted(
        ?PDO $pdo,
        int $quoteId,
        array $quote,
        ModuleMetadata $orderModule
    ): void {
        $stage = strtolower(trim((string) (
            $quote['quote_stage'] ?? ($quote['quote_status'] ?? ($quote['status'] ?? ''))
        )));
        if (in_array($stage, self::NON_CONVERTIBLE_QUOTE_STAGES, true)) {
            throw new QuoteConversionException("Quote #{$quoteId} in stage '{$stage}' cannot be converted.");
        }
        if (
            in_array($stage, self::CONVERTED_QUOTE_STAGES, true)
            || !empty($quote['converted_order_id'])
            || !empty($quote['is_converted'])
        ) {
            throw new QuoteConversionException("Quote #{$quoteId} has already been converted.");
        }

        $orderTable = $orderModule->tableName;
        if (
            $pdo === null
            || $orderTable === ''
            || !SqlIdentifierValidator::isValid($orderTable)
            || !SqlModuleCatalogReader::isRealDriver($pdo)
            || !SqlTableSchemaHelper::hasColumn($pdo, $orderTable, 'quote_id')
        ) {
            return;
        }

        $where = '`quote_id` = :qid';
        if (SqlTableSchemaHelper::hasColumn($pdo, $orderTable, 'special_access')) {
            $where .= ' AND `special_access` != 3';
        }
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lockClause = ($pdo->inTransaction() && in_array($driver, ['mysql', 'pgsql'], true)) ? ' FOR UPDATE' : '';
        $quotedTable = SqlIdentifierValidator::quote($orderTable);
        $stmt = $pdo->prepare("SELECT `id` FROM {$quotedTable} WHERE {$where} LIMIT 1{$lockClause}");
        $stmt->execute([':qid' => $quoteId]);
        if ($stmt->fetchColumn() !== false) {
            throw new QuoteConversionException("Quote #{$quoteId} has already been converted.");
        }
    }

    private function resolvePermissionGuard(): PermissionGuard
    {
        if ($this->permissionGuard !== null) {
            return $this->permissionGuard;
        }
        if ($this->crudService instanceof UniversalCrudService) {
            try {
                return $this->crudService->getPermissionGuard();
            } catch (Exception $e) {
                error_log('[QuoteConversionApplicationService] Guard resolution failed: ' . $e->getMessage());
            }
        }

        throw new PermissionDeniedException('Permission guard is not configured for quote conversion.');
    }

    private function resolveEffectivePrefix(): string
    {
        $raw = $this->tablePrefix ?? (new TierPrefixResolver())->resolvePrefix(self::MODULE_QUOTES);
        $candidate = rtrim(trim($raw), '_') . '_';

        return preg_match('/^[a-z]+_$/', $candidate) === 1 ? $candidate : AppTier::crm()->prefix();
    }
}
