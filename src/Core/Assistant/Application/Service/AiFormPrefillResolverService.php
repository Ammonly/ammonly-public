<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Resolves human-friendly AI prefill values, field aliases/labels, picklist options,
 * BOLA-filtered relation IDs + display labels (`TomSelect`), and optional company registry fields.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiFormPrefillResolverService
{
    private const array REGISTRY_CANDIDATE_MODULES = ['companies', 'contractors', 'vendors', 'customers'];
    private const array TAX_ID_KEYS = ['tax_identifier', 'nip', 'vat_id', 'tax_id'];
    private const array PICKLIST_UITYPES = [6001, 6002, 6010];
    private const array RELATION_UITYPES = [7001, 7004, 7005];

    public function __construct(
        private TierApiClientInterface $apiClient,
        private AiRelationAndAliasMatcher $matcher = new AiRelationAndAliasMatcher(),
    ) {
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @return array{
     *     payload: array<string, mixed>,
     *     relation_labels: array<string, array{id: int, label: string}>,
     *     warnings: list<string>
     * }
     */
    public function resolvePrefill(AppTier $tier, string $moduleName, array $rawPayload): array
    {
        $payload = $this->enrichFromCompanyRegistryIfApplicable($tier, $moduleName, $rawPayload);
        $schemaFields = $this->fetchSchemaFieldsMap($tier, $moduleName);
        if ($schemaFields === []) {
            return ['payload' => $payload, 'relation_labels' => [], 'warnings' => []];
        }
        $normalized = $this->matcher->normalizePayloadFieldKeys($payload, $schemaFields);
        $resolvedPayload = [];
        $relationLabels = [];
        $warnings = [];

        foreach ($normalized as $key => $rawVal) {
            $entry = $this->resolveSingleFieldPrefill($tier, $moduleName, $key, $rawVal, $schemaFields[$key] ?? null);
            $resolvedPayload[$key] = $entry['value'];
            if ($entry['label_entry'] !== null) {
                $relationLabels[$key] = $entry['label_entry'];
            }
            if ($entry['warning'] !== null) {
                $warnings[] = $entry['warning'];
            }
        }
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
     * @param ?array<string, mixed> $fieldMeta
     * @return array{value: mixed, label_entry: ?array{id: int, label: string}, warning: ?string}
     */
    private function resolveSingleFieldPrefill(
        AppTier $tier,
        string $sourceModule,
        string $key,
        mixed $rawVal,
        ?array $fieldMeta,
    ): array {
        $passthrough = ['value' => $rawVal, 'label_entry' => null, 'warning' => null];
        if ($fieldMeta === null || !is_string($rawVal) || trim($rawVal) === '') {
            return $passthrough;
        }
        $uiType = (int) ($fieldMeta['uitype_id'] ?? $fieldMeta['uitype'] ?? 1001);
        if (in_array($uiType, self::RELATION_UITYPES, true) && !ctype_digit(trim($rawVal))) {
            return $this->resolveRelationByName($tier, $sourceModule, $key, $fieldMeta, trim($rawVal));
        }
        if (in_array($uiType, self::PICKLIST_UITYPES, true)) {
            $passthrough['value'] = $this->matchPicklistOptionValue($fieldMeta, $rawVal);
        }

        return $passthrough;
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
        if ($identifier === '') {
            return $payload;
        }
        $resp = $this->apiClient->get($tier, "/api/v1/engine/{$moduleName}/registry-lookup", [
            'identifier' => $identifier,
        ]);
        if (!$resp->isSuccessful()) {
            return $payload;
        }
        $mapped = [];
        if (is_array($resp->data['mapped_fields'] ?? null)) {
            $mapped = $resp->data['mapped_fields'];
        } elseif (is_array($resp->data['company'] ?? null)) {
            $mapped = $resp->data['company'];
        }
        foreach ($mapped as $k => $v) {
            $fieldKey = trim((string) $k);
            $hasExplicit = isset($payload[$fieldKey]) && trim((string) $payload[$fieldKey]) !== '';
            if ($fieldKey !== '' && !$hasExplicit && is_scalar($v) && trim((string) $v) !== '') {
                $payload[$fieldKey] = $v;
            }
        }

        return $payload;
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
        $rawFields = $resp->isSuccessful() ? ($resp->data['fields'] ?? $resp->data) : null;
        if (!is_array($rawFields)) {
            return [];
        }
        $map = [];
        foreach ($rawFields as $k => $item) {
            if (!is_array($item)) {
                continue;
            }
            $fallback = is_string($k) ? $k : '';
            $fieldKey = trim((string) ($item['field_key'] ?? $item['name'] ?? $fallback));
            if ($fieldKey !== '') {
                $map[$fieldKey] = $item;
            }
        }

        return $map;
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
        $uiType = (int) ($fieldMeta['uitype_id'] ?? $fieldMeta['uitype'] ?? 7001);
        $targetMod = $this->inferTargetRelationModule($fieldKey, $fieldMeta, $uiType);
        $matched = [];
        if ($sourceModule !== '') {
            $relResp = $this->apiClient->get($tier, "/api/v1/engine/{$sourceModule}/relation-options", [
                'field_key' => $fieldKey, 'q' => $searchTerm, 'limit' => 10,
            ]);
            $matched = $this->matcher->filterMatchingRelationRows($this->extractApiRows($relResp->data), $searchTerm);
        }
        if ($matched === [] && $targetMod !== '') {
            $resp = $this->apiClient->get($tier, "/api/v1/engine/{$targetMod}", [
                'search' => $searchTerm, 'q' => $searchTerm, 'limit' => 10,
            ]);
            $matched = $this->matcher->filterMatchingRelationRows($this->extractApiRows($resp->data), $searchTerm);
        }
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

    /**
     * @param array<string, mixed> $data
     * @return list<mixed>
     */
    private function extractApiRows(array $data): array
    {
        if (is_array($data['items'] ?? null)) {
            return array_values($data['items']);
        }

        return is_array($data['records'] ?? null) ? array_values($data['records']) : [];
    }

    /** @param array<string, mixed> $fieldMeta */
    private function inferTargetRelationModule(string $fieldKey, array $fieldMeta, int $uiType): string
    {
        if (in_array($uiType, [7004, 7005], true)) {
            return 'users';
        }
        $explicit = strtolower(trim((string) ($fieldMeta['target_module'] ?? $fieldMeta['related_module'] ?? '')));
        if ($explicit !== '') {
            return $explicit;
        }
        $base = preg_replace('/_id$/', '', strtolower($fieldKey)) ?? '';

        return match ($base) {
            'company', 'parent_company'      => 'companies',
            'contact'                        => 'contacts',
            'user', 'owner', 'assigned_user' => 'users',
            'opportunity', 'deal'            => 'opportunities',
            'ticket'                         => 'tickets',
            'category'                       => 'categories',
            default                          => $base !== '' ? $base . 's' : '',
        };
    }
}
