<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\MultiDbRouter;
use App\Core\Exception\DatabaseConnectionException;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use PDO;
use PDOException;

/**
 * Multi-tier PDO connection pool for the Panel Control Plane (`ammonly_panel`).
 *
 * Routes per-tier SQL queries to their isolated MariaDB tier credentials without cross-tier SQL JOINs,
 * while falling back transparently to `$primaryPdo` in single-PDO SQLite unit tests.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class PanelShopTierConnectionPool
{
    private PDO $helpdeskPdo;
    private PDO $crmPdo;
    private PDO $shopPdo;
    /** @var array<string, PDO> Keyed by canonical table prefix (e.g. 'c_' => PDO). */
    private array $pdosByPrefix;
    private bool $isSingleConnection;

    /**
     * @param array<string, PDO> $extraPdosByPrefix
     */
    public function __construct(
        private PDO $panelPdo,
        ?PDO $crmPdo = null,
        ?PDO $shopPdo = null,
        ?PDO $helpdeskPdo = null,
        array $extraPdosByPrefix = [],
    ) {
        $this->crmPdo = $crmPdo ?? $panelPdo;
        $this->shopPdo = $shopPdo ?? $panelPdo;
        $this->helpdeskPdo = $helpdeskPdo ?? $panelPdo;
        $this->pdosByPrefix = array_merge([
            AppTier::panel()->prefix() => $this->panelPdo,
            AppTier::crm()->prefix() => $this->crmPdo,
            AppTier::shop()->prefix() => $this->shopPdo,
            AppTier::helpdesk()->prefix() => $this->helpdeskPdo,
        ], $extraPdosByPrefix);
        $this->isSingleConnection = $this->crmPdo === $panelPdo
            && $this->shopPdo === $panelPdo
            && $this->helpdeskPdo === $panelPdo
            && $extraPdosByPrefix === [];
    }

    /**
     * Resolves isolated per-tier PDO connections when running on Panel.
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

        $resolve = static fn(AppTier $t): PDO => is_array($tiers[$t->value] ?? null)
            ? self::openTierPdo($t, $rootConfig, $primaryPdo)
            : $primaryPdo;

        $extra = [];
        foreach (AppTier::cases() as $registeredTier) {
            $slug = $registeredTier->value;
            if (!in_array($slug, ['panel', 'crm', 'shop', 'helpdesk'], true) && is_array($tiers[$slug] ?? null)) {
                $extra[$registeredTier->prefix()] = self::openTierPdo($registeredTier, $rootConfig, $primaryPdo);
            }
        }

        return new self(
            $resolve(AppTier::from('panel')),
            $resolve(AppTier::from('crm')),
            $resolve(AppTier::from('shop')),
            $resolve(AppTier::from('helpdesk')),
            $extra
        );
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
        if ($this->isSingleConnection) {
            return $this->panelPdo;
        }
        $prefix = TierRegistry::extractTablePrefix($table);
        if ($prefix !== null && isset($this->pdosByPrefix[$prefix])) {
            return $this->pdosByPrefix[$prefix];
        }

        return $this->panelPdo;
    }

    public function pdoForSql(string $sql): PDO
    {
        if ($this->isSingleConnection) {
            return $this->panelPdo;
        }
        $escapedPrefixes = array_map(
            static fn(string $p): string => preg_quote($p, '/'),
            TierRegistry::prefixes()
        );
        $pattern = '/`((?:' . implode('|', $escapedPrefixes) . ')\w+)`/';
        if (preg_match($pattern, $sql, $matches) === 1) {
            return $this->pdoForTable($matches[1]);
        }

        return $this->panelPdo;
    }

    /** @return list<PDO> */
    public function uniqueConnections(): array
    {
        $seen = [];
        $unique = [];
        foreach ($this->pdosByPrefix as $conn) {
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
