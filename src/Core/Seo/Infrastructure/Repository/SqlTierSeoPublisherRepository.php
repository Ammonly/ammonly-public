<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Seo\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Seo\Domain\Repository\TierSeoPublisherRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of `TierSeoPublisherRepositoryInterface` strictly scoped to the active tier prefix.
 *
 * @package App\Core\Seo\Infrastructure\Repository
 */
final readonly class SqlTierSeoPublisherRepository implements TierSeoPublisherRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** @return array<string, string> */
    public function fetchTierSeoSettings(string $prefix, string $tierSlug): array
    {
        $table = $prefix . 'core_settings_records';
        $cols = SqlIdentifierValidator::isValid($table)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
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
            $stmt = $this->pdo->prepare($sql);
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
            error_log('[SqlTierSeoPublisherRepository] fetchTierSeoSettings error: ' . $e->getMessage());

            return [];
        }
    }

    /** @return array{name: string, logo: string} */
    public function fetchTierStructureIdentity(string $prefix): array
    {
        $table = $prefix . 'mod_structure_records';
        if (!SqlIdentifierValidator::isValid($table)) {
            return ['name' => '', 'logo' => ''];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if (!isset($cols['name'])) {
            return ['name' => '', 'logo' => ''];
        }

        $safeTable = SqlIdentifierValidator::quote($table);
        $selectLogo = isset($cols['logo']) ? ', `logo`' : '';
        $whereSql = $this->buildStructureWhereSql($cols);
        $orderSql = $this->buildStructureOrderSql($cols);

        $row = false;
        try {
            $stmt = $this->pdo->query("SELECT `name`{$selectLogo} FROM {$safeTable} {$whereSql} {$orderSql} LIMIT 1");
            $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        } catch (PDOException $e) {
            error_log('[SqlTierSeoPublisherRepository] fetchTierStructureIdentity error: ' . $e->getMessage());
        }

        return is_array($row)
            ? ['name' => trim((string) ($row['name'] ?? '')), 'logo' => trim((string) ($row['logo'] ?? ''))]
            : ['name' => '', 'logo' => ''];
    }

    /** @param array<string, mixed> $cols */
    private function buildStructureWhereSql(array $cols): string
    {
        $conds = [];
        if (isset($cols['special_access'])) {
            $conds[] = '`special_access` = 1';
        }
        if (isset($cols['status'])) {
            $conds[] = "`status` = 'active'";
        }

        return $conds !== [] ? 'WHERE ' . implode(' AND ', $conds) : '';
    }

    /** @param array<string, mixed> $cols */
    private function buildStructureOrderSql(array $cols): string
    {
        $orderParts = [];
        if (isset($cols['is_storefront_default'])) {
            $orderParts[] = '`is_storefront_default` DESC';
        }
        if (isset($cols['parent_id'])) {
            $orderParts[] = 'CASE WHEN `parent_id` IS NULL OR `parent_id` = 0 THEN 0 ELSE 1 END ASC';
        }
        $orderParts[] = '`id` ASC';

        return 'ORDER BY ' . implode(', ', $orderParts);
    }
}
