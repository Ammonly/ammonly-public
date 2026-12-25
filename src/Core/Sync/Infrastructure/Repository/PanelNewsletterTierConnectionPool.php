<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\MultiDbRouter;
use App\Core\Exception\DatabaseConnectionException;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use PDO;
use PDOException;

/**
 * Tier-scoped PDO connection switcher and zero-join `event_uuid` reconciliation comparator for Panel Newsletter sync.
 */
final readonly class PanelNewsletterTierConnectionPool
{
    private PDO $crmPdo;
    private PDO $shopPdo;

    public function __construct(
        private PDO $panelPdo,
        ?PDO $crmPdo = null,
        ?PDO $shopPdo = null,
    ) {
        $this->crmPdo = $crmPdo ?? $panelPdo;
        $this->shopPdo = $shopPdo ?? $panelPdo;
    }

    /** @param array<string, mixed>|null $config */
    public static function fromEnvironment(PDO $primaryPdo, ?array $config = null): self
    {
        if ((string) $primaryPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && $config === null) {
            return new self($primaryPdo, $primaryPdo, $primaryPdo);
        }

        $rootConfig = $config ?? InstallerConfigLoader::load();
        $tiers = is_array($rootConfig['db']['tiers'] ?? null) ? $rootConfig['db']['tiers'] : [];
        if ($tiers === []) {
            return new self($primaryPdo, $primaryPdo, $primaryPdo);
        }

        $crmPdo = isset($tiers['crm']) && is_array($tiers['crm'])
            ? self::openTierPdo(AppTier::from('crm'), $rootConfig, $primaryPdo)
            : $primaryPdo;
        $shopPdo = isset($tiers['shop']) && is_array($tiers['shop'])
            ? self::openTierPdo(AppTier::from('shop'), $rootConfig, $primaryPdo)
            : $primaryPdo;

        return new self($primaryPdo, $crmPdo, $shopPdo);
    }

    public function panel(): PDO
    {
        return $this->panelPdo;
    }

    public function crm(): PDO
    {
        return $this->crmPdo;
    }

    public function shop(): PDO
    {
        return $this->shopPdo;
    }

    public function pdoForTable(string $table): PDO
    {
        if (str_starts_with($table, AppTier::crm()->prefix())) {
            return $this->crmPdo;
        }

        return str_starts_with($table, AppTier::shop()->prefix()) ? $this->shopPdo : $this->panelPdo;
    }

    /**
     * Finds Shop `s_mod_newsletter_records` IDs (`special_access = 1`, non-`error`) whose `event_uuid`
     * does not yet exist in CRM `c_mod_newsletter_records`, without cross-tier SQL JOINs.
     *
     * @return list<int>
     */
    public function findShopReconciliationIds(int $limit = 100): array
    {
        $shopTable = AppTier::shop()->moduleTable('form_submissions');
        $shopStmt = $this->shopPdo->prepare(
            "SELECT `id`, `event_uuid` FROM `{$shopTable}` "
            . "WHERE `form_type` = 'newsletter' AND `special_access` = 1 AND `submission_status` != 'error' "
            . 'ORDER BY `id` DESC LIMIT :lim'
        );
        $shopStmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $shopStmt->execute();
        $shopRows = $shopStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($shopRows === []) {
            return [];
        }

        $crmByUuid = $this->indexAccessByEventUuids(
            $this->crmPdo,
            AppTier::crm()->moduleTable('form_submissions'),
            array_column($shopRows, 'event_uuid')
        );
        $ids = [];
        foreach ($shopRows as $s) {
            $uuid = trim((string) ($s['event_uuid'] ?? ''));
            if ($uuid !== '' && !isset($crmByUuid[$uuid])) {
                $ids[] = (int) $s['id'];
            }
        }

        return $ids;
    }

    /**
     * Finds valid CRM `c_mod_newsletter_records` IDs (`newsletter_status != 'error'`) missing in Shop
     * or soft-deleted in CRM while still active in Shop, without cross-tier SQL JOINs.
     *
     * @return list<int>
     */
    public function findCrmReconciliationIds(int $limit = 100): array
    {
        $crmTable = AppTier::crm()->moduleTable('form_submissions');
        $crmStmt = $this->crmPdo->prepare(
            "SELECT `id`, `event_uuid`, `submission_status` AS `newsletter_status`, `special_access` "
            . "FROM `{$crmTable}` WHERE `form_type` = 'newsletter' AND `submission_status` != 'error' "
            . 'ORDER BY `id` DESC LIMIT :lim'
        );
        $crmStmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $crmStmt->execute();
        $crmRows = $crmStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($crmRows === []) {
            return [];
        }

        $shopAccessByUuid = $this->indexAccessByEventUuids(
            $this->shopPdo,
            AppTier::shop()->moduleTable('form_submissions'),
            array_column($crmRows, 'event_uuid')
        );
        $ids = [];
        foreach ($crmRows as $c) {
            $uuid = trim((string) ($c['event_uuid'] ?? ''));
            if ($uuid === '') {
                continue;
            }
            $crmAccess = (int) ($c['special_access'] ?? 1);
            $shopAccess = $shopAccessByUuid[$uuid] ?? null;
            if (($crmAccess === 1 && $shopAccess === null) || ($crmAccess !== 1 && $shopAccess === 1)) {
                $ids[] = (int) $c['id'];
            }
        }

        return $ids;
    }

    /**
     * @param list<mixed> $rawUuids
     * @return array<string, int>
     */
    private function indexAccessByEventUuids(PDO $pdo, string $table, array $rawUuids): array
    {
        $uuids = array_values(array_unique(array_filter(
            array_map(static fn(mixed $u): string => trim((string) $u), $rawUuids),
            static fn(string $u): bool => $u !== ''
        )));
        if ($uuids === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($uuids as $idx => $uuid) {
            $key = ":u{$idx}";
            $placeholders[] = $key;
            $params[$key] = $uuid;
        }

        $stmt = $pdo->prepare(
            "SELECT `event_uuid`, `special_access` FROM `{$table}` "
            . 'WHERE `event_uuid` IN (' . implode(', ', $placeholders) . ')'
        );
        $stmt->execute($params);
        $indexed = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $u = trim((string) ($row['event_uuid'] ?? ''));
            if ($u !== '') {
                $indexed[$u] = (int) ($row['special_access'] ?? 1);
            }
        }

        return $indexed;
    }

    /** @param array<string, mixed> $rootConfig */
    private static function openTierPdo(AppTier $tier, array $rootConfig, PDO $fallback): PDO
    {
        try {
            $tierDb = InstallerConfigLoader::resolveTierDbConfig($tier, $rootConfig);

            return (new MultiDbRouter(['default' => $tierDb]))->getConnection('default');
        } catch (DatabaseConnectionException | PDOException $e) {
            error_log(
                '[PanelNewsletterTierConnectionPool] Tier DB fallback (' . $tier->value . '): ' . $e->getMessage()
            );

            return $fallback;
        }
    }
}
