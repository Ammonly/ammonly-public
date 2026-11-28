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
 * Multi-tier PDO connection pool for the Panel Control Plane (`ammonly_panel`).
 *
 * Routes `p_*`, `h_*`, `c_*`, and `s_*` SQL queries to their isolated MariaDB tier credentials
 * (`usr_panel`, `usr_helpdesk`, `usr_crm`, `usr_shop`) without cross-tier SQL JOINs, while falling
 * back transparently to `$primaryPdo` in single-PDO SQLite unit tests.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class PanelShopTierConnectionPool
{
    private PDO $helpdeskPdo;
    private PDO $crmPdo;
    private PDO $shopPdo;

    public function __construct(
        private PDO $panelPdo,
        ?PDO $crmPdo = null,
        ?PDO $shopPdo = null,
        ?PDO $helpdeskPdo = null
    ) {
        $this->crmPdo = $crmPdo ?? $panelPdo;
        $this->shopPdo = $shopPdo ?? $panelPdo;
        $this->helpdeskPdo = $helpdeskPdo ?? $panelPdo;
    }

    /**
     * Resolves isolated Panel, Helpdesk, CRM, and Shop PDO connections when running on Panel.
     *
     * @param array<string, mixed>|null $config Optional configuration override for deterministic unit tests.
     */
    public static function fromEnvironment(PDO $primaryPdo, ?array $config = null): self
    {
        if ((string) $primaryPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && $config === null) {
            return new self($primaryPdo, $primaryPdo, $primaryPdo, $primaryPdo);
        }

        $rootConfig = $config ?? InstallerConfigLoader::load();
        $tiers = is_array($rootConfig['db']['tiers'] ?? null) ? $rootConfig['db']['tiers'] : [];
        if ($tiers === []) {
            return new self($primaryPdo, $primaryPdo, $primaryPdo, $primaryPdo);
        }

        $panelPdo = isset($tiers['panel']) && is_array($tiers['panel'])
            ? self::openTierPdo(AppTier::Panel, $rootConfig, $primaryPdo)
            : $primaryPdo;
        $crmPdo = isset($tiers['crm']) && is_array($tiers['crm'])
            ? self::openTierPdo(AppTier::Crm, $rootConfig, $primaryPdo)
            : $primaryPdo;
        $shopPdo = isset($tiers['shop']) && is_array($tiers['shop'])
            ? self::openTierPdo(AppTier::Shop, $rootConfig, $primaryPdo)
            : $primaryPdo;
        $helpdeskPdo = isset($tiers['helpdesk']) && is_array($tiers['helpdesk'])
            ? self::openTierPdo(AppTier::Helpdesk, $rootConfig, $primaryPdo)
            : $primaryPdo;

        return new self($panelPdo, $crmPdo, $shopPdo, $helpdeskPdo);
    }

    public function panel(): PDO
    {
        return $this->panelPdo;
    }

    public function helpdesk(): PDO
    {
        return $this->helpdeskPdo;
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
        $prefix = substr(trim($table), 0, 2);

        return match ($prefix) {
            'c_'    => $this->crmPdo,
            'h_'    => $this->helpdeskPdo,
            's_'    => $this->shopPdo,
            default => $this->panelPdo,
        };
    }

    public function pdoForSql(string $sql): PDO
    {
        if (preg_match('/`([phcs]_\w+)`/', $sql, $matches) === 1) {
            return $this->pdoForTable($matches[1]);
        }

        return $this->panelPdo;
    }

    /** @return list<PDO> */
    public function uniqueConnections(): array
    {
        $seen = [];
        $unique = [];
        foreach ([$this->panelPdo, $this->crmPdo, $this->shopPdo, $this->helpdeskPdo] as $conn) {
            $oid = spl_object_id($conn);
            if (!isset($seen[$oid])) {
                $seen[$oid] = true;
                $unique[] = $conn;
            }
        }

        return $unique;
    }

    /** @param array<string, mixed> $rootConfig */
    private static function openTierPdo(AppTier $tier, array $rootConfig, PDO $fallback): PDO
    {
        try {
            $tierDb = InstallerConfigLoader::resolveTierDbConfig($tier, $rootConfig);
            return (new MultiDbRouter(['default' => $tierDb]))->getConnection('default');
        } catch (DatabaseConnectionException | PDOException $e) {
            error_log('[PanelShopTierConnectionPool] Tier DB fallback (' . $tier->value . '): ' . $e->getMessage());
            return $fallback;
        }
    }
}
