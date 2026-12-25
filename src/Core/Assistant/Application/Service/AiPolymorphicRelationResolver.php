<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Resolves polymorphic multi-target (`UIType 7008`) relation prefill values (`<target_module>:<id>`),
 * BOLA-filtered labels, and target-module hints from field aliases, prompt phrasing, and active page context.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiPolymorphicRelationResolver
{
    public function __construct(
        private TierApiClientInterface $apiClient,
        private AiRelationAndAliasMatcher $matcher = new AiRelationAndAliasMatcher(),
    ) {
    }

    /**
     * @param array<string, mixed>               $fieldMeta
     * @param array{module: string, prompt: string, page: array<string, mixed>} $turnScope
     * @return array{
     *     value: string,
     *     label_entry: ?array{id: int, label: string, target_module: string},
     *     warning: ?string
     * }
     */
    public function resolveField(
        AppTier $tier,
        string $fieldKey,
        array $fieldMeta,
        string $rawStr,
        string $keyHintMod,
        array $turnScope,
    ): array {
        $allowed = $this->matcher->parseAllowedTargetModules($fieldMeta);
        if ($allowed === []) {
            $allowed = ['companies', 'partners', 'contacts'];
        }
        [$prefixMod, $innerVal] = $this->splitPolymorphicPrefix($rawStr, $allowed);
        $hintMod = $this->resolveEffectiveHintModule($prefixMod, $keyHintMod, $allowed, $turnScope);

        if ($innerVal === '' || ctype_digit($innerVal)) {
            return $this->resolveEmptyOrId($tier, $innerVal, $hintMod, $allowed, $turnScope['page']);
        }

        return $this->searchAcrossCandidateModules(
            $tier, $turnScope['module'], $fieldKey, $innerVal, $hintMod, $allowed
        );
    }

    /**
     * Applies implicit target-module or active-record hints to unset polymorphic fields when the user prompt
     * explicitly mentions a target module (e.g. "add contact to partner") or is viewing a matching parent record.
     *
     * @param array<string, array<string, mixed>>                                  $schemaFields
     * @param array{module: string, prompt: string, page: array<string, mixed>}   $turnScope
     * @param array<string, mixed>                                                 $resolvedPayload
     * @param array<string, array{id: int, label: string, target_module?: string}> $relationLabels
     */
    public function applyImplicitHints(
        AppTier $tier,
        array $schemaFields,
        array $turnScope,
        array &$resolvedPayload,
        array &$relationLabels,
    ): void {
        $ctxMod = strtolower(trim((string) ($turnScope['page']['module'] ?? '')));
        $ctxRecId = (int) ($turnScope['page']['record_id'] ?? 0);
        foreach ($schemaFields as $fieldKey => $fieldMeta) {
            $hasVal = trim((string) ($resolvedPayload[$fieldKey] ?? '')) !== '';
            if ($hasVal || !$this->matcher->isPolymorphicField($fieldMeta)) {
                continue;
            }
            $hintMod = $this->resolveImplicitHintForField($fieldMeta, $turnScope, $ctxMod, $ctxRecId);
            if ($hintMod === '') {
                continue;
            }
            $this->populateImplicitFieldEntry(
                $tier, $fieldKey, $hintMod, $ctxMod, $ctxRecId, $resolvedPayload, $relationLabels
            );
        }
    }

    /** @return list<array{id: int, label: string, exact: bool}> */
    public function queryRelationCandidates(
        AppTier $tier,
        string $sourceModule,
        string $fieldKey,
        string $targetMod,
        string $searchTerm,
    ): array {
        $matched = [];
        if ($sourceModule !== '') {
            $query = ['field_key' => $fieldKey, 'q' => $searchTerm, 'limit' => 10];
            if ($targetMod !== '') {
                $query['target_module'] = $targetMod;
            }
            $relResp = $this->apiClient->get($tier, "/api/v1/engine/{$sourceModule}/relation-options", $query);
            $matched = $this->matcher->filterMatchingRelationRows($this->extractApiRows($relResp->data), $searchTerm);
        }
        if ($matched === [] && $targetMod !== '') {
            $resp = $this->apiClient->get($tier, "/api/v1/engine/{$targetMod}", [
                'search' => $searchTerm, 'q' => $searchTerm, 'limit' => 10,
            ]);
            $matched = $this->matcher->filterMatchingRelationRows($this->extractApiRows($resp->data), $searchTerm);
        }

        return $matched;
    }

    /**
     * @param array<string, mixed>                                          $fieldMeta
     * @param array{module: string, prompt: string, page: array<string, mixed>} $turnScope
     */
    private function resolveImplicitHintForField(
        array $fieldMeta,
        array $turnScope,
        string $ctxMod,
        int $ctxRecId,
    ): string {
        $allowed = $this->matcher->parseAllowedTargetModules($fieldMeta);
        $explicitPromptMod = $this->matcher->detectExplicitPromptModule(
            $turnScope['prompt'], $allowed, $turnScope['module']
        );
        if ($explicitPromptMod !== '') {
            return $explicitPromptMod;
        }

        return ($ctxRecId > 0 && in_array($ctxMod, $allowed, true)) ? $ctxMod : '';
    }

    /**
     * @param array<string, mixed>                                                 $resolvedPayload
     * @param array<string, array{id: int, label: string, target_module?: string}> $relationLabels
     */
    private function populateImplicitFieldEntry(
        AppTier $tier,
        string $fieldKey,
        string $hintMod,
        string $ctxMod,
        int $ctxRecId,
        array &$resolvedPayload,
        array &$relationLabels,
    ): void {
        if ($ctxMod === $hintMod && $ctxRecId > 0) {
            $lbl = $this->fetchRecordLabelById($tier, $hintMod, $ctxRecId);
            $resolvedPayload[$fieldKey] = "{$hintMod}:{$ctxRecId}";
            $relationLabels[$fieldKey] = ['id' => $ctxRecId, 'label' => $lbl, 'target_module' => $hintMod];

            return;
        }
        $resolvedPayload[$fieldKey] = "{$hintMod}:";
        $relationLabels[$fieldKey] = ['id' => 0, 'label' => '', 'target_module' => $hintMod];
    }

    /**
     * @param list<string>                                                      $allowed
     * @param array{module: string, prompt: string, page: array<string, mixed>} $turnScope
     */
    private function resolveEffectiveHintModule(
        string $prefixMod,
        string $keyHintMod,
        array $allowed,
        array $turnScope,
    ): string {
        if ($prefixMod !== '') {
            return $prefixMod;
        }
        if ($keyHintMod !== '') {
            return $keyHintMod;
        }
        $ctxMod = strtolower(trim((string) ($turnScope['page']['module'] ?? '')));

        return $this->matcher->detectPromptTargetModuleHint(
            $turnScope['prompt'], $allowed, $turnScope['module'], $ctxMod
        );
    }

    /**
     * @param list<string>         $allowed
     * @param array<string, mixed> $pageContext
     * @return array{
     *     value: string,
     *     label_entry: ?array{id: int, label: string, target_module: string},
     *     warning: null
     * }
     */
    private function resolveEmptyOrId(
        AppTier $tier,
        string $innerVal,
        string $hintMod,
        array $allowed,
        array $pageContext,
    ): array {
        $targetMod = ($hintMod !== '' && in_array($hintMod, $allowed, true)) ? $hintMod : ($allowed[0] ?? 'companies');
        $id = $innerVal !== '' ? (int) $innerVal : 0;
        if ($id <= 0 && strtolower(trim((string) ($pageContext['module'] ?? ''))) === $targetMod) {
            $id = (int) ($pageContext['record_id'] ?? 0);
        }
        if ($id > 0) {
            $lbl = $this->fetchRecordLabelById($tier, $targetMod, $id);

            return [
                'value'       => "{$targetMod}:{$id}",
                'label_entry' => ['id' => $id, 'label' => $lbl, 'target_module' => $targetMod],
                'warning'     => null,
            ];
        }

        return [
            'value'       => $hintMod !== '' ? "{$targetMod}:" : '',
            'label_entry' => $hintMod !== '' ? ['id' => 0, 'label' => '', 'target_module' => $targetMod] : null,
            'warning'     => null,
        ];
    }

    /**
     * @param list<string> $allowed
     * @return array{
     *     value: string,
     *     label_entry: ?array{id: int, label: string, target_module: string},
     *     warning: ?string
     * }
     */
    private function searchAcrossCandidateModules(
        AppTier $tier,
        string $sourceModule,
        string $fieldKey,
        string $searchTerm,
        string $hintMod,
        array $allowed,
    ): array {
        $ordered = ($hintMod !== '' && in_array($hintMod, $allowed, true))
            ? array_values(array_unique([$hintMod, ...$allowed]))
            : $allowed;
        foreach ($ordered as $candMod) {
            $matched = $this->queryRelationCandidates($tier, $sourceModule, $fieldKey, $candMod, $searchTerm);
            if ($matched === []) {
                continue;
            }
            $best = $matched[0];
            $warn = count($matched) > 1 && !$best['exact']
                ? sprintf(
                    'Found %d records matching "%s" in "%s" — preselected "%s" (#%d), please verify.',
                    count($matched), $searchTerm, $candMod, $best['label'], $best['id']
                )
                : null;

            return [
                'value'       => "{$candMod}:{$best['id']}",
                'label_entry' => ['id' => $best['id'], 'label' => $best['label'], 'target_module' => $candMod],
                'warning'     => $warn,
            ];
        }
        $fallbackMod = ($hintMod !== '' && in_array($hintMod, $allowed, true)) ? $hintMod : '';

        return [
            'value'       => $fallbackMod !== '' ? "{$fallbackMod}:" : '',
            'label_entry' => $fallbackMod !== '' ? ['id' => 0, 'label' => '', 'target_module' => $fallbackMod] : null,
            'warning'     => sprintf(
                'No accessible "%s" record matched "%s" for field "%s" — select it manually in the form.',
                $fallbackMod !== '' ? $fallbackMod : implode('/', $ordered), $searchTerm, $fieldKey
            ),
        ];
    }

    /**
     * @param list<string> $allowed
     * @return array{0: string, 1: string}
     */
    private function splitPolymorphicPrefix(string $rawStr, array $allowed): array
    {
        $colonPos = strpos($rawStr, ':');
        if ($colonPos === false || $colonPos === 0) {
            return ['', $rawStr];
        }
        $mapped = $this->matcher->resolveModuleAliasSlug(substr($rawStr, 0, $colonPos), $allowed);

        return $mapped !== '' ? [$mapped, trim(substr($rawStr, $colonPos + 1))] : ['', $rawStr];
    }

    private function fetchRecordLabelById(AppTier $tier, string $targetMod, int $id): string
    {
        $resp = $this->apiClient->get($tier, "/api/v1/engine/{$targetMod}/{$id}");
        $rec = $resp->isSuccessful() ? ($resp->data['record'] ?? $resp->data) : null;

        return is_array($rec) ? $this->matcher->extractRecordDisplayLabel($rec, $id) : ('#' . $id);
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
}
