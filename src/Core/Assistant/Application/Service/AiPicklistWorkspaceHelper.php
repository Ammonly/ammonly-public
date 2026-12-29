<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Schema\DefaultAiSchemaFactory;
use App\Core\Assistant\Application\Security\AiSchemaPolicyGuard;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiHardPolicy;
use App\Core\Assistant\Domain\Repository\AssistantWorkspaceRepositoryInterface;
use App\Core\Assistant\Infrastructure\Repository\SqlAssistantWorkspaceRepository;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Prepares interactive dictionary (`system_picklists`) value review descriptors for AI Copilot.
 *
 * Enforces `panel` tier isolation, `allowSchemaBuilder`, `PermissionGuard` (`canView` + `canAction`),
 * system-picklist immutability (`is_system = 0`), and existing-value duplicate detection.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiPicklistWorkspaceHelper
{
    private AssistantWorkspaceRepositoryInterface $repository;

    public function __construct(
        PDO|AssistantWorkspaceRepositoryInterface $pdo,
        private PermissionGuard $permissionGuard,
        private AiSchemaPolicyGuard $policyGuard,
    ) {
        $this->repository = $pdo instanceof PDO ? new SqlAssistantWorkspaceRepository($pdo) : $pdo;
    }

    /**
     * @param array<string, mixed> $rawAction
     * @return array<string, mixed>
     */
    public function buildPicklistValueAction(
        AppTier $tier,
        PermissionContext $ctx,
        AiHardPolicy $policy,
        array $rawAction,
    ): array {
        $this->policyGuard->assertOperationPermitted($tier, $policy, 'POST', 'system_picklists');
        if (
            !$this->permissionGuard->canView($ctx, 'system_picklists')
            || !$this->permissionGuard->canAction($ctx, 'create', 'system_picklists')
        ) {
            throw AiCopilotException::policyDenied(
                'Your account is not permitted to add dictionary values in system_picklists.',
                'ai_bola_denied'
            );
        }

        $picklist = $this->findTargetPicklist($tier->prefix(), $rawAction);
        if ((int) ($picklist['is_system'] ?? 0) === 1) {
            throw AiCopilotException::policyDenied(
                sprintf('Picklist "%s" is a locked system dictionary and cannot be modified.', $picklist['label'])
            );
        }

        $picklistId = (int) $picklist['id'];
        $existingValues = $this->repository->listPicklistValues($tier->prefix(), $picklistId);
        $payload = DefaultAiSchemaFactory::extractMergedPayload($rawAction);
        $label = trim((string) ($rawAction['value_label'] ?? $payload['label'] ?? ''));
        if ($label === '') {
            throw AiCopilotException::policyDenied('A non-empty dictionary value label is required.');
        }

        $rawSlug = trim((string) ($rawAction['value_key'] ?? $payload['value'] ?? ''));
        $valueSlug = $rawSlug !== '' ? $rawSlug : $this->slugifyPicklistValue($label);
        $color = trim((string) ($payload['color'] ?? $rawAction['color'] ?? ''));
        $icon = trim((string) ($payload['icon_class'] ?? $rawAction['icon_class'] ?? ''));
        $warnings = $this->checkDuplicateWarnings($existingValues, $label, $valueSlug);

        return [
            'action_type'     => 'picklist_value',
            'mode'            => 'create',
            'http_method'     => 'POST',
            'module'          => 'system_picklists',
            'picklist_id'     => $picklistId,
            'picklist_name'   => (string) ($picklist['name'] ?? ''),
            'picklist_label'  => (string) ($picklist['label'] ?? $picklist['name'] ?? ('#' . $picklistId)),
            'existing_values' => $existingValues,
            'proposed_value'  => [
                'label'       => $label,
                'value'       => $valueSlug,
                'short_code'  => trim((string) ($payload['short_code'] ?? '')) ?: null,
                'color'       => $color !== '' ? $color : null,
                'icon_class'  => $icon !== '' ? $icon : null,
                'is_default'  => !empty($payload['is_default']) ? 1 : 0,
                'is_active'   => 1,
                'is_editable' => 1,
            ],
            'save_endpoint'   => "/htmx/engine/system_picklists/{$picklistId}/values",
            'api_endpoint'    => "/api/v1/engine/system_picklists/{$picklistId}/values",
            'manage_url'      => "/system/picklists/{$picklistId}",
            'warnings'        => $warnings,
            'summary'         => sprintf('Add value "%s" to dictionary "%s"', $label, (string) $picklist['label']),
        ];
    }

    /**
     * @param array<string, mixed> $rawAction
     * @return array<string, mixed>
     */
    private function findTargetPicklist(string $prefix, array $rawAction): array
    {
        if (!$this->repository->hasPicklistCatalog($prefix)) {
            throw AiCopilotException::policyDenied('Picklist catalog is not available on this tier.');
        }
        $rows = $this->repository->listPicklists($prefix, 300);

        $wantId = (int) ($rawAction['picklist_id'] ?? ($rawAction['payload']['picklist_id'] ?? 0));
        $wantName = mb_strtolower(trim((string) ($rawAction['picklist_name'] ?? '')), 'UTF-8');
        $matched = $this->matchPicklistRow($rows, $wantId, $wantName);
        if ($matched !== null) {
            return $matched;
        }

        $displayTarget = $wantName !== '' ? $wantName : ('#' . $wantId);
        throw AiCopilotException::policyDenied(
            sprintf('Dictionary "%s" was not found in system_picklists.', $displayTarget)
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return ?array<string, mixed>
     */
    private function matchPicklistRow(array $rows, int $wantId, string $wantName): ?array
    {
        foreach ($rows as $r) {
            $id = (int) ($r['id'] ?? 0);
            $name = mb_strtolower(trim((string) ($r['name'] ?? '')), 'UTF-8');
            $lbl = mb_strtolower(trim((string) ($r['label'] ?? '')), 'UTF-8');
            if (($wantId > 0 && $id === $wantId) || ($wantName !== '' && ($name === $wantName || $lbl === $wantName))) {
                return $r;
            }
        }
        foreach ($wantName !== '' ? $rows : [] as $r) {
            $hay = mb_strtolower(((string) ($r['name'] ?? '')) . ' ' . ((string) ($r['label'] ?? '')), 'UTF-8');
            if (str_contains($hay, $wantName)) {
                return $r;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $existingValues
     * @return list<string>
     */
    private function checkDuplicateWarnings(array $existingValues, string $label, string $slug): array
    {
        $normLbl = mb_strtolower($label, 'UTF-8');
        $normSlug = mb_strtolower($slug, 'UTF-8');
        foreach ($existingValues as $item) {
            if (
                mb_strtolower((string) ($item['label'] ?? ''), 'UTF-8') === $normLbl
                || mb_strtolower((string) ($item['value'] ?? ''), 'UTF-8') === $normSlug
            ) {
                return [sprintf('Value "%s" (%s) already exists in this dictionary.', $label, $slug)];
            }
        }

        return [];
    }

    private function slugifyPicklistValue(string $label): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $label);
        $base = strtolower((string) ($ascii !== false ? $ascii : $label));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', $base), '_');

        return $slug !== '' ? substr($slug, 0, 64) : 'val_' . substr(bin2hex(random_bytes(3)), 0, 6);
    }
}
