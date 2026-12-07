<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Seo\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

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
        ?PDO $pdo,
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
        ?PDO $pdo,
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
     *     legal_name: string,
     *     publisher_logo_url: string,
     *     entity_role_type: string,
     *     contact_display_scope: string,
     *     same_as_urls: list<string>,
     *     software_application_category: string
     * }
     */
    public static function resolvePublisherMetadata(?PDO $pdo, AppTier $tier): array
    {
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

        $prefix = $tier->prefix();
        $settings = self::fetchTierSettings($pdo, $prefix, $tier->value);
        $structure = self::fetchTierStructureIdentity($pdo, $prefix);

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
     * @return array<string, string>
     */
    private static function fetchTierSettings(PDO $pdo, string $prefix, string $tierSlug): array
    {
        $table = $prefix . 'core_settings_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if (!isset($cols['setting_key'], $cols['setting_value'])) {
            return [];
        }

        $safeTable = SqlIdentifierValidator::quote($table);
        $whereAccess = isset($cols['special_access']) ? '`special_access` = 1 AND ' : '';
        $sql = "SELECT `setting_key`, `setting_value` FROM {$safeTable} WHERE {$whereAccess}`setting_key` IN ("
            . ":k1, 'seo_schema_context_url', :k2, 'logo_url', :k3, 'company_name', :k8, 'brand_name', 'app_name', "
            . ":k4, 'seo_same_as_urls', :k5, 'seo_software_application_category', "
            . ":k6, 'entity_role_type', :k7, 'contact_display_scope')";

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':k1' => $tierSlug . '.seo_schema_context_url',
                ':k2' => $tierSlug . '.logo_url',
                ':k3' => $tierSlug . '.company_name',
                ':k4' => $tierSlug . '.seo_same_as_urls',
                ':k5' => $tierSlug . '.seo_software_application_category',
                ':k6' => $tierSlug . '.entity_role_type',
                ':k7' => $tierSlug . '.contact_display_scope',
                ':k8' => $tierSlug . '.brand_name',
            ]);
            /** @var array<string, string> $out */
            $out = [];
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                $key = (string) ($row['setting_key'] ?? '');
                if ($key !== '') {
                    $out[$key] = trim((string) ($row['setting_value'] ?? ''));
                }
            }

            return $out;
        } catch (PDOException $e) {
            error_log('[TierSeoPublisherResolver] fetchTierSettings error: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @return array{name: string, logo: string}
     */
    private static function fetchTierStructureIdentity(PDO $pdo, string $prefix): array
    {
        $table = $prefix . 'mod_structure_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if (!isset($cols['name'])) {
            return ['name' => '', 'logo' => ''];
        }

        $safeTable = SqlIdentifierValidator::quote($table);
        $selectLogo = isset($cols['logo']) ? ', `logo`' : '';
        $conds = [];
        if (isset($cols['special_access'])) {
            $conds[] = '`special_access` = 1';
        }
        if (isset($cols['status'])) {
            $conds[] = "`status` = 'active'";
        }
        $whereSql = $conds !== [] ? 'WHERE ' . implode(' AND ', $conds) : '';
        $orderParts = [];
        if (isset($cols['is_storefront_default'])) {
            $orderParts[] = '`is_storefront_default` DESC';
        }
        if (isset($cols['parent_id'])) {
            $orderParts[] = 'CASE WHEN `parent_id` IS NULL OR `parent_id` = 0 THEN 0 ELSE 1 END ASC';
        }
        $orderParts[] = '`id` ASC';
        $orderSql = 'ORDER BY ' . implode(', ', $orderParts);

        $row = false;
        try {
            $stmt = $pdo->query("SELECT `name`{$selectLogo} FROM {$safeTable} {$whereSql} {$orderSql} LIMIT 1");
            $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        } catch (PDOException $e) {
            error_log('[TierSeoPublisherResolver] fetchTierStructureIdentity error: ' . $e->getMessage());
        }

        return is_array($row)
            ? ['name' => trim((string) ($row['name'] ?? '')), 'logo' => trim((string) ($row['logo'] ?? ''))]
            : ['name' => '', 'logo' => ''];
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
