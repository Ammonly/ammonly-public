<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Evaluates rich filter conditions (Step 4 of Sync Wizard) against a record payload.
 *
 * Supports both structured condition arrays produced by the visual filter builder
 * (`[{"field": "company_id", "operator": "equals", "value": "5"}]` with `AND`/`OR` logic)
 * and legacy key-value flags (`{"is_helpdesk_enabled": 1, "require_sync_flag": true}`).
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncConditionEvaluator
{
    /**
     * Evaluates whether a record payload satisfies module filter criteria.
     *
     * @param array<string, mixed>     $payload        Record field values.
     * @param string|array<mixed>|null $filterCriteria Raw JSON or decoded array from `filter_criteria`.
     * @return bool True if record matches all/any configured conditions.
     */
    public function evaluate(array $payload, string|array|null $filterCriteria): bool
    {
        $parsed = $this->decodeCriteriaPayload($filterCriteria);
        if ($parsed === []) {
            return true;
        }

        $logic = strtoupper((string) ($parsed['logic'] ?? 'AND'));
        $results = $this->collectRuleResults($payload, $this->extractRawRules($parsed));
        if ($results === []) {
            return true;
        }

        return $logic === 'OR'
            ? in_array(true, $results, true)
            : !in_array(false, $results, true);
    }

    /**
     * Parses raw filter_criteria JSON into normalized structure `{logic: 'AND'|'OR', rules: list<array>}`.
     *
     * @param string|array<mixed>|null $filterCriteria
     * @return array{logic: string, rules: list<array{field: string, operator: string, value: mixed}>}
     */
    public function normalizeCriteria(string|array|null $filterCriteria): array
    {
        $parsed = $this->decodeCriteriaPayload($filterCriteria);
        if ($parsed === []) {
            return ['logic' => 'AND', 'rules' => []];
        }

        $logic = strtoupper((string) ($parsed['logic'] ?? 'AND')) === 'OR' ? 'OR' : 'AND';
        $rawRules = $this->extractRawRules($parsed);

        $rules = [];
        foreach ($rawRules as $r) {
            if (is_array($r) && !empty($r['field'])) {
                $rules[] = [
                    'field'    => (string) $r['field'],
                    'operator' => (string) ($r['operator'] ?? 'equals'),
                    'value'    => $r['value'] ?? '',
                ];
            }
        }

        return ['logic' => $logic, 'rules' => $rules];
    }

    /**
     * @param string|array<mixed>|null $filterCriteria
     * @return array<mixed>
     */
    private function decodeCriteriaPayload(string|array|null $filterCriteria): array
    {
        if ($filterCriteria === null || $filterCriteria === '' || $filterCriteria === '[]') {
            return [];
        }

        $parsed = is_string($filterCriteria) ? json_decode($filterCriteria, true) : $filterCriteria;

        return is_array($parsed) ? $parsed : [];
    }

    /**
     * @param array<mixed> $parsed
     * @return array<mixed>
     */
    private function extractRawRules(array $parsed): array
    {
        if (isset($parsed['rules']) && is_array($parsed['rules'])) {
            return $parsed['rules'];
        }

        return array_is_list($parsed) ? $parsed : $this->convertLegacyMapToRules($parsed);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<mixed>         $rules
     * @return list<bool>
     */
    private function collectRuleResults(array $payload, array $rules): array
    {
        $results = [];
        foreach ($rules as $rule) {
            if (is_array($rule) && !empty($rule['field'])) {
                $results[] = $this->evaluateSingleRule($payload, $rule);
            }
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $rule
     */
    private function evaluateSingleRule(array $payload, array $rule): bool
    {
        $field = (string) $rule['field'];
        $operator = strtolower((string) ($rule['operator'] ?? 'equals'));
        $expected = $rule['value'] ?? null;
        $actual = array_key_exists($field, $payload) ? $payload[$field] : null;

        return match ($operator) {
            'is_null', 'empty'         => $actual === null || $actual === '',
            'is_not_null', 'not_empty' => $actual !== null && $actual !== '',
            'equals', '='              => $this->compareEquals($actual, $expected),
            'not_equals', '!='         => !$this->compareEquals($actual, $expected),
            'contains', 'starts_with', 'ends_with' => $this->compareStringRule($actual, $expected, $operator),
            'greater_than', '>', 'less_than', '<', 'greater_or_equal', '>=', 'less_or_equal', '<='
                => $this->compareNumericRule($actual, $expected, $operator),
            'in'                       => $this->compareIn($actual, $expected),
            default                    => false,
        };
    }

    private function compareStringRule(mixed $actual, mixed $expected, string $operator): bool
    {
        if (!is_scalar($actual) || !is_scalar($expected)) {
            return false;
        }
        $haystack = strtolower((string) $actual);
        $needle = strtolower((string) $expected);

        return match ($operator) {
            'contains'    => str_contains($haystack, $needle),
            'starts_with' => str_starts_with($haystack, $needle),
            'ends_with'   => str_ends_with($haystack, $needle),
            default       => false,
        };
    }

    private function compareNumericRule(mixed $actual, mixed $expected, string $operator): bool
    {
        if (!is_numeric($actual) || !is_numeric($expected)) {
            return false;
        }
        $left = (float) $actual;
        $right = (float) $expected;

        return match ($operator) {
            'greater_than', '>'      => $left > $right,
            'less_than', '<'         => $left < $right,
            'greater_or_equal', '>=' => $left >= $right,
            'less_or_equal', '<='    => $left <= $right,
            default                  => false,
        };
    }

    private function compareEquals(mixed $actual, mixed $expected): bool
    {
        if (is_bool($expected) || is_bool($actual)) {
            $normActual = $this->normalizeStrictBoolean($actual);
            $normExpected = $this->normalizeStrictBoolean($expected);

            return $normActual !== null && $normExpected !== null && $normActual === $normExpected;
        }

        $result = false;
        if (is_numeric($actual) && is_numeric($expected)) {
            $result = (float) $actual === (float) $expected;
        } elseif ($actual === null || $expected === null) {
            $result = $actual === $expected;
        } else {
            $result = strtolower(trim((string) $actual)) === strtolower(trim((string) $expected));
        }

        return $result;
    }

    private function normalizeStrictBoolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $normalized = is_string($value) ? strtolower(trim($value)) : $value;

        return match ($normalized) {
            1, '1', 'true'  => true,
            0, '0', 'false' => false,
            default         => null,
        };
    }

    private function compareIn(mixed $actual, mixed $expected): bool
    {
        $list = is_array($expected)
            ? $expected
            : array_map('trim', explode(',', (string) $expected));

        foreach ($list as $item) {
            if ($this->compareEquals($actual, $item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $legacy
     * @return list<array{field: string, operator: string, value: mixed}>
     */
    private function convertLegacyMapToRules(array $legacy): array
    {
        $rules = [];
        foreach ($legacy as $key => $val) {
            if (in_array($key, ['require_sync_flag', 'exclude_internal_comments', 'logic'], true)) {
                continue;
            }
            $rules[] = [
                'field'    => (string) $key,
                'operator' => 'equals',
                'value'    => $this->stringifyLegacyRuleValue($val),
            ];
        }

        return $rules;
    }

    private function stringifyLegacyRuleValue(mixed $val): string
    {
        if (is_bool($val)) {
            return $val ? '1' : '0';
        }

        return (string) $val;
    }
}
