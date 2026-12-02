<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Normalizes AI field aliases/labels against module schema metadata and verifies case-insensitive
 * relation candidate matches without blindly accepting non-matching API rows.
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
        'telefon'         => ['phone', 'mobile', 'phone_number'],
        'tel'             => ['phone', 'mobile'],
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

    /**
     * @param array<string, mixed>                $payload
     * @param array<string, array<string, mixed>> $schemaFields
     * @return array<string, mixed>
     */
    public function normalizePayloadFieldKeys(array $payload, array $schemaFields): array
    {
        $labelToKey = [];
        $lowerToKey = [];
        foreach ($schemaFields as $sKey => $meta) {
            $lowerToKey[strtolower($sKey)] = $sKey;
            $normLbl = $this->normalizeLookupToken((string) ($meta['label'] ?? ''));
            if ($normLbl !== '' && !isset($labelToKey[$normLbl])) {
                $labelToKey[$normLbl] = $sKey;
            }
        }

        $out = [];
        foreach ($payload as $rawKey => $rawVal) {
            $key = trim((string) $rawKey);
            if ($key === '' || str_starts_with($key, '_')) {
                continue;
            }
            $targetKey = $this->resolveCanonicalFieldKey($key, $schemaFields, $lowerToKey, $labelToKey, $payload);
            $alreadySet = array_key_exists($targetKey, $out) && trim((string) $out[$targetKey]) !== '';
            if (!$alreadySet || ($targetKey === $key && trim((string) $rawVal) !== '')) {
                $out[$targetKey] = $rawVal;
            }
        }

        return $out;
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
            $foldedLabel = $this->foldAsciiLower($label);
            if ($foldedLabel === $needle) {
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
     * @param array<string, string>               $lowerToKey
     * @param array<string, string>               $labelToKey
     * @param array<string, mixed>                $rawPayload
     */
    private function resolveCanonicalFieldKey(
        string $key,
        array $schemaFields,
        array $lowerToKey,
        array $labelToKey,
        array $rawPayload,
    ): string {
        if (isset($schemaFields[$key])) {
            $isLockedName = $key === 'name'
                && ((int) ($schemaFields['name']['is_readonly'] ?? 0) === 1
                    || (int) ($schemaFields['name']['is_system'] ?? 0) === 1);

            return ($isLockedName && isset($schemaFields['label']) && !isset($rawPayload['label'])) ? 'label' : $key;
        }
        $norm = $this->normalizeLookupToken($key);
        $resolved = $lowerToKey[$norm] ?? null;
        if ($resolved === null) {
            foreach (self::FIELD_ALIASES[$norm] ?? [] as $candidate) {
                if (isset($schemaFields[$candidate])) {
                    $resolved = $candidate;
                    break;
                }
            }
        }

        return $resolved ?? $labelToKey[$norm] ?? $key;
    }

    private function normalizeLookupToken(string $raw): string
    {
        $folded = $this->foldAsciiLower(trim($raw));

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $folded), '_');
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
