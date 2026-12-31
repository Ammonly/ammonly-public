<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Forms\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Parses declarative GDPR consent array items configured on CMS registration/newsletter plugins
 * and freezes immutable `{campaign, purpose, consent_text, consent_version, granted, decided_at}`
 * evidence payloads for the `#145` / `#146` form submission ledger.
 */
final readonly class NewsletterPluginConsentSpecParser
{
    public const string DEFAULT_CONSENT_VERSION = '2026.2';
    private const int MAX_CAMPAIGN_LEN = 191;
    private const int MAX_PURPOSE_LEN = 255;
    private const int MAX_CLAUSE_LEN = 4000;

    /**
     * Parses a plugin `consents` array or JSON string into normalized consent specs.
     *
     * @return list<array{
     *     campaign: string,
     *     purpose: string,
     *     consent_text: string,
     *     required: bool,
     *     consent_version: string
     * }>
     */
    public static function parse(mixed $raw): array
    {
        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : $raw;
        if (!is_array($decoded)) {
            return [];
        }

        $seen = [];
        $items = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $rawCmp = $entry['campaign'] ?? ($entry['campaign_public_name'] ?? ($entry['code'] ?? ''));
            $parsedCmp = CampaignPublicNameListParser::parse(is_scalar($rawCmp) ? (string) $rawCmp : '');
            $campaign = $parsedCmp[0] ?? '';
            $lower = $campaign !== '' ? mb_strtolower($campaign, 'UTF-8') : '';
            if ($campaign === '' || isset($seen[$lower])) {
                continue;
            }
            $seen[$lower] = true;

            $rawPurp = $entry['purpose'] ?? ($entry['processing_purpose'] ?? '');
            $purpose = self::cleanText($rawPurp, self::MAX_PURPOSE_LEN);
            $clause = self::cleanText($entry['consent_text'] ?? ($entry['clause'] ?? ''), self::MAX_CLAUSE_LEN);
            $required = in_array($entry['required'] ?? false, [true, 1, '1', 'true', 'yes', 'on'], true);

            $items[] = [
                'campaign'        => mb_substr($campaign, 0, self::MAX_CAMPAIGN_LEN, 'UTF-8'),
                'purpose'         => $purpose,
                'consent_text'    => $clause,
                'required'        => $required,
                'consent_version' => self::computeVersionHash($purpose, $clause),
            ];
        }

        return $items;
    }

    public static function computeVersionHash(string $purpose, string $consentText): string
    {
        $cleanPurpose = trim($purpose);
        $cleanClause = trim($consentText);
        if ($cleanPurpose === '' && $cleanClause === '') {
            return '';
        }

        return 'sha256:' . substr(hash('sha256', $cleanPurpose . '|' . $cleanClause), 0, 16);
    }

    /**
     * Builds the allowed CMS campaign & consent catalog from layout widget JSON configs, settings, and history.
     *
     * @param list<mixed> $widgetJsonRows
     * @param list<mixed> $fallbackCandidates
     * @return array<string, array{
     *     code: string,
     *     label: string,
     *     is_default: bool,
     *     icon_class: string,
     *     purpose: string,
     *     consent_text: string,
     *     consent_version: string,
     *     required: bool
     * }>
     */
    public static function buildCatalogFromWidgetPayloads(
        array $widgetJsonRows,
        array $fallbackCandidates,
        string $defaultCampaign = 'Store News',
    ): array {
        $structuredByLower = [];
        $rawCandidates = [];
        foreach ($widgetJsonRows as $rawJson) {
            $cfg = is_string($rawJson) && trim($rawJson) !== '' ? json_decode($rawJson, true) : $rawJson;
            if (!is_array($cfg)) {
                continue;
            }
            foreach (self::parse($cfg['consents'] ?? null) as $spec) {
                $low = mb_strtolower($spec['campaign'], 'UTF-8');
                $structuredByLower[$low] ??= $spec;
                $rawCandidates[] = $spec['campaign'];
            }
            $rawCandidates[] = $cfg['campaign_names'] ?? ($cfg['campaigns'] ?? ($cfg['category_code'] ?? null));
        }

        array_push($rawCandidates, ...$fallbackCandidates);
        $names = CampaignPublicNameListParser::parse($rawCandidates) ?: [$defaultCampaign];
        $catalog = [];
        foreach ($names as $idx => $name) {
            $spec = $structuredByLower[mb_strtolower($name, 'UTF-8')] ?? null;
            $clause = $spec['consent_text'] ?? '';
            $catalog[$name] = [
                'code'            => $name,
                'label'           => $clause !== '' ? $clause : $name,
                'is_default'      => $idx === 0,
                'icon_class'      => $idx === 0 ? 'bi bi-megaphone' : 'bi bi-envelope-paper',
                'purpose'         => $spec['purpose'] ?? '',
                'consent_text'    => $clause,
                'consent_version' => $spec['consent_version'] ?? '',
                'required'        => $spec['required'] ?? false,
            ];
        }

        return $catalog;
    }

    /**
     * Freezes a single campaign consent decision into a canonical JSON array payload and version identifier.
     *
     * @param array<string, mixed>|null $spec
     * @return array{version: string, record: array<string, mixed>, json: string}
     */
    public static function freezeDecision(
        string $campaign,
        ?array $spec,
        bool $granted,
        string $decidedAt,
        string $fallbackVersion = self::DEFAULT_CONSENT_VERSION,
    ): array {
        $purpose = self::cleanText($spec['purpose'] ?? ($spec['processing_purpose'] ?? ''), self::MAX_PURPOSE_LEN);
        $clause = self::cleanText($spec['consent_text'] ?? '', self::MAX_CLAUSE_LEN);
        $computedVer = self::computeVersionHash($purpose, $clause);
        $explicitVer = trim((string) ($spec['consent_version'] ?? ''));
        $version = $fallbackVersion;
        if ($computedVer !== '') {
            $version = $computedVer;
        } elseif ($explicitVer !== '') {
            $version = $explicitVer;
        }

        $record = [
            'campaign'        => $campaign,
            'purpose'         => $purpose,
            'consent_text'    => $clause,
            'consent_version' => $version,
            'granted'         => $granted,
            'decided_at'      => $decidedAt,
        ];
        $json = json_encode([$record], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';

        return ['version' => $version, 'record' => $record, 'json' => $json];
    }

    /**
     * Extracts and stamps confirmation timestamp onto a frozen consent entry stored on a DOI token.
     *
     * @return array{version: string, json: string}|null
     */
    public static function extractConfirmedFromTokenJson(
        ?string $tokenConsentsJson,
        string $campaign,
        string $confirmedAt,
        string $fallbackVersion = self::DEFAULT_CONSENT_VERSION,
    ): ?array {
        $decoded = ($tokenConsentsJson !== null && trim($tokenConsentsJson) !== '')
            ? json_decode($tokenConsentsJson, true)
            : null;
        if (!is_array($decoded)) {
            return null;
        }
        $targetLow = mb_strtolower(trim($campaign), 'UTF-8');
        foreach ($decoded as $entry) {
            $entryCmp = is_array($entry) ? trim((string) ($entry['campaign'] ?? '')) : '';
            if ($entryCmp !== '' && mb_strtolower($entryCmp, 'UTF-8') === $targetLow) {
                return self::freezeDecision($campaign, $entry, true, $confirmedAt, $fallbackVersion);
            }
        }

        return null;
    }

    /**
     * Freezes multiple campaigns against `$catalog` for DOI token storage.
     *
     * @param list<string>                        $campaigns
     * @param array<string, array<string, mixed>> $catalog
     * @return array{version: string, records: list<array<string, mixed>>}
     */
    public static function freezeCatalogBatch(
        array $campaigns,
        array $catalog,
        string $decidedAt,
        string $fallbackVersion = self::DEFAULT_CONSENT_VERSION,
    ): array {
        $records = [];
        $version = $fallbackVersion;
        foreach ($campaigns as $cmp) {
            $frozen = self::freezeDecision($cmp, self::lookupCatalogSpec($catalog, $cmp), true, $decidedAt, $version);
            $records[] = $frozen['record'];
            $version = $frozen['version'];
        }

        return ['version' => $version, 'records' => $records];
    }

    /**
     * Resolves `(consent_version, consents_json)` for a ledger event row.
     *
     * @param array<string, mixed>                $event
     * @param array<string, array<string, mixed>> $catalog
     * @return array{0: string, 1: string}
     */
    public static function resolveEventConsentPair(
        array $event,
        array $catalog,
        string $campaign,
        string $status,
        string $occurredAt,
    ): array {
        $fallbackVer = trim((string) ($event['consent_version'] ?? '')) ?: self::DEFAULT_CONSENT_VERSION;
        $rawJson = $event['consents_json'] ?? null;
        if (is_string($rawJson)) {
            $trimmed = trim($rawJson);
            if ($trimmed !== '' && $trimmed !== '{}' && $trimmed !== '[]') {
                return [$fallbackVer, $trimmed];
            }
        } elseif (is_array($rawJson) && $rawJson !== []) {
            $enc = json_encode($rawJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($enc !== false) {
                return [$fallbackVer, $enc];
            }
        }

        $frozen = self::freezeDecision(
            $campaign,
            self::lookupCatalogSpec($catalog, $campaign),
            $status !== 'unsubscribed',
            $occurredAt,
            $fallbackVer,
        );

        return [$frozen['version'], $frozen['json']];
    }

    /**
     * @param array<string, array<string, mixed>> $catalog
     * @return array<string, mixed>|null
     */
    private static function lookupCatalogSpec(array $catalog, string $campaign): ?array
    {
        if (isset($catalog[$campaign])) {
            return $catalog[$campaign];
        }
        $target = mb_strtolower($campaign, 'UTF-8');
        foreach ($catalog as $cmpKey => $item) {
            if (mb_strtolower($cmpKey, 'UTF-8') === $target) {
                return $item;
            }
        }

        return null;
    }

    private static function cleanText(mixed $val, int $maxLen): string
    {
        if (!is_scalar($val)) {
            return '';
        }
        $collapsed = preg_replace('/\s+/u', ' ', trim((string) $val));

        return mb_substr(is_string($collapsed) ? $collapsed : '', 0, $maxLen, 'UTF-8');
    }
}
