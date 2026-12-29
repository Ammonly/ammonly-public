<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\ConversionRequestDto;
use App\Core\Engine\Application\Dto\ConversionResultDto;
use App\Core\Engine\Application\Service\RecordConversionPipelineServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordConversionException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Workflows\Application\Security\WorkflowOwnerContextResolver;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use PDO;

/**
 * `#65 Workflows` action handler for `action_convert_record`, delegating record conversion
 * atomically to `#1019 data_mapping` via `RecordConversionPipelineServiceInterface` under
 * the resolved workflow owner `PermissionContext`.
 */
final readonly class WorkflowRecordConversionActionHandler
{
    private const string NODE_TYPE = 'action_convert_record';
    private const string MODULE_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    private string $tablePrefix;
    private WorkflowOwnerContextResolver $ownerResolver;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        private ?RecordConversionPipelineServiceInterface $pipelineService = null,
        ?WorkflowOwnerContextResolver $ownerResolver = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->ownerResolver = $ownerResolver ?? new WorkflowOwnerContextResolver($this->pdo, $this->tablePrefix);
    }

    /**
     * Executes `action_convert_record` by delegating to `RecordConversionPipelineServiceInterface`.
     *
     * @param array<string, mixed> $params
     */
    public function execute(
        WorkflowExecutionContext $execContext,
        Workflow $workflow,
        array $params
    ): WorkflowExecutionContext {
        $nodeId = (string) ($params['_node_id'] ?? self::NODE_TYPE);
        $sourceModule = strtolower(trim((string) ($params['source_module'] ?? $execContext->moduleName)));
        $targetModule = strtolower(trim((string) ($params['target_module'] ?? '')));
        $rawSourceId = $params['source_record_id']
            ?? $execContext->recordId
            ?? ($execContext->currentData['id'] ?? 0);
        $sourceRecordId = is_numeric($rawSourceId) ? (int) $rawSourceId : 0;

        $validationError = $this->validateInputs($sourceModule, $targetModule, $sourceRecordId);
        if ($validationError !== null) {
            return $this->fail($execContext, $nodeId, $validationError);
        }

        if ($execContext->dryRun) {
            return $execContext->withNodeOutput($nodeId, [
                'status'           => 'dry_run',
                'node_type'        => self::NODE_TYPE,
                'source_module'    => $sourceModule,
                'source_record_id' => $sourceRecordId,
                'target_module'    => $targetModule,
            ]);
        }

        return $this->runLiveConversion(
            $execContext,
            $workflow,
            $nodeId,
            $sourceModule,
            $targetModule,
            $sourceRecordId,
            $params
        );
    }

    /** @param array<string, mixed> $params */
    private function runLiveConversion(
        WorkflowExecutionContext $execContext,
        Workflow $workflow,
        string $nodeId,
        string $sourceModule,
        string $targetModule,
        int $sourceRecordId,
        array $params
    ): WorkflowExecutionContext {
        $ownerCtx = $this->pipelineService !== null ? $this->ownerResolver->resolveOwnerContext($workflow) : null;
        if ($this->pipelineService === null || $ownerCtx === null) {
            $reason = $this->pipelineService === null
                ? 'Record conversion pipeline is not configured.'
                : 'Workflow owner context could not be resolved.';

            return $this->fail($execContext, $nodeId, $reason);
        }

        $markSourceConverted = !array_key_exists('mark_source_converted', $params)
            || filter_var($params['mark_source_converted'], FILTER_VALIDATE_BOOLEAN);
        $recalculatePrices = !empty($params['recalculate_catalog_prices'])
            && filter_var($params['recalculate_catalog_prices'], FILTER_VALIDATE_BOOLEAN);

        $request = new ConversionRequestDto(
            sourceModule: $sourceModule,
            sourceRecordId: $sourceRecordId,
            targetModule: $targetModule,
            markSourceConverted: $markSourceConverted,
            recalculateCatalogPrices: $recalculatePrices,
        );

        try {
            $result = $this->pipelineService->convert($request, $ownerCtx);
        } catch (PermissionDeniedException | RecordNotFoundException | RecordConversionException $e) {
            return $this->fail($execContext, $nodeId, $e->getMessage());
        }

        return $this->applyConversionResult($execContext, $nodeId, $result);
    }

    private function applyConversionResult(
        WorkflowExecutionContext $execContext,
        string $nodeId,
        ConversionResultDto $result
    ): WorkflowExecutionContext {
        $payload = [
            'status'           => 'success',
            'node_type'        => self::NODE_TYPE,
            'source_module'    => $result->sourceModule,
            'source_record_id' => $result->sourceRecordId,
            'target_module'    => $result->targetModule,
            'target_record_id' => $result->targetRecordId,
            'redirect_url'     => $result->redirectUrl,
            'copied_items'     => $result->copiedItemsCount,
        ];
        $updatedData = array_merge($execContext->currentData, [
            'converted_target_module'    => $result->targetModule,
            'converted_target_record_id' => $result->targetRecordId,
            'converted_redirect_url'     => $result->redirectUrl,
            'converted_items_count'      => $result->copiedItemsCount,
        ]);

        return $execContext
            ->withCurrentData($updatedData)
            ->withNodeOutput($nodeId, $payload);
    }

    private function validateInputs(string $sourceModule, string $targetModule, int $sourceRecordId): ?string
    {
        return match (true) {
            preg_match(self::MODULE_NAME_PATTERN, $sourceModule) !== 1 =>
                'Invalid source module for record conversion.',
            preg_match(self::MODULE_NAME_PATTERN, $targetModule) !== 1 =>
                'Invalid target module for record conversion.',
            $sourceModule === $targetModule =>
                'Source and target modules must differ for record conversion.',
            $sourceRecordId <= 0 =>
                'Invalid source record ID for record conversion.',
            default => null,
        };
    }

    private function fail(
        WorkflowExecutionContext $execContext,
        string $nodeId,
        string $message
    ): WorkflowExecutionContext {
        return $execContext->withNodeOutput($nodeId, [
            'status'    => 'failed',
            'node_type' => self::NODE_TYPE,
            'error'     => $message,
        ]);
    }
}
