<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\RecordLifecycleHookRegistry;
use App\Core\Engine\Application\Service\UniversalRecordSecurityPolicy;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Service\WorkflowEngineInterface;

/**
 * Re-applies non-field credential stripping, identity privilege ceiling, profile field-level
 * write capabilities (`canField`), and Helpdesk `company_id` tenant isolation AFTER
 * `before_create` and `before_update` hooks execute (`#172`).
 */
final readonly class PostHookPayloadSanitizer
{
    /** @var list<string> Physical credential, secret, and immutable primary-key columns never writable via hooks. */
    public const array FORBIDDEN_HOOK_COLUMNS = [
        'id',
        'password_hash',
        'mfa_secret',
        'mfa_recovery_codes',
        'two_factor_secret',
        'api_key_hash',
        'token_hash',
        'remember_token',
        'reset_token_hash',
        'unlock_token_hash',
    ];

    public function __construct(
        private PermissionGuard $guard,
        private UniversalRecordSecurityPolicy $securityPolicy,
    ) {
    }

    /**
     * Executes `before_create` hooks and re-sanitizes hook-mutated fields.
     *
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $data
     * @return array<string, mixed>
     */
    public function runBeforeCreate(
        ?WorkflowEngineInterface $workflowEngine,
        ModuleMetadata $module,
        array $fields,
        array $data,
        PermissionContext $context,
    ): array {
        if ($workflowEngine === null) {
            return $data;
        }
        [$trustedBase, $postHook] = $this->dispatchHookPhases(
            $workflowEngine,
            $module->name,
            'before_create',
            $data,
            null,
            $context
        );

        return $this->sanitizePostHookResult(
            $module,
            $fields,
            ['pre' => $data, 'trusted' => $trustedBase, 'post' => $postHook, 'snapshot' => null],
            $context,
            true
        );
    }

    /**
     * Executes `before_update` hooks, strips transient `items`, and re-sanitizes hook-mutated fields.
     *
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $data
     * @param array<string, mixed>      $hookInput
     * @param array<string, mixed>      $snapshot
     * @return array<string, mixed>
     */
    public function runBeforeUpdate(
        ?WorkflowEngineInterface $workflowEngine,
        ModuleMetadata $module,
        array $fields,
        array $data,
        array $hookInput,
        array $snapshot,
        PermissionContext $context,
    ): array {
        if ($workflowEngine === null) {
            return $data;
        }
        [$trustedBase, $postHook] = $this->dispatchHookPhases(
            $workflowEngine,
            $module->name,
            'before_update',
            $hookInput,
            $snapshot,
            $context
        );
        unset($trustedBase['items'], $postHook['items']);

        return $this->sanitizePostHookResult(
            $module,
            $fields,
            ['pre' => $data, 'trusted' => $trustedBase, 'post' => $postHook, 'snapshot' => $snapshot],
            $context,
            false
        );
    }

    /**
     * @param array<string, mixed>      $hookInput
     * @param array<string, mixed>|null $snapshot
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function dispatchHookPhases(
        WorkflowEngineInterface $workflowEngine,
        string $moduleName,
        string $phase,
        array $hookInput,
        ?array $snapshot,
        PermissionContext $context,
    ): array {
        if ($workflowEngine instanceof RecordLifecycleHookRegistry) {
            $afterDomain = $workflowEngine->executeDomainBeforeOnly(
                $moduleName,
                $phase,
                $hookInput,
                $snapshot,
                $context
            );
            $afterWf = $workflowEngine->executeInnerWorkflowBeforeOnly(
                $moduleName,
                $phase,
                $afterDomain,
                $snapshot,
                $context
            );

            return [$afterDomain, $afterWf];
        }

        return [$hookInput, $workflowEngine->executeBeforeHook($moduleName, $phase, $hookInput, $snapshot, $context)];
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array{
     *     pre: array<string, mixed>,
     *     trusted: array<string, mixed>,
     *     post: array<string, mixed>,
     *     snapshot: array<string, mixed>|null
     * } $states
     * @return array<string, mixed>
     */
    private function sanitizePostHookResult(
        ModuleMetadata $module,
        array $fields,
        array $states,
        PermissionContext $context,
        bool $isCreate,
    ): array {
        [$preHookData, $trustedBase, $postHook, $snapshot] = [
            $states['pre'],
            $states['trusted'],
            $states['post'],
            $states['snapshot'],
        ];
        $cleaned = $this->stripOrRevertForbiddenColumns($preHookData, $postHook);
        $allDiff = $this->extractChangedEntries($preHookData, $cleaned);
        if ($allDiff !== []) {
            $this->guard->assertIdentityPrivilegeCeiling($module, $context, $allDiff, $snapshot ?? []);
        }

        $wfDiff = $this->extractChangedEntries($trustedBase, $cleaned);
        if ($wfDiff !== []) {
            $allowedWfDiff = $this->securityPolicy->sanitizeWriteFields($module->name, $wfDiff, $context);
            foreach (array_keys($wfDiff) as $changedKey) {
                if (!array_key_exists($changedKey, $allowedWfDiff)) {
                    if (array_key_exists($changedKey, $trustedBase)) {
                        $cleaned[$changedKey] = $trustedBase[$changedKey];
                    } else {
                        unset($cleaned[$changedKey]);
                    }
                }
            }
        }

        $this->securityPolicy->enforceHelpdeskWriteCompanyScope($module->name, $fields, $cleaned, $context, $isCreate);

        return $cleaned;
    }

    /**
     * @param array<string, mixed> $preHookData
     * @param array<string, mixed> $postHook
     * @return array<string, mixed>
     */
    private function stripOrRevertForbiddenColumns(array $preHookData, array $postHook): array
    {
        foreach (array_keys($postHook) as $key) {
            $normalized = strtolower((string) $key);
            if (!in_array($normalized, self::FORBIDDEN_HOOK_COLUMNS, true)) {
                continue;
            }
            if (array_key_exists($key, $preHookData)) {
                $postHook[$key] = $preHookData[$key];
            } else {
                unset($postHook[$key]);
            }
        }

        return $postHook;
    }

    /**
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $candidate
     * @return array<string, mixed>
     */
    private function extractChangedEntries(array $baseline, array $candidate): array
    {
        $changed = [];
        foreach ($candidate as $key => $value) {
            if (!array_key_exists($key, $baseline) || $baseline[$key] !== $value) {
                $changed[(string) $key] = $value;
            }
        }

        return $changed;
    }
}
