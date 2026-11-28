<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Assistant\Application\Security\AiSchemaPolicyGuard;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiHardPolicy;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Executes 1..5 in-process REST API read calls per AI turn strictly within `$currentTier`,
 * translating structured query specs into native `GridRequest` (`QueryGenerator`) parameters.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiBatchQueryExecutorService
{
    private const int MAX_QUERIES_PER_TURN = 5;
    private const string IDENTIFIER_REGEX = '/^[a-z0-9_]+$/i';

    public function __construct(
        private AiSchemaPolicyGuard $policyGuard,
        private TierApiClientInterface $apiClient,
        private AiRuntimeLimitsConfig $limitsConfig = new AiRuntimeLimitsConfig(),
    ) {
    }

    /**
     * Normalizes `queries` (array) and legacy `query` (single object) from an LLM envelope.
     *
     * @param array<string, mixed> $envelope
     * @return list<array<string, mixed>>
     */
    public function extractQuerySpecs(array $envelope): array
    {
        $specs = [];
        if (is_array($envelope['queries'] ?? null)) {
            foreach ($envelope['queries'] as $item) {
                if (is_array($item) && isset($item['module'])) {
                    $specs[] = $item;
                }
            }
        }
        if ($specs === [] && is_array($envelope['query'] ?? null) && isset($envelope['query']['module'])) {
            $specs[] = $envelope['query'];
        }

        return array_slice($specs, 0, self::MAX_QUERIES_PER_TURN);
    }

    /**
     * Executes all authorized `GET` sub-requests on `$currentTier`.
     *
     * @param list<array<string, mixed>> $specs
     * @return array{
     *     ok: bool,
     *     observation: array<string, mixed>,
     *     subrequests: list<array{endpoint: string, status: int}>,
     *     primary_module: string,
     *     primary_spec: array<string, mixed>,
     *     denial: array{module: string, method: string, outcome: string, reason: string}|null
     * }
     */
    public function executeBatch(AppTier $currentTier, AiHardPolicy $policy, array $specs): array
    {
        $results = [];
        $subrequests = [];
        $firstFailure = null;
        $primaryModule = '';
        $primarySpec = $specs[0] ?? [];

        foreach ($specs as $spec) {
            $single = $this->executeSingleSpec($currentTier, $policy, $spec);
            if ($primaryModule === '') {
                $primaryModule = $single['module'];
            }
            if ($single['endpoint'] !== '') {
                $subrequests[] = ['endpoint' => $single['endpoint'], 'status' => $single['status']];
            }
            if ($single['denial'] !== null) {
                $firstFailure ??= $single['denial'];
                $results[] = [
                    'module' => $single['module'],
                    'error'  => $single['denial']['reason'],
                ];
                continue;
            }
            $results[] = [
                'module'        => $single['module'],
                'endpoint_type' => $single['endpoint_type'],
                'data'          => $single['data'],
            ];
        }

        $hasAtLeastOneSuccess = count(array_filter($results, static fn(array $r): bool => isset($r['data']))) > 0;
        if (!$hasAtLeastOneSuccess && $firstFailure !== null) {
            return [
                'ok'             => false,
                'observation'    => [],
                'subrequests'    => $subrequests,
                'primary_module' => $primaryModule,
                'primary_spec'   => $primarySpec,
                'denial'         => $firstFailure,
            ];
        }

        $observation = count($results) === 1 && isset($results[0]['data'])
            ? $results[0]['data']
            : ['results' => $results];

        return [
            'ok'             => true,
            'observation'    => $observation,
            'subrequests'    => $subrequests,
            'primary_module' => $primaryModule,
            'primary_spec'   => $primarySpec,
            'denial'         => null,
        ];
    }

    /**
     * @param array<string, mixed> $spec
     * @return array{
     *     module: string,
     *     endpoint_type: string,
     *     endpoint: string,
     *     status: int,
     *     data: array<string, mixed>,
     *     denial: array{module: string, method: string, outcome: string, reason: string}|null
     * }
     */
    private function executeSingleSpec(AppTier $currentTier, AiHardPolicy $policy, array $spec): array
    {
        $module = strtolower(trim((string) ($spec['module'] ?? '')));
        $requestedTier = isset($spec['target_tier']) ? (string) $spec['target_tier'] : null;

        try {
            $this->policyGuard->assertOperationPermitted($currentTier, $policy, 'GET', $module, $requestedTier);
        } catch (AiCopilotException $denied) {
            return [
                'module'        => $module,
                'endpoint_type' => 'list',
                'endpoint'      => '',
                'status'        => $denied->httpStatus,
                'data'          => [],
                'denial'        => [
                    'module'  => $module,
                    'method'  => 'GET',
                    'outcome' => 'denied_schema',
                    'reason'  => $denied->getMessage(),
                ],
            ];
        }

        [$endpointType, $endpoint, $queryParams] = $this->resolveEndpointAndQueryParams($currentTier, $module, $spec);
        $resp = $this->apiClient->get($currentTier, $endpoint, $queryParams);
        if (!$resp->isSuccessful()) {
            $outcome = in_array($resp->statusCode, [401, 403], true) ? 'denied_cbac' : 'error';

            return [
                'module'        => $module,
                'endpoint_type' => $endpointType,
                'endpoint'      => $endpoint,
                'status'        => $resp->statusCode,
                'data'          => [],
                'denial'        => [
                    'module'  => $module,
                    'method'  => 'GET',
                    'outcome' => $outcome,
                    'reason'  => $resp->error ?? 'Requested data is not accessible for your account.',
                ],
            ];
        }

        $data = $endpointType === 'count' ? $this->compactCountPayload($resp->data) : $resp->data;

        return [
            'module'        => $module,
            'endpoint_type' => $endpointType,
            'endpoint'      => $endpoint,
            'status'        => $resp->statusCode,
            'data'          => $data,
            'denial'        => null,
        ];
    }

    /**
     * @param array<string, mixed> $spec
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function resolveEndpointAndQueryParams(AppTier $tier, string $module, array $spec): array
    {
        $recordId = isset($spec['record_id']) && (int) $spec['record_id'] > 0 ? (int) $spec['record_id'] : null;
        $defaultType = $recordId !== null ? 'read' : 'list';
        $rawType = strtolower(trim((string) ($spec['endpoint_type'] ?? '')));
        $type = $rawType !== '' ? $rawType : $defaultType;

        return match (true) {
            $type === 'schema' => ['schema', "/api/v1/engine/{$module}/schema", []],
            $type === 'timeline' && $recordId !== null
                => ['timeline', "/api/v1/engine/{$module}/{$recordId}/timeline", []],
            $type === 'hierarchy' && $recordId !== null
                => ['hierarchy', "/api/v1/engine/{$module}/{$recordId}/hierarchy", []],
            $type === 'calendar_events'
                => ['calendar_events', $this->buildCalendarEventsEndpoint($module, $recordId), []],
            $type === 'read' && $recordId !== null
                => ['read', "/api/v1/records/{$module}/{$recordId}", []],
            default => [$type, "/api/v1/records/{$module}", $this->buildGridQueryParams($tier, $module, $spec, $type)],
        };
    }

    private function buildCalendarEventsEndpoint(string $module, ?int $recordId): string
    {
        return $recordId !== null
            ? "/api/v1/engine/{$module}/{$recordId}/calendar-events"
            : "/api/v1/engine/{$module}/calendar-events";
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private function buildGridQueryParams(AppTier $tier, string $module, array $spec, string $type): array
    {
        $maxRows = $this->limitsConfig->maxApiSampleRows($tier);
        $params = [
            'limit' => $type === 'count' ? 1 : min($maxRows, max(1, (int) ($spec['limit'] ?? 15))),
        ];
        if ($type === 'count') {
            $params['fields'] = 'id';
        } elseif (isset($spec['fields']) && is_string($spec['fields']) && trim($spec['fields']) !== '') {
            $params['fields'] = trim($spec['fields']);
        }

        if (isset($spec['filter_id']) && (int) $spec['filter_id'] > 0) {
            $params['filter_id'] = (int) $spec['filter_id'];
        }
        if (isset($spec['sort']) && is_string($spec['sort']) && preg_match(self::IDENTIFIER_REGEX, $spec['sort'])) {
            $params['sort'] = $spec['sort'];
        }
        $dir = strtoupper(trim((string) ($spec['dir'] ?? '')));
        if (in_array($dir, ['ASC', 'DESC'], true)) {
            $params['dir'] = $dir;
        }

        $this->appendColumnFilters($params, $module, $spec);

        return $params;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $spec
     */
    private function appendColumnFilters(array &$params, string $module, array $spec): void
    {
        $hasExplicitFilter = false;
        if (is_array($spec['filters'] ?? null)) {
            foreach ($spec['filters'] as $col => $val) {
                $pair = $this->sanitizeFilterPair($col, $val);
                if ($pair !== null) {
                    $params['filter_' . $pair[0]] = $pair[1];
                    $hasExplicitFilter = true;
                }
            }
        }

        $legacySearch = isset($spec['search']) ? trim((string) $spec['search']) : '';
        if (!$hasExplicitFilter && $legacySearch !== '') {
            $fallbackCol = $this->guessPrimaryTextColumn($module);
            $params['filter_' . $fallbackCol] = $legacySearch;
        }
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function sanitizeFilterPair(mixed $col, mixed $val): ?array
    {
        if (!is_string($col) || (!is_string($val) && !is_numeric($val))) {
            return null;
        }
        $cleanCol = trim($col);
        $cleanVal = trim((string) $val);
        if ($cleanCol === '' || $cleanVal === '' || preg_match(self::IDENTIFIER_REGEX, $cleanCol) !== 1) {
            return null;
        }

        return [$cleanCol, $cleanVal];
    }

    private function guessPrimaryTextColumn(string $module): string
    {
        return match (true) {
            $module === 'users'        => 'username',
            $module === 'contacts'     => 'last_name',
            in_array($module, ['tickets', 'calendar', 'mail_templates', 'mail_queue'], true) => 'subject',
            str_starts_with($module, 'logs_') => 'created_at',
            default                    => 'name',
        };
    }

    /**
     * @param array<string, mixed> $rawData
     * @return array<string, mixed>
     */
    private function compactCountPayload(array $rawData): array
    {
        $rows = [];
        if (is_array($rawData['records'] ?? null)) {
            $rows = $rawData['records'];
        } elseif (is_array($rawData['items'] ?? null)) {
            $rows = $rawData['items'];
        }

        return [
            'total'         => isset($rawData['total']) ? (int) $rawData['total'] : count($rows),
            'status_counts' => is_array($rawData['status_counts'] ?? null) ? $rawData['status_counts'] : [],
        ];
    }
}
