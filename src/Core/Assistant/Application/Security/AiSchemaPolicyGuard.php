<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Service\EngineModuleTierGuard;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiHardPolicy;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Enforces deterministic AI Schema guardrails, strict single-tier isolation (`$currentTier` only),
 * read-only log immutability, and protected column bans BEFORE any API sub-request or proposal.
 *
 * @package App\Core\Assistant\Application\Security
 */
final readonly class AiSchemaPolicyGuard
{
    private const array SCHEMA_BUILDER_MODULES = [
        'system_modules',
        'system_fields',
        'system_sections',
        'system_picklists',
        'system_relations_1m',
        'system_relations_mm',
        'system_prefixes',
    ];

    private const array FORBIDDEN_PAYLOAD_KEYS = [
        'is_superuser',
        'password',
        'password_hash',
        'mfa_secret',
        'mfa_recovery_codes',
        'api_key',
        'api_key_hash',
        'token_hash',
        'is_ai_agent',
        'ai_integration_id',
        'ai_hard_policy_json',
        'ai_schema_json',
        'allow_private_network',
    ];

    public function __construct(
        private EngineModuleTierGuard $moduleTierGuard = new EngineModuleTierGuard(),
    ) {
    }

    /**
     * Validates an AI-requested operation strictly within `$currentTier` and `$policy`.
     *
     * @param array<string, mixed> $payload
     */
    public function assertOperationPermitted(
        AppTier $currentTier,
        AiHardPolicy $policy,
        string $httpMethod,
        string $moduleName,
        ?string $requestedTargetTier = null,
        array $payload = [],
    ): AppTier {
        $method = strtoupper(trim($httpMethod));
        if (!in_array($method, ['GET', 'POST', 'PUT', 'DELETE'], true)) {
            throw AiCopilotException::policyDenied(sprintf('HTTP method "%s" is not permitted.', $method));
        }

        $cleanModule = strtolower(trim($moduleName));
        if ($cleanModule === '' || preg_match('/^[a-z0-9_]+$/', $cleanModule) !== 1) {
            throw AiCopilotException::policyDenied('Invalid target module identifier.');
        }

        $targetTier = $this->assertSingleTierBoundary($currentTier, $requestedTargetTier);
        if (
            !$this->moduleTierGuard->isModuleAllowedForTier($targetTier, $cleanModule)
            && !$currentTier->isControlPlane()
        ) {
            throw AiCopilotException::policyDenied(
                sprintf('Module "%s" is not available on tier "%s".', $cleanModule, $targetTier->value)
            );
        }

        if (in_array($cleanModule, $policy->excludedModules, true)) {
            throw AiCopilotException::policyDenied(
                sprintf('Module "%s" is restricted by the active AI Schema guardrails.', $cleanModule)
            );
        }
        if ($policy->allowedModules !== [] && !in_array($cleanModule, $policy->allowedModules, true)) {
            throw AiCopilotException::policyDenied(
                sprintf('Module "%s" is outside the allowed modules list of this AI Schema.', $cleanModule)
            );
        }

        if ($method !== 'GET') {
            $this->assertMutationAllowed($currentTier, $policy, $method, $cleanModule, $payload);
        }

        return $targetTier;
    }

    public function resolveEffectiveConfirmationMode(
        AiHardPolicy $policy,
        string $httpMethod,
        string $moduleName,
    ): string {
        $method = strtoupper(trim($httpMethod));
        $cleanMod = strtolower(trim($moduleName));
        if ($method === 'DELETE' || in_array($cleanMod, self::SCHEMA_BUILDER_MODULES, true)) {
            return 'double_confirm';
        }

        return $policy->confirmationMode === 'double_confirm' ? 'double_confirm' : 'single_confirm';
    }

    private function assertSingleTierBoundary(AppTier $currentTier, ?string $requestedTargetTier): AppTier
    {
        if ($requestedTargetTier === null || trim($requestedTargetTier) === '') {
            return $currentTier;
        }
        $parsed = AppTier::tryFromProfile(trim($requestedTargetTier));
        if ($parsed === null) {
            throw AiCopilotException::policyDenied(sprintf('Unknown target tier "%s".', $requestedTargetTier));
        }
        if ($parsed !== $currentTier) {
            throw AiCopilotException::policyDenied(sprintf(
                'AI Copilot operates strictly within active tier "%s". Switch the active tier first to access "%s".',
                $currentTier->value,
                $parsed->value
            ));
        }

        return $currentTier;
    }

    /** @param array<string, mixed> $payload */
    private function assertMutationAllowed(
        AppTier $currentTier,
        AiHardPolicy $policy,
        string $method,
        string $cleanModule,
        array $payload,
    ): void {
        if (AiHardPolicy::isImmutableReadOnlyModule($cleanModule)) {
            throw AiCopilotException::policyDenied(
                sprintf('Module "%s" is read-only and cannot be mutated via AI Copilot.', $cleanModule)
            );
        }
        if (
            in_array($cleanModule, self::SCHEMA_BUILDER_MODULES, true)
            && (!$currentTier->isControlPlane() || !$policy->allowSchemaBuilder)
        ) {
            throw AiCopilotException::policyDenied(
                'Schema builder mutations are disabled in the active AI Schema guardrails.'
            );
        }

        match ($method) {
            'POST'   => $policy->allowCreate
                ?: throw AiCopilotException::policyDenied('Record creation is disabled in this AI Schema.'),
            'PUT'    => $policy->allowUpdate
                ?: throw AiCopilotException::policyDenied('Record modification is disabled in this AI Schema.'),
            'DELETE' => $policy->allowDelete
                ?: throw AiCopilotException::policyDenied('Record deletion is disabled in this AI Schema.'),
            default  => null,
        };

        $this->assertNoForbiddenPayloadKeys($payload);
    }

    /** @param array<string, mixed> $payload */
    private function assertNoForbiddenPayloadKeys(array $payload): void
    {
        foreach ($payload as $key => $val) {
            $norm = strtolower(trim((string) $key));
            if (in_array($norm, self::FORBIDDEN_PAYLOAD_KEYS, true)) {
                throw AiCopilotException::policyDenied(
                    sprintf('Field "%s" is security-sensitive and cannot be mutated via AI Copilot.', $norm)
                );
            }
            if (is_array($val)) {
                $this->assertNoForbiddenPayloadKeys($val);
            }
        }
    }
}
