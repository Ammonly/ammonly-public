<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Seo\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Seo\Domain\Repository\TierSeoPublisherRepositoryInterface;
use App\Core\Seo\Infrastructure\Repository\SqlTierSeoPublisherRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Resolves tier-scoped Schema.org context URL, publisher name, and publisher logo URL for ANY `AppTier` (`1..N`).
 *
 * Strictly queries only `{prefix}core_settings_records` and `{prefix}mod_structure_records` of the active tier
 * (zero cross-tier SQL, zero hardcoded external domains, safe empty fallbacks when unconfigured).
 */
final readonly class TierSeoPublisherResolver
{
    /**
     * Builds a `KnowledgeGraphSchemaBuilder` hydrated from the active tier's own settings and structure tables.
     */
    public static function createSchemaBuilder(
        PDO|TierSeoPublisherRepositoryInterface|null $pdo,
        AppTier $tier,
        string $defaultLanguage = 'en',
    ): KnowledgeGraphSchemaBuilder {
        $meta = self::resolvePublisherMetadata($pdo, $tier);

        return new KnowledgeGraphSchemaBuilder(
            $meta['schema_context_url'],
            $defaultLanguage,
            $meta['publisher_name'],
            $meta['publisher_logo_url']
        );
    }

    /**
     * Builds a `SiteIdentitySchemaBuilder` hydrated from the active tier's own settings and structure tables.
     */
    public static function createSiteIdentityBuilder(
        PDO|TierSeoPublisherRepositoryInterface|null $pdo,
        AppTier $tier,
        string $defaultLanguage = 'en',
    ): SiteIdentitySchemaBuilder {
        $meta = self::resolvePublisherMetadata($pdo, $tier);

        return new SiteIdentitySchemaBuilder(
            $meta['schema_context_url'],
            $defaultLanguage,
            $meta['publisher_name'],
            $meta['legal_name'],
            $meta['publisher_logo_url'],
            $meta['entity_role_type'],
            $meta['contact_display_scope'],
            $meta['same_as_urls'],
            $meta['software_application_category']
        );
    }

    /**
     * @return array{
     *     schema_context_url: string,
     *     publisher_name: string,
     *     brand_name?: string,
     *     legal_name: string,
     *     publisher_logo_url: string,
     *     entity_role_type: string,
     *     contact_display_scope: string,
     *     same_as_urls: list<string>,
     *     software_application_category: string
     * }
     */
    public static function resolvePublisherMetadata(
        PDO|TierSeoPublisherRepositoryInterface|null $pdo,
        AppTier $tier,
    ): array {
        $fallbackName = 'Ammonly ' . ucfirst($tier->value);
        $envContext = trim((string) ($_SERVER['AMMONLY_SCHEMA_CONTEXT_URL']
            ?? ($_ENV['AMMONLY_SCHEMA_CONTEXT_URL'] ?? '')));

        if ($pdo === null) {
            return [
                'schema_context_url'            => $envContext,
                'publisher_name'                => $fallbackName,
                'legal_name'                    => '',
                'publisher_logo_url'            => '',
                'entity_role_type'              => 'seller',
                'contact_display_scope'         => 'everywhere',
                'same_as_urls'                  => [],
                'software_application_category' => '',
            ];
        }

        $repository = $pdo instanceof PDO ? new SqlTierSeoPublisherRepository($pdo) : $pdo;
        $prefix = $tier->prefix();
        $settings = $repository->fetchTierSeoSettings($prefix, $tier->value);
        $structure = $repository->fetchTierStructureIdentity($prefix);

        $scopedCtxKey = $tier->value . '.seo_schema_context_url';
        $scopedLogoKey = $tier->value . '.logo_url';
        $scopedSameAs = $tier->value . '.seo_same_as_urls';
        $scopedAppCat = $tier->value . '.seo_software_application_category';
        $scopedRole = $tier->value . '.entity_role_type';
        $scopedScope = $tier->value . '.contact_display_scope';

        $contextUrl = self::firstNonEmpty([
            $settings[$scopedCtxKey] ?? '',
            $settings['seo_schema_context_url'] ?? '',
            $envContext,
        ]);
        $brandName = self::firstNonEmpty([
            $settings[$tier->value . '.brand_name'] ?? '',
            $settings['brand_name'] ?? '',
        ]);
        $legalName = self::firstNonEmpty([
            $structure['name'],
            $settings[$tier->value . '.company_name'] ?? '',
            $settings['company_name'] ?? '',
        ]);
        $publisherName = self::firstNonEmpty([
            $brandName,
            $legalName,
            $settings['app_name'] ?? '',
            $fallbackName,
        ]);
        $publisherLogo = self::firstNonEmpty([
            $structure['logo'],
            $settings[$scopedLogoKey] ?? '',
            $settings['logo_url'] ?? '',
        ]);
        $rawSameAs = self::firstNonEmpty([$settings[$scopedSameAs] ?? '', $settings['seo_same_as_urls'] ?? '']);

        return [
            'schema_context_url'            => $contextUrl,
            'publisher_name'                => $publisherName,
            'brand_name'                    => $brandName,
            'legal_name'                    => $legalName,
            'publisher_logo_url'            => $publisherLogo,
            'entity_role_type'              => SiteIdentitySchemaBuilder::normalizeEntityRoleType(
                self::firstNonEmpty([$settings[$scopedRole] ?? '', $settings['entity_role_type'] ?? ''])
            ),
            'contact_display_scope'         => SiteIdentitySchemaBuilder::normalizeContactDisplayScope(
                self::firstNonEmpty([$settings[$scopedScope] ?? '', $settings['contact_display_scope'] ?? ''])
            ),
            'same_as_urls'                  => SiteIdentitySchemaBuilder::parseSameAsUrls($rawSameAs),
            'software_application_category' => self::firstNonEmpty([
                $settings[$scopedAppCat] ?? '',
                $settings['seo_software_application_category'] ?? '',
            ]),
        ];
    }

    /**
     * @param list<string> $candidates
     */
    private static function firstNonEmpty(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return '';
    }
}
