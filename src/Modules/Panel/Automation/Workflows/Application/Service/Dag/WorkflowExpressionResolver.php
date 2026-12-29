<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;

/**
 * Safe n8n-Inspired Expression & Dynamic Variable Resolver (`{{ $json.field }}`, `{{ $node["1"].field }}`).
 *
 * Resolves dynamic expressions without `eval()` across:
 * - `$json.<path>` or `<field>` -> Active record data (`$execContext->currentData`)
 * - `$prev.<path>`              -> Previous snapshot before update (`$execContext->previousSnapshot`)
 * - `$node["<id>"].<path>` or `$node.<id>.<path>` -> Output trace of any executed node (`$execContext->nodeOutputs`)
 * - `$workflow.id`, `$workflow.name`, `$workflow.target_module`, `$workflow.trigger_type`
 * - `$run.id`, `$run.trigger_type`, `$run.module_name`, `$run.record_id`, `$run.actor_id`
 * - `$now` (UTC ISO-8601 / SQL timestamp), `$today` (`Y-m-d`)
 * - Pipe filters: `|upper`, `|lower`, `|trim`, `|length`, `|json`, `|default('fallback')`
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\Service\Dag
 */
final readonly class WorkflowExpressionResolver
{
    /**
     * Resolves expressions inside a scalar, string, or nested array value.
     */
    public function resolveValue(
        mixed                    $raw,
        WorkflowExecutionContext $execContext,
        ?Workflow                $workflow = null
    ): mixed {
        if (is_array($raw)) {
            $resolved = [];
            foreach ($raw as $k => $v) {
                $resolved[$k] = $this->resolveValue($v, $execContext, $workflow);
            }

            return $resolved;
        }

        if (!is_string($raw) || !str_contains($raw, '{{')) {
            return $raw;
        }

        return $this->resolveStringExpression($raw, $execContext, $workflow);
    }

    private function resolveStringExpression(
        string $raw,
        WorkflowExecutionContext $execContext,
        ?Workflow $workflow
    ): mixed {
        // Exact single-token expression `{{ ... }}` can preserve non-string return types (int, bool, array)
        if (preg_match('/^\s*\{\{\s*(.+?)\s*\}\}\s*$/s', $raw, $exactMatch) === 1
            && substr_count($raw, '{{') === 1
        ) {
            return $this->evaluateExpressionToken($exactMatch[1], $execContext, $workflow);
        }

        return (string) preg_replace_callback(
            '/\{\{\s*(.+?)\s*\}\}/s',
            fn(array $matches): string => $this->stringifyResolvedValue(
                $this->evaluateExpressionToken($matches[1], $execContext, $workflow)
            ),
            $raw
        );
    }

    private function stringifyResolvedValue(mixed $val): string
    {
        if (is_bool($val)) {
            return $val ? 'true' : 'false';
        }
        if (is_array($val)) {
            return (string) json_encode($val, JSON_UNESCAPED_UNICODE);
        }

        return (string) ($val ?? '');
    }

    /**
     * Evaluates a single expression token (with optional pipe filters `expr | filter1 | filter2`).
     */
    public function evaluateExpressionToken(
        string                   $token,
        WorkflowExecutionContext $execContext,
        ?Workflow                $workflow = null
    ): mixed {
        $segments = array_map('trim', explode('|', $token));
        $baseExpr = array_shift($segments) ?? '';

        $value = $this->resolveBasePath($baseExpr, $execContext, $workflow);

        foreach ($segments as $filter) {
            $value = $this->applyFilter($filter, $value);
        }

        return $value;
    }

    private function resolveBasePath(
        string                   $expr,
        WorkflowExecutionContext $execContext,
        ?Workflow                $workflow
    ): mixed {
        $trimmed = trim($expr);
        $builtin = match ($trimmed) {
            ''       => '',
            '$now'   => gmdate('Y-m-d H:i:s'),
            '$today' => gmdate('Y-m-d'),
            default  => null,
        };
        if ($builtin !== null) {
            return $builtin;
        }

        // Normalize bracket syntax `$node["3"].target_payload.subject` -> `$node.3.target_payload.subject`
        $normalized = ltrim((string) preg_replace('/\[\s*["\']?([^"\'\]]+)["\']?\s*\]/', '.$1', $trimmed), '.');
        $parts = explode('.', $normalized);
        $rootMap = $this->resolveRootContextMap($parts[0], $execContext, $workflow);
        if ($rootMap !== null) {
            $rest = array_slice($parts, 1);

            return $rest === [] ? $rootMap : $this->dig($rootMap, $rest);
        }

        // Shorthand `{{ subject }}` or `{{ contact.email }}` resolves directly from currentData
        return $this->dig($execContext->currentData, $parts);
    }

    /** @return array<string|int, mixed>|null */
    private function resolveRootContextMap(
        string $root,
        WorkflowExecutionContext $execContext,
        ?Workflow $workflow
    ): ?array {
        return match ($root) {
            '$json'     => $execContext->currentData,
            '$prev'     => $execContext->previousSnapshot ?? [],
            '$node'     => $execContext->nodeOutputs,
            '$workflow' => $this->buildWorkflowMetaMap($execContext, $workflow),
            '$run'      => [
                'id'           => $execContext->runId,
                'trigger_type' => $execContext->triggerType,
                'module_name'  => $execContext->moduleName,
                'record_id'    => $execContext->recordId,
                'actor_id'     => $execContext->actorUserId,
            ],
            default     => null,
        };
    }

    /** @return array<string, mixed> */
    private function buildWorkflowMetaMap(WorkflowExecutionContext $execContext, ?Workflow $workflow): array
    {
        if ($workflow === null) {
            return [
                'id'            => $execContext->workflowId,
                'name'          => '',
                'target_module' => $execContext->moduleName,
                'trigger_type'  => $execContext->triggerType,
            ];
        }

        return [
            'id'            => $workflow->id ?? $execContext->workflowId,
            'name'          => $workflow->name,
            'target_module' => $workflow->targetModule,
            'trigger_type'  => $workflow->triggerType,
        ];
    }

    /**
     * @param array<string|int, mixed> $source
     * @param list<string>             $path
     */
    private function dig(array $source, array $path): mixed
    {
        $cursor = $source;
        foreach ($path as $segment) {
            if ($segment === 'json' && is_array($cursor) && !array_key_exists('json', $cursor)) {
                // n8n compatibility: `$node["2"].json.subject` maps to `target_payload` or `output_snapshot`
                if (isset($cursor['target_payload']) && is_array($cursor['target_payload'])) {
                    $cursor = $cursor['target_payload'];
                } elseif (isset($cursor['output_snapshot']) && is_array($cursor['output_snapshot'])) {
                    $cursor = $cursor['output_snapshot'];
                }
                continue;
            }

            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return null;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    private function applyFilter(string $filter, mixed $value): mixed
    {
        if (preg_match('/^default\(\s*["\']?(.*?)["\']?\s*\)$/i', $filter, $m) === 1) {
            return ($value === null || $value === '') ? $m[1] : $value;
        }

        return match (strtolower($filter)) {
            'upper', 'uppercase' => is_scalar($value) ? mb_strtoupper((string) $value, 'UTF-8') : $value,
            'lower', 'lowercase' => is_scalar($value) ? mb_strtolower((string) $value, 'UTF-8') : $value,
            'trim'               => is_scalar($value) ? trim((string) $value) : $value,
            'int', 'integer'     => is_numeric($value) ? (int) $value : 0,
            'length', 'count'    => $this->computeValueLength($value),
            'json'               => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
            default              => $value,
        };
    }

    private function computeValueLength(mixed $value): int
    {
        if (is_array($value)) {
            return count($value);
        }

        return is_scalar($value) ? mb_strlen((string) $value, 'UTF-8') : 0;
    }
}
