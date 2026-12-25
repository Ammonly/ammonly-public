<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cms\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Value Object representing an approved GDPR consent checkbox configured on a `cms_form`
 * and capable of freezing exact consent wording + cryptographic SHA-256 version evidence.
 *
 * @package App\Core\Cms\Domain\Model
 */
final readonly class CmsFormConsentClause
{
    /**
     * @param array<string, string> $wordings
     */
    public function __construct(
        public string $clauseKey,
        public array $wordings,
        public bool $required = true,
        public bool $requireDoubleOptIn = false,
        public ?string $campaignPublicName = null,
        public string $explicitVersion = '2026.1',
    ) {
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): ?self
    {
        $rawKey = strtolower(trim((string) ($raw['clause_key'] ?? ($raw['key'] ?? ''))));
        $cleanKey = trim(preg_replace('/[^\w]/', '_', $rawKey) ?? '', '_');
        if ($cleanKey === '' || preg_match('/^[a-z]\w{0,63}$/', $cleanKey) !== 1) {
            return null;
        }

        $wordings = self::parseWordings($raw['wordings'] ?? null, $raw['wording'] ?? ($raw['label'] ?? ''));
        if ($wordings === []) {
            return null;
        }

        $campaign = isset($raw['campaign_public_name']) ? trim((string) $raw['campaign_public_name']) : '';
        $ver = isset($raw['version']) ? trim((string) $raw['version']) : '';
        $cleanVer = preg_replace('/[^\w.\-]/', '', $ver) ?? '';

        return new self(
            clauseKey: $cleanKey,
            wordings: $wordings,
            required: self::toBool($raw['required'] ?? true),
            requireDoubleOptIn: self::toBool($raw['require_double_opt_in'] ?? false),
            campaignPublicName: $campaign !== '' ? mb_substr($campaign, 0, 191, 'UTF-8') : null,
            explicitVersion: $cleanVer !== '' ? substr($cleanVer, 0, 24) : '2026.1',
        );
    }

    public function wordingForLocale(string $locale): string
    {
        $lang = strtolower(substr(trim($locale), 0, 2));
        $firstKey = array_key_first($this->wordings);

        return $this->wordings[$lang]
            ?? $this->wordings['en']
            ?? ($firstKey !== null ? $this->wordings[$firstKey] : '');
    }

    public function versionForLocale(string $locale): string
    {
        $wording = $this->wordingForLocale($locale);
        $digest = substr(hash('sha256', $wording), 0, 12);

        return $this->explicitVersion . ':sha256-' . $digest;
    }

    /**
     * Freezes an immutable GDPR consent audit proof record for the visitor's decision.
     *
     * @return array{
     *     clause_key: string,
     *     wording: string,
     *     version: string,
     *     required: bool,
     *     granted: bool,
     *     require_double_opt_in: bool,
     *     campaign_public_name: ?string,
     *     decided_at: string
     * }
     */
    public function freezeDecision(bool $granted, string $locale, string $decidedAtUtc): array
    {
        return [
            'clause_key'            => $this->clauseKey,
            'wording'               => $this->wordingForLocale($locale),
            'version'               => $this->versionForLocale($locale),
            'required'              => $this->required,
            'granted'               => $granted,
            'require_double_opt_in' => $this->requireDoubleOptIn,
            'campaign_public_name'  => $this->campaignPublicName,
            'decided_at'            => $decidedAtUtc,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'clause_key'            => $this->clauseKey,
            'wordings'              => $this->wordings,
            'required'              => $this->required,
            'require_double_opt_in' => $this->requireDoubleOptIn,
            'campaign_public_name'  => $this->campaignPublicName,
            'version'               => $this->explicitVersion,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function parseWordings(mixed $rawMap, mixed $fallback): array
    {
        $out = [];
        if (is_array($rawMap)) {
            foreach ($rawMap as $lang => $txt) {
                $code = strtolower(substr(trim((string) $lang), 0, 5));
                $clean = is_scalar($txt) ? mb_substr(trim(strip_tags((string) $txt)), 0, 1000, 'UTF-8') : '';
                if ($code !== '' && $clean !== '') {
                    $out[$code] = $clean;
                }
            }
        }
        $fbClean = is_scalar($fallback) ? mb_substr(trim(strip_tags((string) $fallback)), 0, 1000, 'UTF-8') : '';
        if ($out === [] && $fbClean !== '') {
            $out['en'] = $fbClean;
        }

        return $out;
    }

    private static function toBool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true);
    }
}
