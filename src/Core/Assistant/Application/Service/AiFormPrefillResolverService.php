<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Resolves human-friendly AI prefill values, field aliases/labels, picklist options,
 * BOLA-filtered 1:M and polymorphic (`UIType 7008`) relation IDs + display labels (`TomSelect`),
 * and optional company registry fields.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiFormPrefillResolverService
{
    private const array REGISTRY_CANDIDATE_MODULES = ['companies', 'contractors', 'vendors', 'customers'];
    private const array TAX_ID_KEYS = ['tax_identifier', 'nip', 'vat_id', 'tax_id'];
    private const array PICKLIST_UITYPES = [
        UiTypeId::SingleSelect->value,
        UiTypeId::MultiSelect->value,
        UiTypeId::SpecialAccess->value,
    ];
    private const array PICKLIST_UITYPE_NAMES = [
        'single_select', 'multi_select', 'picklist', 'special_access', 'badge_status',
    ];
    private const array RELATION_UITYPES = [
        UiTypeId::EntityReference->value,
        UiTypeId::UserReference->value,
        UiTypeId::Relation1mPicklist->value,
    ];
    private const array RELATION_UITYPE_NAMES = [
        'relation_1m', 'entity_reference', 'autocomplete', 'user_reference', 'multi_user_reference',
    ];

    private AiPolymorphicRelationResolver $polyResolver;

    public function __construct(
        private TierApiClientInterface $apiClient,
        private AiRelationAndAliasMatcher $matcher = new AiRelationAndAliasMatcher(),
        ?AiPolymorphicRelationResolver $polyResolver = null,
    ) {
        $this->polyResolver = $polyResolver ?? new AiPolymorphicRelationResolver($this->apiClient, $this->matcher);
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @param array<string, mixed> $pageContext
     * @return array{
     *     payload: array<string, mixed>,
     *     relation_labels: array<string, array{id: int, label: string, target_module?: string}>,
     *     warnings: list<string>
     * }
     */
    public function resolvePrefill(
        AppTier $tier,
        string $moduleName,
        array $rawPayload,
        array $pageContext = [],
        string $userPrompt = '',
    ): array {
        $payload = $this->enrichFromCompanyRegistryIfApplicable($tier, $moduleName, $rawPayload);
        $schemaFields = $this->fetchSchemaFieldsMap($tier, $moduleName);
        if ($schemaFields === []) {
            return ['payload' => $payload, 'relation_labels' => [], 'warnings' => []];
        }
        $normResult = $this->matcher->normalizePayloadWithModuleHints($payload, $schemaFields);
        $moduleHints = $normResult['module_hints'];
        $turnScope = ['module' => $moduleName, 'prompt' => $userPrompt, 'page' => $pageContext];
        $resolvedPayload = [];
        $relationLabels = [];
        $warnings = [];

        foreach ($normResult['payload'] as $key => $rawVal) {
            $entry = $this->resolveSingleFieldPrefill(
                $tier, $key, $rawVal, $schemaFields[$key] ?? null, $moduleHints[$key] ?? '', $turnScope
            );
            $resolvedPayload[$key] = $entry['value'];
            if ($entry['label_entry'] !== null) {
                $relationLabels[$key] = $entry['label_entry'];
            }
            if ($entry['warning'] !== null) {
                $warnings[] = $entry['warning'];
            }
        }
        $this->polyResolver->applyImplicitHints(
            $tier, $schemaFields, $turnScope, $resolvedPayload, $relationLabels
        );
        $this->populateDefaultCodeKeyPrefill($moduleName, $schemaFields, $resolvedPayload);

        return [
            'payload'         => $resolvedPayload,
            'relation_labels' => $relationLabels,
            'warnings'        => $warnings,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $schemaFields
     * @param array<string, mixed>                $resolvedPayload
     */
    private function populateDefaultCodeKeyPrefill(
        string $moduleName,
        array $schemaFields,
        array &$resolvedPayload,
    ): void {
        if (
            ModuleMetadata::matchesBootstrapCapability($moduleName, 'slug_from_label')
            && isset($schemaFields['name'])
            && trim((string) ($resolvedPayload['name'] ?? '')) === ''
            && trim((string) ($resolvedPayload['label'] ?? '')) !== ''
        ) {
            $resolvedPayload['name'] = ModuleMetadata::slugifyCodeKey((string) $resolvedPayload['label']);
        }
        if (
            ModuleMetadata::matchesBootstrapCapability($moduleName, 'widget_key_from_title')
            && isset($schemaFields['widget_key'])
            && trim((string) ($resolvedPayload['widget_key'] ?? '')) === ''
            && trim((string) ($resolvedPayload['title'] ?? '')) !== ''
        ) {
            $resolvedPayload['widget_key'] = ModuleMetadata::slugifyCodeKey((string) $resolvedPayload['title']);
        }
    }

    /**
     * @param ?array<string, mixed>                                             $fieldMeta
     * @param array{module: string, prompt: string, page: array<string, mixed>} $turnScope
     * @return array{
     *     value: mixed,
     *     label_entry: ?array{id: int, label: string, target_module?: string},
     *     warning: ?string
     * }
     */
    private function resolveSingleFieldPrefill(
        AppTier $tier,
        string $key,
        mixed $rawVal,
        ?array $fieldMeta,
        string $keyHintMod,
        array $turnScope,
    ): array {
        $result = ['value' => $rawVal, 'label_entry' => null, 'warning' => null];
        if ($fieldMeta === null || (!is_string($rawVal) && !is_int($rawVal))) {
            return $result;
        }
        $strVal = trim((string) $rawVal);
        if ($this->matcher->isPolymorphicField($fieldMeta)) {
            return $this->polyResolver->resolveField($tier, $key, $fieldMeta, $strVal, $keyHintMod, $turnScope);
        }
        if ($strVal !== '' && $this->isStandardRelationField($fieldMeta) && !ctype_digit($strVal)) {
            $result = $this->resolveRelationByName($tier, $turnScope['module'], $key, $fieldMeta, $strVal);
        } elseif ($strVal !== '' && $this->isPicklistField($fieldMeta)) {
            $result['value'] = $this->matchPicklistOptionValue($fieldMeta, $strVal);
        }

        return $result;
    }

    /** @param array<string, mixed> $fieldMeta */
    private function isStandardRelationField(array $fieldMeta): bool
    {
        $uiId = (int) ($fieldMeta['uitype_id'] ?? 0);
        $uiName = strtolower(trim((string) ($fieldMeta['uitype'] ?? '')));

        return in_array($uiId, self::RELATION_UITYPES, true)
            || in_array($uiName, self::RELATION_UITYPE_NAMES, true);
    }

    /** @param array<string, mixed> $fieldMeta */
    private function isPicklistField(array $fieldMeta): bool
    {
        $uiId = (int) ($fieldMeta['uitype_id'] ?? 0);
        $uiName = strtolower(trim((string) ($fieldMeta['uitype'] ?? '')));

        return in_array($uiId, self::PICKLIST_UITYPES, true)
            || in_array($uiName, self::PICKLIST_UITYPE_NAMES, true);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function enrichFromCompanyRegistryIfApplicable(AppTier $tier, string $moduleName, array $payload): array
    {
        $identifier = in_array($moduleName, self::REGISTRY_CANDIDATE_MODULES, true)
            ? $this->extractTaxIdentifier($payload)
            : '';
        $resp = $identifier !== ''
            ? $this->apiClient->get($tier, "/api/v1/engine/{$moduleName}/registry-lookup", [
                'identifier' => $identifier,
            ])
            : null;
        if ($resp === null || !$resp->isSuccessful()) {
            return $payload;
        }
        $mapped = $this->extractRegistryMappedFields($resp->data);
        foreach ($mapped as $k => $v) {
            $fieldKey = trim((string) $k);
            $hasExplicit = isset($payload[$fieldKey]) && trim((string) $payload[$fieldKey]) !== '';
            if ($fieldKey !== '' && !$hasExplicit && is_scalar($v) && trim((string) $v) !== '') {
                $payload[$fieldKey] = $v;
            }
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function extractRegistryMappedFields(array $data): array
    {
        if (is_array($data['mapped_fields'] ?? null)) {
            return $data['mapped_fields'];
        }

        return is_array($data['company'] ?? null) ? $data['company'] : [];
    }

    /** @param array<string, mixed> $payload */
    private function extractTaxIdentifier(array $payload): string
    {
        foreach (self::TAX_ID_KEYS as $taxKey) {
            $candidate = preg_replace('/[\s-]+/', '', trim((string) ($payload[$taxKey] ?? ''))) ?? '';
            if (strlen($candidate) >= 8) {
                return $candidate;
            }
        }

        return '';
    }

    /** @return array<string, array<string, mixed>> */
    private function fetchSchemaFieldsMap(AppTier $tier, string $moduleName): array
    {
        $resp = $this->apiClient->get($tier, "/api/v1/engine/{$moduleName}/schema");
        $rawFields = $resp->isSuccessful() ? $this->unwrapSchemaFieldRows($resp->data) : [];
        $map = [];
        foreach ($rawFields as $k => $item) {
            if (!is_array($item)) {
                continue;
            }
            $fallback = is_string($k) ? $k : '';
            $fieldKey = trim((string) ($item['field_key'] ?? $item['key'] ?? $item['name'] ?? $fallback));
            if ($fieldKey !== '') {
                $map[$fieldKey] = $item;
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int|string, mixed>
     */
    private function unwrapSchemaFieldRows(array $data): array
    {
        if (is_array($data['schema']['fields'] ?? null)) {
            return $data['schema']['fields'];
        }
        if (is_array($data['schema'] ?? null)) {
            return $data['schema'];
        }

        return is_array($data['fields'] ?? null) ? $data['fields'] : $data;
    }

    /** @param array<string, mixed> $fieldMeta */
    private function matchPicklistOptionValue(array $fieldMeta, string $rawInput): string
    {
        $options = $fieldMeta['options'] ?? ($fieldMeta['picklist_values'] ?? []);
        if (!is_array($options) || $options === []) {
            return $rawInput;
        }
        $needle = mb_strtolower(trim($rawInput), 'UTF-8');
        foreach ($options as $optKey => $optVal) {
            $val = is_array($optVal) ? (string) ($optVal['value'] ?? $optVal['id'] ?? '') : (string) $optKey;
            $lbl = is_array($optVal) ? (string) ($optVal['label'] ?? $val) : (string) $optVal;
            if ($val !== '' && (mb_strtolower($val, 'UTF-8') === $needle || mb_strtolower($lbl, 'UTF-8') === $needle)) {
                return $val;
            }
        }

        return $rawInput;
    }

    /**
     * @param array<string, mixed> $fieldMeta
     * @return array{value: int|string, label_entry: ?array{id: int, label: string}, warning: ?string}
     */
    private function resolveRelationByName(
        AppTier $tier,
        string $sourceModule,
        string $fieldKey,
        array $fieldMeta,
        string $searchTerm,
    ): array {
        $targetMod = $this->inferTargetRelationModule($fieldKey, $fieldMeta);
        $matched = $this->polyResolver->queryRelationCandidates(
            $tier, $sourceModule, $fieldKey, $targetMod, $searchTerm
        );
        $modLabel = $targetMod !== '' ? $targetMod : $sourceModule;
        if ($matched === []) {
            return [
                'value'       => '',
                'label_entry' => null,
                'warning'     => sprintf(
                    'No accessible "%s" record matched "%s" for field "%s" — select it manually in the form.',
                    $modLabel, $searchTerm, $fieldKey
                ),
            ];
        }
        $best = $matched[0];
        $ambiguousWarning = count($matched) > 1 && !$best['exact']
            ? sprintf(
                'Found %d records matching "%s" in "%s" — preselected "%s" (#%d), please verify.',
                count($matched), $searchTerm, $modLabel, $best['label'], $best['id']
            )
            : null;

        return [
            'value'       => $best['id'],
            'label_entry' => ['id' => $best['id'], 'label' => $best['label']],
            'warning'     => $ambiguousWarning,
        ];
    }

    /** @param array<string, mixed> $fieldMeta */
    private function inferTargetRelationModule(string $fieldKey, array $fieldMeta): string
    {
        $uiId = (int) ($fieldMeta['uitype_id'] ?? 0);
        $uiName = strtolower(trim((string) ($fieldMeta['uitype'] ?? '')));
        $isUserRef = in_array(
            $uiId,
            [UiTypeId::UserReference->value, UiTypeId::Relation1mPicklist->value],
            true
        ) || in_array($uiName, ['user_reference', 'multi_user_reference'], true);
        if ($isUserRef) {
            return 'users';
        }
        $allowed = $this->matcher->parseAllowedTargetModules($fieldMeta);
        $explicit = $allowed[0] ?? '';
        if ($explicit === 'system_users') {
            $explicit = 'users';
        }
        if ($explicit !== '') {
            return $explicit;
        }
        $base = preg_replace('/_id$/', '', strtolower($fieldKey)) ?? '';

        return match ($base) {
            'company', 'parent_company'      => 'companies',
            'partner'                        => 'partners',
            'contact'                        => 'contacts',
            'user', 'owner', 'assigned_user' => 'users',
            'opportunity', 'deal'            => 'opportunities',
            'ticket'                         => 'tickets',
            'category'                       => 'categories',
            default                          => $base !== '' ? $base . 's' : '',
        };
    }
}
