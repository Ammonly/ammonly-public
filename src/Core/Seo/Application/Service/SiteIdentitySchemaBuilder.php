<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Seo\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Tier-agnostic Schema.org JSON-LD `@graph` Builder for Homepage & Landing Views (`Brand` / `Organization`,
 * `sameAs`, `WebSite` `SearchAction`, optional `SoftwareApplication`, and `Person` licensor).
 *
 * Strictly enforces Zero Hardcoded External Domains: emits `''` when `$schemaContextUrl` is empty,
 * and populates `sameAs` / `SoftwareApplication` exclusively from operator-configured settings.
 */
final readonly class SiteIdentitySchemaBuilder
{
    private const int JSON_SAFE_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    private const array ALLOWED_ROLE_TYPES = ['seller', 'licensor', 'operator'];
    private const array ALLOWED_CONTACT_SCOPES = ['everywhere', 'contact_only'];
    private const array HOST_SOCIAL_MAP = [
        'github.com'    => ['label' => 'GitHub', 'icon' => 'bi-github'],
        'youtube.com'   => ['label' => 'YouTube', 'icon' => 'bi-youtube'],
        'youtu.be'      => ['label' => 'YouTube', 'icon' => 'bi-youtube'],
        'linkedin.com'  => ['label' => 'LinkedIn', 'icon' => 'bi-linkedin'],
        'facebook.com'  => ['label' => 'Facebook', 'icon' => 'bi-facebook'],
        'instagram.com' => ['label' => 'Instagram', 'icon' => 'bi-instagram'],
        'x.com'         => ['label' => 'X', 'icon' => 'bi-twitter-x'],
        'twitter.com'   => ['label' => 'X', 'icon' => 'bi-twitter-x'],
    ];

    private string $normalizedContextUrl;

    /**
     * @param list<string> $sameAsUrls
     */
    public function __construct(
        string $schemaContextUrl = '',
        private string $defaultLanguage = 'en',
        private string $brandName = 'Ammonly',
        private string $entityLegalName = '',
        private string $logoUrl = '',
        private string $entityRoleType = 'seller',
        private string $contactDisplayScope = 'everywhere',
        private array $sameAsUrls = [],
        private string $softwareApplicationCategory = '',
        private string $publicBrandName = '',
    ) {
        $this->normalizedContextUrl = rtrim(trim($schemaContextUrl), '/');
    }

    public static function normalizeEntityRoleType(string $raw): string
    {
        $clean = strtolower(trim($raw));

        return in_array($clean, self::ALLOWED_ROLE_TYPES, true) ? $clean : 'seller';
    }

    public static function normalizeContactDisplayScope(string $raw): string
    {
        $clean = strtolower(trim($raw));

        return in_array($clean, self::ALLOWED_CONTACT_SCOPES, true) ? $clean : 'everywhere';
    }

    /**
     * Hydrates an instance from a tier/storefront configuration map (`storefront_config` or tier settings).
     *
     * @param array<string, mixed> $config
     */
    public static function fromIdentityConfigMap(
        array $config,
        string $fallbackContextUrl = '',
        string $locale = 'en',
        string $fallbackBrand = 'Ammonly',
    ): self {
        $ctxUrl = trim((string) ($config['seo_schema_context_url'] ?? '')) ?: trim($fallbackContextUrl);
        $rawSameAs = $config['seo_same_as_urls'] ?? [];
        /** @var list<string> $sameAs */
        $sameAs = is_array($rawSameAs)
            ? array_values(array_filter($rawSameAs, 'is_string'))
            : self::parseSameAsUrls((string) $rawSameAs);
        $appName = trim((string) ($config['app_name'] ?? $fallbackBrand));
        $brandShort = trim(explode(' - ', $appName, 2)[0]);
        $effApp = $appName !== '' ? $appName : $fallbackBrand;
        $effLang = ($locale !== '' && $locale !== '*') ? $locale : 'en';
        $explicitBrand = trim((string) ($config['brand_name'] ?? ($config['shop.brand_name'] ?? '')));

        return new self(
            schemaContextUrl: $ctxUrl,
            defaultLanguage: $effLang,
            brandName: $brandShort !== '' ? $brandShort : $effApp,
            entityLegalName: trim((string) ($config['company_name'] ?? '')),
            logoUrl: trim((string) ($config['logo_url'] ?? '')),
            entityRoleType: (string) ($config['entity_role_type'] ?? 'seller'),
            contactDisplayScope: (string) ($config['contact_display_scope'] ?? 'everywhere'),
            sameAsUrls: $sameAs,
            softwareApplicationCategory: trim((string) ($config['seo_software_application_category'] ?? '')),
            publicBrandName: $explicitBrand,
        );
    }

    /**
     * Parses and validates comma-, semicolon-, or newline-separated `https://` profile URLs.
     *
     * @return list<string>
     */
    public static function parseSameAsUrls(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }
        $parts = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts)) {
            return [];
        }

        $valid = [];
        foreach ($parts as $candidate) {
            $url = trim($candidate);
            if (
                str_starts_with(strtolower($url), 'https://')
                && preg_match('/[\x00-\x20\x7F<>"\']/', $url) !== 1
                && filter_var($url, FILTER_VALIDATE_URL) !== false
            ) {
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                if ($host !== '' && str_contains($host, '.') && !in_array($url, $valid, true)) {
                    $valid[] = $url;
                }
            }
        }

        return $valid;
    }

    /**
     * Maps validated `sameAs` URLs to accessible Bootstrap Icon descriptors for footer rendering.
     *
     * @param list<string> $sameAsUrls
     * @return list<array{url: string, label: string, icon: string}>
     */
    public static function buildSocialLinksForFooter(array $sameAsUrls): array
    {
        $links = [];
        foreach ($sameAsUrls as $url) {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
            $fallback = ['label' => $host !== '' ? $host : 'Profile', 'icon' => 'bi-globe2'];
            $meta = self::HOST_SOCIAL_MAP[$host] ?? $fallback;
            $links[] = [
                'url'   => $url,
                'label' => $meta['label'],
                'icon'  => $meta['icon'],
            ];
        }

        return $links;
    }

    /**
     * Builds unified homepage / landing `@graph` JSON-LD (`Brand`/`Organization`, `WebSite`, `SoftwareApplication`).
     *
     * @param array{
     *     site_url: string,
     *     base_url?: string,
     *     language?: string,
     *     description?: string,
     *     search_url_template?: string,
     *     operating_system?: string,
     *     contact_email?: string,
     *     contact_phone?: string
     * } $params
     */
    public function buildHomeIdentityGraphJsonLd(array $params): string
    {
        if ($this->normalizedContextUrl === '') {
            return '';
        }
        $baseUrl = rtrim(trim((string) ($params['base_url'] ?? '')), '/');
        $siteUrl = $this->qualifyUrl(trim((string) ($params['site_url'] ?? '/')), $baseUrl);
        if ($siteUrl === '') {
            return '';
        }

        $lang = trim((string) ($params['language'] ?? '')) ?: $this->defaultLanguage;
        $desc = trim((string) ($params['description'] ?? ''));
        $role = self::normalizeEntityRoleType($this->entityRoleType);
        $scope = self::normalizeContactDisplayScope($this->contactDisplayScope);
        $idAnchor = rtrim($siteUrl, '/') . '#identity';
        $licensorAnchor = rtrim($siteUrl, '/') . '#licensor';

        $graph = [$this->buildPrimaryIdentityNode($idAnchor, $siteUrl, $role, $scope, $baseUrl, $params)];
        if ($role === 'licensor' && trim($this->entityLegalName) !== '') {
            $graph[] = [
                '@type' => 'Person',
                '@id'   => $licensorAnchor,
                'name'  => trim($this->entityLegalName),
            ];
        }

        $graph[] = $this->buildWebSiteNode(
            $siteUrl,
            $idAnchor,
            $lang,
            $desc,
            trim((string) ($params['search_url_template'] ?? '')),
            $baseUrl
        );

        $appCat = trim($this->softwareApplicationCategory);
        if ($appCat !== '') {
            $graph[] = $this->buildSoftwareApplicationNode(
                $siteUrl,
                $appCat,
                trim((string) ($params['operating_system'] ?? '')) ?: 'Linux, Docker',
                $desc,
                $role === 'licensor' && trim($this->entityLegalName) !== '' ? $licensorAnchor : $idAnchor,
                $role === 'licensor' && trim($this->entityLegalName) !== ''
            );
        }

        return (string) json_encode(
            ['@context' => $this->normalizedContextUrl, '@graph' => $graph],
            self::JSON_SAFE_FLAGS
        );
    }

    /**
     * @param array<string, string> $params
     * @return array<string, mixed>
     */
    private function buildPrimaryIdentityNode(
        string $idAnchor,
        string $siteUrl,
        string $role,
        string $scope,
        string $baseUrl,
        array $params,
    ): array {
        $isLicensor = $role === 'licensor';
        $effBrand = 'Ammonly';
        if (trim($this->publicBrandName) !== '') {
            $effBrand = trim($this->publicBrandName);
        } elseif (trim($this->brandName) !== '') {
            $effBrand = trim($this->brandName);
        }
        $effOrgName = $effBrand;
        if (!$isLicensor && trim($this->publicBrandName) === '' && trim($this->entityLegalName) !== '') {
            $effOrgName = trim($this->entityLegalName);
        }

        $node = [
            '@type' => $isLicensor ? 'Brand' : 'Organization',
            '@id'   => $idAnchor,
            'name'  => $effOrgName,
            'url'   => $siteUrl,
        ];
        if (trim($this->logoUrl) !== '') {
            $node['logo'] = [
                '@type' => 'ImageObject',
                'url'   => $this->qualifyUrl(trim($this->logoUrl), $baseUrl),
            ];
        }
        if ($this->sameAsUrls !== []) {
            $node['sameAs'] = array_values($this->sameAsUrls);
        }
        if (!$isLicensor && $scope !== 'contact_only') {
            $contactPoint = $this->buildOptionalContactPoint($params);
            if ($contactPoint !== null) {
                $node['contactPoint'] = [$contactPoint];
            }
        }

        return $node;
    }

    /**
     * @param array<string, string> $params
     * @return array<string, string>|null
     */
    private function buildOptionalContactPoint(array $params): ?array
    {
        $email = trim((string) ($params['contact_email'] ?? ''));
        $phone = trim((string) ($params['contact_phone'] ?? ''));
        if ($email === '' && $phone === '') {
            return null;
        }
        $cp = ['@type' => 'ContactPoint', 'contactType' => 'customer support'];
        if ($email !== '') {
            $cp['email'] = $email;
        }
        if ($phone !== '') {
            $cp['telephone'] = $phone;
        }

        return $cp;
    }

    /** @return array<string, mixed> */
    private function buildWebSiteNode(
        string $siteUrl,
        string $publisherAnchor,
        string $lang,
        string $description,
        string $searchUrlTemplate,
        string $baseUrl,
    ): array {
        $effBrand = trim($this->brandName) !== '' ? trim($this->brandName) : 'Ammonly';
        $node = [
            '@type'      => 'WebSite',
            '@id'        => rtrim($siteUrl, '/') . '#website',
            'name'       => $effBrand,
            'url'        => $siteUrl,
            'inLanguage' => $lang,
            'publisher'  => ['@id' => $publisherAnchor],
        ];
        if ($description !== '') {
            $node['description'] = $description;
        }
        if ($searchUrlTemplate !== '') {
            $node['potentialAction'] = [
                '@type'       => 'SearchAction',
                'target'      => [
                    '@type'       => 'EntryPoint',
                    'urlTemplate' => $this->qualifyUrl($searchUrlTemplate, $baseUrl),
                ],
                'query-input' => 'required name=search_term_string',
            ];
        }

        return $node;
    }

    /** @return array<string, mixed> */
    private function buildSoftwareApplicationNode(
        string $siteUrl,
        string $category,
        string $operatingSystem,
        string $description,
        string $holderAnchor,
        bool $isPersonLicensor,
    ): array {
        $effBrand = trim($this->brandName) !== '' ? trim($this->brandName) : 'Ammonly';
        $node = [
            '@type'               => 'SoftwareApplication',
            '@id'                 => rtrim($siteUrl, '/') . '#software',
            'name'                => $effBrand,
            'url'                 => $siteUrl,
            'applicationCategory' => $category,
            'operatingSystem'     => $operatingSystem,
        ];
        if ($description !== '') {
            $node['description'] = $description;
        }
        if ($isPersonLicensor) {
            $node['author'] = ['@id' => $holderAnchor];
            $node['copyrightHolder'] = ['@id' => $holderAnchor];
        } else {
            $node['publisher'] = ['@id' => $holderAnchor];
        }

        return $node;
    }

    private function qualifyUrl(string $url, string $baseUrl): string
    {
        return ($baseUrl !== '' && str_starts_with($url, '/') && !str_starts_with($url, '//'))
            ? $baseUrl . $url
            : $url;
    }
}
