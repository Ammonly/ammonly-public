<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Infrastructure\DataExchange;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Contract\ModulePackageExportProviderInterface;
use App\Core\DataExchange\Domain\Exception\DataExchangeException;
use App\Core\DataExchange\Domain\Model\ExportConfigDto;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowPackageSerializer;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionMode;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRepositoryInterface;
use InvalidArgumentException;
use SimpleXMLElement;

/**
 * Exports and imports portable `AmmonlyWorkflowSpec v2.0` JSON/XML packages through universal CRUD DataExchange.
 */
final readonly class WorkflowPackageExportProvider implements ModulePackageExportProviderInterface
{
    private const string MODULE_NAME = 'workflows';
    private const string BUNDLE_FORMAT = 'AmmonlyWorkflowBundle';

    private WorkflowPackageSerializer $serializer;
    private ?PermissionGuard $guard;

    public function __construct(
        private WorkflowRepositoryInterface $workflowRepo,
        private UniversalCrudService $crudService,
        ?PermissionGuard $guard = null,
        ?WorkflowPackageSerializer $serializer = null
    ) {
        $this->guard = $guard;
        $this->serializer = $serializer ?? new WorkflowPackageSerializer();
    }

    public function supports(string $moduleName, string $format): bool
    {
        return $moduleName === self::MODULE_NAME && in_array($format, ['json', 'xml'], true);
    }

    public function exportPackage(
        string $moduleName,
        ExportConfigDto $config,
        PermissionContext $context,
        string $outputPath
    ): array {
        $workflows = $this->resolveTargetWorkflows($config, $context);
        $isXml = $config->format === 'xml';
        $mimeType = $isXml ? 'application/xml; charset=UTF-8' : 'application/json; charset=UTF-8';

        if (count($workflows) === 1) {
            $wf = $workflows[0];
            $payload = $isXml ? $this->serializer->exportToXml($wf) : $this->serializer->exportToJson($wf);
            $this->writePayload($outputPath, $payload);
            $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '_', $wf->name)) ?: 'workflow';

            return [
                'file_name'  => sprintf('workflow_%d_%s.%s', $wf->id, trim($slug, '_'), $config->format),
                'mime_type'  => $mimeType,
                'total_rows' => 1,
            ];
        }

        $payload = $isXml ? $this->renderXmlBundle($workflows) : $this->renderJsonBundle($workflows);
        $this->writePayload($outputPath, $payload);

        return [
            'file_name'  => sprintf('workflows_package_%s.%s', date('Y-m-d_His'), $config->format),
            'mime_type'  => $mimeType,
            'total_rows' => count($workflows),
        ];
    }

    public function tryParseImportRows(string $moduleName, string $rawContent, string $format): ?array
    {
        if (!$this->supports($moduleName, $format)) {
            return null;
        }

        return $format === 'xml'
            ? $this->tryParseXmlPackage($rawContent)
            : $this->tryParseJsonPackage($rawContent);
    }

    /**
     * @return list<array<string, string>>|null
     */
    private function tryParseJsonPackage(string $rawContent): ?array
    {
        $decoded = json_decode($rawContent, true);
        if (!is_array($decoded)) {
            return null;
        }

        $rows = null;
        if (($decoded['format'] ?? '') === self::BUNDLE_FORMAT && is_array($decoded['workflows'] ?? null)) {
            $rows = [];
            foreach ($decoded['workflows'] as $specItem) {
                if (is_array($specItem)) {
                    $rows[] = $this->specToCrudRow($this->serializer->importFromString(
                        (string) json_encode($specItem, JSON_UNESCAPED_UNICODE),
                        'json'
                    ));
                }
            }
        } elseif (($decoded['format'] ?? '') === WorkflowPackageSerializer::FORMAT_NAME || isset($decoded['nodes'])) {
            $rows = [$this->specToCrudRow($this->serializer->importFromString($rawContent, 'json'))];
        }

        return $rows;
    }

    /**
     * @return list<Workflow>
     */
    private function resolveTargetWorkflows(ExportConfigDto $config, PermissionContext $context): array
    {
        $ids = $config->scope === ExportConfigDto::SCOPE_SELECTED
            ? $config->recordIds
            : $this->fetchReadableWorkflowIds($context);

        $workflows = [];
        foreach ($ids as $id) {
            $wf = $id > 0 ? $this->workflowRepo->findById($id) : null;
            if ($wf !== null && $this->canReadWorkflow($context, $wf)) {
                $workflows[] = $wf;
            }
        }

        return $workflows;
    }

    /**
     * @return list<int>
     */
    private function fetchReadableWorkflowIds(PermissionContext $context): array
    {
        $ids = [];
        $page = 1;
        do {
            $result = $this->crudService->list(self::MODULE_NAME, new GridRequest(page: $page, limit: 100), $context);
            foreach ($result->rows as $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
            $page++;
        } while ($page <= $result->totalPages);

        return $ids;
    }

    private function canReadWorkflow(PermissionContext $context, Workflow $workflow): bool
    {
        if ($this->guard === null || $workflow->specialAccess !== 1) {
            return false;
        }

        return $this->guard->canRecord(
            $context,
            [
                'module'         => self::MODULE_NAME,
                'id'             => $workflow->id,
                'owner'          => $workflow->owner,
                'created_by'     => $workflow->createdBy,
                'special_access' => $workflow->specialAccess,
            ],
            'read'
        );
    }

    /**
     * @param list<Workflow> $workflows
     */
    private function renderJsonBundle(array $workflows): string
    {
        $items = array_map(fn(Workflow $wf): array => $this->serializer->exportToArray($wf), $workflows);

        return (string) json_encode([
            'schema_version' => WorkflowPackageSerializer::SCHEMA_VERSION,
            'format'         => self::BUNDLE_FORMAT,
            'exported_at'    => gmdate('Y-m-d\TH:i:s\Z'),
            'workflows'      => $items,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<Workflow> $workflows
     */
    private function renderXmlBundle(array $workflows): string
    {
        $parts = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            sprintf(
                '<workflowBundle schemaVersion="%s" format="%s">',
                WorkflowPackageSerializer::SCHEMA_VERSION,
                self::BUNDLE_FORMAT
            ),
        ];

        foreach ($workflows as $wf) {
            $singleXml = $this->serializer->exportToXml($wf);
            $stripped = (string) preg_replace('/^\s*<\?xml[^>]*\?>\s*/i', '', $singleXml);
            $parts[] = trim($stripped);
        }
        $parts[] = '</workflowBundle>';

        return implode("\n", $parts) . "\n";
    }

    /**
     * @return list<array<string, string>>|null
     */
    private function tryParseXmlPackage(string $rawContent): ?array
    {
        if (preg_match('/<!DOCTYPE\b|<!ENTITY\b/i', $rawContent) === 1) {
            throw new InvalidArgumentException('XML DOCTYPE and ENTITY declarations are forbidden.');
        }

        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($rawContent, SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false) {
            return null;
        }

        $rootName = $xml->getName();
        $rows = null;
        if ($rootName === 'workflowPackage') {
            $rows = [$this->specToCrudRow($this->serializer->importFromString($rawContent, 'xml'))];
        } elseif ($rootName === 'workflowBundle' && isset($xml->workflowPackage)) {
            $rows = [];
            foreach ($xml->workflowPackage as $pkgNode) {
                $pkgXml = $pkgNode->asXML();
                if (is_string($pkgXml)) {
                    $rows[] = $this->specToCrudRow($this->serializer->importFromString($pkgXml, 'xml'));
                }
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $normalizedSpec
     * @return array<string, string>
     */
    private function specToCrudRow(array $normalizedSpec): array
    {
        $spec = is_array($normalizedSpec['spec'] ?? null) ? $normalizedSpec['spec'] : [];
        $meta = is_array($spec['meta'] ?? null) ? $spec['meta'] : [];
        $rawActive = $meta['is_active'] ?? ($normalizedSpec['is_active'] ?? true);
        $isActive = $rawActive !== false && $rawActive !== 'false' && $rawActive !== '0' && $rawActive !== 0;
        $mode = WorkflowExecutionMode::fromRowValues(
            rawMode: $meta['execution_mode'] ?? ($normalizedSpec['execution_mode'] ?? null),
            isActive: $isActive
        );

        return [
            'name'                => (string) ($normalizedSpec['name'] ?? 'Imported Workflow'),
            'target_module'       => (string) ($normalizedSpec['target_module'] ?? 'tickets'),
            'trigger_type'        => (string) ($normalizedSpec['trigger_type'] ?? 'after_create'),
            'execution_frequency' => (string) ($normalizedSpec['execution_frequency'] ?? 'always'),
            'execution_mode'      => $mode->value,
            'status'              => $mode->toRecordStatus(),
            'description'         => (string) ($normalizedSpec['description'] ?? ''),
            'graph_data'          => (string) ($normalizedSpec['graph_data'] ?? '{}'),
            'compiled_flow'       => (string) ($normalizedSpec['compiled_flow'] ?? '{}'),
        ];
    }

    private function writePayload(string $outputPath, string $payload): void
    {
        $safePath = SafeStoragePathResolver::resolveWritable(dirname($outputPath), basename($outputPath));
        if ($safePath === null || file_put_contents($safePath, $payload) === false) {
            throw new DataExchangeException('Failed to write workflow package export file.');
        }
    }
}
