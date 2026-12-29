<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\UiTypeId;

/**
 * Normalizes AI field aliases/labels against module schema metadata, maps polymorphic (`UIType 7008`)
 * target-module hints (e.g. `partner` -> `organizations` with target `partners`), and verifies
 * case-insensitive relation candidate matches without blindly accepting non-matching API rows.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiRelationAndAliasMatcher
{
    private const array FIELD_ALIASES = [
        'nip'             => ['tax_identifier', 'vat_id', 'tax_id'],
        'vat_id'          => ['tax_identifier', 'nip'],
        'tax_id'          => ['tax_identifier', 'nip'],
        'schedule'        => ['expression', 'cron_expression', 'schedule_cron'],
        'cron_expression' => ['expression', 'schedule_cron', 'schedule'],
        'cron'            => ['expression', 'cron_expression'],
        'harmonogram'     => ['expression', 'cron_expression', 'schedule'],
        'imie'            => ['first_name'],
        'nazwisko'        => ['last_name'],
        'stanowisko'      => ['job_title', 'position'],
        'position'        => ['job_title'],
        'telefon'         => ['phone', 'mobile', 'phone_number'],
        'tel'             => ['phone', 'mobile'],
        'strona'          => ['website'],
        'www'             => ['website'],
        'miasto'          => ['address_city', 'city', 'billing_city'],
        'city'            => ['address_city', 'billing_city'],
        'ulica'           => ['address_street', 'street', 'billing_street'],
        'street'          => ['address_street', 'billing_street'],
        'kod_pocztowy'    => ['address_postal_code', 'postal_code', 'zip_code'],
        'postal_code'     => ['address_postal_code', 'zip_code'],
        'kraj'            => ['address_country', 'country', 'country_code'],
        'country'         => ['address_country', 'country_code'],
        'nazwa'           => ['name', 'company_name', 'label', 'title', 'subject'],
        'nazwa_firmy'     => ['name', 'company_name', 'label'],
        'company_name'    => ['name', 'label'],
        'name'            => ['label', 'company_name', 'title', 'subject'],
        'label'           => ['name', 'title', 'subject'],
        'tytul'           => ['title', 'subject', 'label', 'name'],
        'temat'           => ['subject', 'title', 'name'],
        'opis'            => ['description', 'notes', 'content'],
    ];

    private const array MODULE_HINT_ALIASES = [
        'partner' => 'partners', 'partner_id' => 'partners', 'partner_name' => 'partners',
        'partners' => 'partners', 'partnera' => 'partners',
        'company' => 'companies', 'company_id' => 'companies', 'companies' => 'companies',
        'firma' => 'companies', 'firmy' => 'companies', 'klient' => 'companies', 'kontrahent' => 'companies',
        'contact' => 'contacts', 'contact_id' => 'contacts', 'contacts' => 'contacts', 'kontakt' => 'contacts',
        'lead' => 'leads', 'lead_id' => 'leads', 'leads' => 'leads',
        'project' => 'projects', 'project_id' => 'projects', 'projects' => 'projects', 'projekt' => 'projects',
        'opportunity' => 'opportunities', 'opportunity_id' => 'opportunities', 'opportunities' => 'opportunities',
        'deal' => 'opportunities', 'deal_id' => 'opportunities', 'szansa' => 'opportunities',
        'ticket' => 'tickets', 'ticket_id' => 'tickets', 'tickets' => 'tickets', 'zgloszenie' => 'tickets',
        'product' => 'products', 'product_id' => 'products', 'products' => 'products', 'produkt' => 'products',
        'service' => 'services', 'service_id' => 'services', 'services' => 'services', 'usluga' => 'services',
    ];

    private const array PROMPT_MODULE_KEYWORDS = [
        'partners'      => ['partner'],
        'companies'     => ['firm', 'compan', 'klient', 'kontrahent'],
        'contacts'      => ['kontakt', 'contact'],
        'leads'         => ['lead'],
        'projects'      => ['projekt', 'project'],
        'opportunities' => ['szans', 'opportunit', 'deal'],
        'tickets'       => ['zgloszen', 'ticket'],
        'services'      => ['uslug', 'service'],
        'products'      => ['produkt', 'product'],
    ];

    /**
     * @param array<string, mixed>                $payload
     * @param array<string, array<string, mixed>> $schemaFields
     * @return array<string, mixed>
     */
    public function normalizePayloadFieldKeys(array $payload, array $schemaFields): array
    {
        return $this->normalizePayloadWithModuleHints($payload, $schemaFields)['payload'];
    }

    /**
     * @param array<string, mixed>                $payload
     * @param array<string, array<string, mixed>> $schemaFields
     * @return array{payload: array<string, mixed>, module_hints: array<string, string>}
     */
    public function normalizePayloadWithModuleHints(array $payload, array $schemaFields): array
    {
        [$lowerToKey, $labelToKey] = $this->buildFieldKeyLookupMaps($schemaFields);
        $out = [];
        $hints = [];
        foreach ($payload as $rawKey => $rawVal) {
            $key = trim((string) $rawKey);
            if ($key === '' || str_starts_with($key, '_')) {
                continue;
            }
            [$targetKey, $hintMod] = $this->resolveFieldKeyAndHint(
                $key, $schemaFields, $lowerToKey, $labelToKey, $payload
            );
            $hasExisting = array_key_exists($targetKey, $out) && trim((string) $out[$targetKey]) !== '';
            if (!$hasExisting || ($targetKey === $key && trim((string) $rawVal) !== '')) {
                $out[$targetKey] = $rawVal;
            }
            if ($hintMod !== '' && !isset($hints[$targetKey])) {
                $hints[$targetKey] = $hintMod;
            }
        }

        return ['payload' => $out, 'module_hints' => $hints];
    }

    /** @param array<string, mixed> $fieldMeta */
    public function isPolymorphicField(array $fieldMeta): bool
    {
        $uiId = (int) ($fieldMeta['uitype_id'] ?? 0);
        $uiName = strtolower(trim((string) ($fieldMeta['uitype'] ?? '')));

        return $uiId === UiTypeId::RelationPolymorphic->value || $uiName === 'relation_polymorphic';
    }

    /**
     * @param array<string, mixed> $fieldMeta
     * @return list<string>
     */
    public function parseAllowedTargetModules(array $fieldMeta): array
    {
        $raw = $fieldMeta['relation_module'] ?? $fieldMeta['target_module'] ?? $fieldMeta['related_module'] ?? '';
        $list = is_array($raw) ? $raw : $this->decodeModuleListString(trim((string) $raw));
        $out = [];
        foreach ($list as $item) {
            $slug = strtolower(trim((string) $item));
            if ($slug !== '' && !in_array($slug, $out, true)) {
                $out[] = $slug;
            }
        }

        return $out;
    }

    /** @param list<string> $allowedModules */
    public function resolveModuleAliasSlug(string $rawPrefix, array $allowedModules = []): string
    {
        $norm = $this->normalizeLookupToken($rawPrefix);
        $mapped = $norm !== '' ? (self::MODULE_HINT_ALIASES[$norm] ?? $norm) : '';
        if ($mapped !== '' && ($allowedModules === [] || in_array($mapped, $allowedModules, true))) {
            return $mapped;
        }

        return ($norm !== '' && in_array($norm . 's', $allowedModules, true)) ? ($norm . 's') : '';
    }

    /** @param list<string> $allowedModules */
    public function detectPromptTargetModuleHint(
        string $userPrompt,
        array $allowedModules,
        string $creatingModule = '',
        string $contextModule = '',
    ): string {
        $promptMod = $this->detectExplicitPromptModule($userPrompt, $allowedModules, $creatingModule);
        if ($promptMod !== '') {
            return $promptMod;
        }
        $cleanCtx = strtolower(trim($contextModule));

        return ($cleanCtx !== '' && in_array($cleanCtx, $allowedModules, true)) ? $cleanCtx : '';
    }

    /** @param list<string> $allowedModules */
    public function detectExplicitPromptModule(
        string $userPrompt,
        array $allowedModules,
        string $creatingModule = '',
    ): string {
        $folded = $this->foldAsciiLower(trim($userPrompt));
        if ($folded === '' || $allowedModules === []) {
            return '';
        }
        $ordered = count($allowedModules) > 1
            ? [...array_slice($allowedModules, 1), $allowedModules[0]]
            : $allowedModules;
        $skipMod = strtolower($creatingModule);
        foreach ($ordered as $candMod) {
            if ($candMod !== $skipMod && $this->promptMentionsModule($folded, $candMod)) {
                return $candMod;
            }
        }

        return '';
    }

    /**
     * @param list<mixed> $rows
     * @return list<array{id: int, label: string, exact: bool}>
     */
    public function filterMatchingRelationRows(array $rows, string $searchTerm): array
    {
        $needle = $this->foldAsciiLower(trim($searchTerm));
        $tokens = array_values(array_filter(
            preg_split('/\s+/u', $needle) ?: [],
            static fn(string $t): bool => mb_strlen($t, 'UTF-8') >= 2
        ));
        $exactMatches = [];
        $partialMatches = [];
        foreach ($rows as $r) {
            $id = is_array($r) ? (int) ($r['id'] ?? 0) : 0;
            if ($id <= 0 || !is_array($r)) {
                continue;
            }
            $label = $this->extractRecordDisplayLabel($r, $id);
            if ($this->foldAsciiLower($label) === $needle) {
                $exactMatches[] = ['id' => $id, 'label' => $label, 'exact' => true];
            } elseif ($this->haystackMatchesNeedle($this->buildRowSearchHaystack($r, $label), $needle, $tokens)) {
                $partialMatches[] = ['id' => $id, 'label' => $label, 'exact' => false];
            }
        }

        return [...$exactMatches, ...$partialMatches];
    }

    /** @param array<string, mixed> $record */
    public function extractRecordDisplayLabel(array $record, int $fallbackId): string
    {
        $fullName = trim(((string) ($record['first_name'] ?? '')) . ' ' . ((string) ($record['last_name'] ?? '')));
        if ($fullName !== '') {
            return $fullName;
        }
        foreach (['label', 'name', 'title', 'subject', 'company_name', 'username', 'email'] as $col) {
            $val = trim((string) ($record[$col] ?? ''));
            if ($val !== '') {
                return $val;
            }
        }

        return '#' . $fallbackId;
    }

    /**
     * @param array<string, array<string, mixed>> $schemaFields
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function buildFieldKeyLookupMaps(array $schemaFields): array
    {
        $lowerToKey = [];
        $labelToKey = [];
        foreach ($schemaFields as $sKey => $meta) {
            $lowerToKey[strtolower($sKey)] = $sKey;
            $normLbl = $this->normalizeLookupToken((string) ($meta['label'] ?? ''));
            if ($normLbl !== '' && !isset($labelToKey[$normLbl])) {
                $labelToKey[$normLbl] = $sKey;
            }
        }

        return [$lowerToKey, $labelToKey];
    }

    /**
     * @param array<string, array<string, mixed>> $schemaFields
     * @param array<string, string>               $lowerToKey
     * @param array<string, string>               $labelToKey
     * @param array<string, mixed>                $rawPayload
     * @return array{0: string, 1: string}
     */
    private function resolveFieldKeyAndHint(
        string $key,
        array $schemaFields,
        array $lowerToKey,
        array $labelToKey,
        array $rawPayload,
    ): array {
        if (isset($schemaFields[$key])) {
            $isLockedName = $key === 'name'
                && ((int) ($schemaFields['name']['is_readonly'] ?? 0) === 1
                    || (int) ($schemaFields['name']['is_system'] ?? 0) === 1);
            $target = ($isLockedName && isset($schemaFields['label']) && !isset($rawPayload['label'])) ? 'label' : $key;

            return [$target, ''];
        }
        $norm = $this->normalizeLookupToken($key);
        $resolved = $lowerToKey[$norm] ?? null;
        $hintMod = '';
        if ($resolved === null) {
            $candMod = self::MODULE_HINT_ALIASES[$norm] ?? '';
            $polyField = $candMod !== '' ? $this->findPolymorphicFieldAcceptingModule($schemaFields, $candMod) : null;
            if ($polyField !== null) {
                $resolved = $polyField;
                $hintMod = $candMod;
            } else {
                $resolved = $this->matchStandardFieldAlias($norm, $schemaFields);
            }
        }

        return [$resolved ?? $labelToKey[$norm] ?? $key, $hintMod];
    }

    /** @param array<string, array<string, mixed>> $schemaFields */
    private function matchStandardFieldAlias(string $norm, array $schemaFields): ?string
    {
        foreach (self::FIELD_ALIASES[$norm] ?? [] as $candidate) {
            if (isset($schemaFields[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    /** @param array<string, array<string, mixed>> $schemaFields */
    private function findPolymorphicFieldAcceptingModule(array $schemaFields, string $targetModule): ?string
    {
        foreach ($schemaFields as $sKey => $meta) {
            $allowed = $this->isPolymorphicField($meta) ? $this->parseAllowedTargetModules($meta) : [];
            if (in_array($targetModule, $allowed, true)) {
                return $sKey;
            }
        }

        return null;
    }

    /** @return list<mixed> */
    private function decodeModuleListString(string $str): array
    {
        if ($str === '') {
            return [];
        }
        $decoded = (str_starts_with($str, '[') && str_ends_with($str, ']')) ? json_decode($str, true) : null;

        return is_array($decoded) ? array_values($decoded) : explode(',', $str);
    }

    private function promptMentionsModule(string $foldedPrompt, string $candMod): bool
    {
        foreach (self::PROMPT_MODULE_KEYWORDS[$candMod] ?? [$candMod] as $kw) {
            if (str_contains($foldedPrompt, $kw)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeLookupToken(string $raw): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $this->foldAsciiLower(trim($raw))), '_');
    }

    /** @param array<string, mixed> $row */
    private function buildRowSearchHaystack(array $row, string $label): string
    {
        $parts = [$label];
        foreach (['sublabel', 'name', 'title', 'subject', 'label', 'company_name', 'username', 'email', 'code'] as $k) {
            if (is_scalar($row[$k] ?? null)) {
                $parts[] = (string) $row[$k];
            }
        }

        return $this->foldAsciiLower(implode(' ', $parts));
    }

    private function foldAsciiLower(string $value): string
    {
        $trans = function_exists('transliterator_transliterate')
            ? transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $value)
            : false;

        return is_string($trans) ? $trans : mb_strtolower($value, 'UTF-8');
    }

    /** @param list<string> $tokens */
    private function haystackMatchesNeedle(string $haystack, string $needle, array $tokens): bool
    {
        if ($needle !== '' && str_contains($haystack, $needle)) {
            return true;
        }
        $allFound = $tokens !== [];
        foreach ($tokens as $tok) {
            if (!str_contains($haystack, $tok)) {
                $allFound = false;
                break;
            }
        }

        return $allFound;
    }
}
