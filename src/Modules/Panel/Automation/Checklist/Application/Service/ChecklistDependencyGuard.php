<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistItemDefinition;
use App\Modules\Panel\Automation\Checklist\Domain\Repository\ChecklistRepositoryInterface;

/**
 * Validates `parent_id` and `depends_on_id` references on `checklist` definitions
 * to prevent self-references, cross-module links, and multi-hop dependency cycles.
 *
 * @package App\Modules\Panel\Automation\Checklist\Application\Service
 */
final readonly class ChecklistDependencyGuard
{
    private const int MAX_CHAIN_DEPTH = 50;
    private const int MAX_CONDITION_RULES = 25;
    private const array ALLOWED_OPERATORS = [
        '=', '!=', '<>', '>', '>=', '<', '<=',
        'equals', 'not_equals', 'greater_than', 'greater_or_equal', 'less_than', 'less_or_equal',
        'contains', 'not_contains', 'starts_with', 'ends_with',
        'in', 'not_in', 'is_null', 'is_not_null', 'empty', 'not_empty',
    ];

    public function __construct(
        private ChecklistRepositoryInterface $checklistRepo
    ) {
    }

    /**
     * Returns field-keyed validation errors (`parent_id`, `depends_on_id`, condition JSON), or empty array when valid.
     *
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    public function validateChecklistPayload(
        array $payload,
        ?int $recordId,
        ?string $prefixOverride = null
    ): array {
        $errors = $this->validateConditionFields($payload);
        $targetModule = trim((string) ($payload['target_module'] ?? ''));
        $parentId = $this->extractPositiveInt($payload['parent_id'] ?? null);
        $dependsOnId = $this->extractPositiveInt($payload['depends_on_id'] ?? null);

        if ($parentId === null && $dependsOnId === null) {
            return $errors;
        }

        $itemsById = $this->indexModuleItems($targetModule, $prefixOverride);

        if ($parentId !== null) {
            $parentErr = $this->validateReference(
                fieldLabel: 'Parent item',
                referencedId: $parentId,
                recordId: $recordId,
                targetModule: $targetModule,
                itemsById: $itemsById,
                chainExtractor: static fn(ChecklistItemDefinition $item): ?int => $item->parentId,
                prefixOverride: $prefixOverride
            );
            if ($parentErr !== null) {
                $errors['parent_id'] = $parentErr;
            }
        }

        if ($dependsOnId !== null) {
            $depErr = $this->validateReference(
                fieldLabel: 'Prerequisite item',
                referencedId: $dependsOnId,
                recordId: $recordId,
                targetModule: $targetModule,
                itemsById: $itemsById,
                chainExtractor: static fn(ChecklistItemDefinition $item): ?int => $item->dependsOnId,
                prefixOverride: $prefixOverride
            );
            if ($depErr !== null) {
                $errors['depends_on_id'] = $depErr;
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private function validateConditionFields(array $payload): array
    {
        $errors = [];
        $fields = [
            'visibility_conditions' => 'Visibility conditions',
            'completion_conditions' => 'Completion conditions',
        ];
        foreach ($fields as $key => $label) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }
            $err = $this->validateSingleConditionPayload($payload[$key], $label);
            if ($err !== null) {
                $errors[$key] = $err;
            }
        }

        return $errors;
    }

    private function validateSingleConditionPayload(mixed $raw, string $label): ?string
    {
        if ($raw === null || $raw === '' || $raw === '[]' || $raw === []) {
            return null;
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        $rules = $this->extractDecodedRules($decoded);
        if (!is_array($decoded) || !is_array($rules)) {
            return !is_array($decoded)
                ? sprintf('%s must be a valid JSON array of rules.', $label)
                : sprintf('%s JSON must contain a valid rules list.', $label);
        }

        return count($rules) > self::MAX_CONDITION_RULES
            ? sprintf('%s cannot exceed %d rules.', $label, self::MAX_CONDITION_RULES)
            : $this->validateRuleEntries($rules, $label);
    }

    private function extractDecodedRules(mixed $decoded): mixed
    {
        if (!is_array($decoded)) {
            return null;
        }

        return array_is_list($decoded) ? $decoded : ($decoded['rules'] ?? null);
    }

    /**
     * @param array<int|string, mixed> $rules
     */
    private function validateRuleEntries(array $rules, string $label): ?string
    {
        $error = null;
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                $error = sprintf('Each rule in %s must be an object.', strtolower($label));
                break;
            }
            $field = trim((string) ($rule['field'] ?? ''));
            $op = strtolower(trim((string) ($rule['operator'] ?? '')));
            if (preg_match('/^\w{1,64}$/', $field) !== 1) {
                $error = sprintf('%s contains an invalid field identifier.', $label);
                break;
            }
            if (!in_array($op, self::ALLOWED_OPERATORS, true)) {
                $error = sprintf('%s contains an unsupported operator "%s".', $label, $op);
                break;
            }
        }

        return $error;
    }

    /**
     * @param array<int, ChecklistItemDefinition>      $itemsById
     * @param callable(ChecklistItemDefinition): ?int $chainExtractor
     */
    private function validateReference(
        string $fieldLabel,
        int $referencedId,
        ?int $recordId,
        string $targetModule,
        array $itemsById,
        callable $chainExtractor,
        ?string $prefixOverride
    ): ?string {
        if ($recordId !== null && $referencedId === $recordId) {
            return sprintf('%s cannot reference itself.', $fieldLabel);
        }

        $targetItem = $itemsById[$referencedId] ?? $this->checklistRepo->findItemById($referencedId, $prefixOverride);
        if ($targetItem === null || ($targetModule !== '' && $targetItem->targetModule !== $targetModule)) {
            return $targetItem === null
                ? sprintf('%s #%d does not exist.', $fieldLabel, $referencedId)
                : sprintf('%s must belong to the "%s" module.', $fieldLabel, $targetModule);
        }

        return $recordId !== null && $this->detectsCycle($recordId, $referencedId, $itemsById, $chainExtractor)
            ? sprintf('%s creates a circular dependency.', $fieldLabel)
            : null;
    }

    /**
     * @param array<int, ChecklistItemDefinition>      $itemsById
     * @param callable(ChecklistItemDefinition): ?int $chainExtractor
     */
    private function detectsCycle(
        int $originId,
        int $startId,
        array $itemsById,
        callable $chainExtractor
    ): bool {
        $visited = [$originId => true];
        $cursor = $startId;
        $steps = 0;

        while ($cursor !== null && $steps < self::MAX_CHAIN_DEPTH) {
            if (isset($visited[$cursor])) {
                return true;
            }
            $visited[$cursor] = true;
            $node = $itemsById[$cursor] ?? null;
            $cursor = $node !== null ? $chainExtractor($node) : null;
            $steps++;
        }

        return false;
    }

    /**
     * @return array<int, ChecklistItemDefinition>
     */
    private function indexModuleItems(string $targetModule, ?string $prefixOverride): array
    {
        if ($targetModule === '') {
            return [];
        }

        $indexed = [];
        foreach ($this->checklistRepo->findItemsByModule($targetModule, false, $prefixOverride) as $item) {
            $indexed[$item->id] = $item;
        }

        return $indexed;
    }

    private function extractPositiveInt(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
