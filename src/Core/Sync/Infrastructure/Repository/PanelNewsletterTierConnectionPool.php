<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\MultiDbRouter;
use App\Core\Exception\DatabaseConnectionException;
use App\Core\Sync\Domain\Service\NewsletterCategoryMergeEngine;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use PDO;
use PDOException;

/**
 * Tier-scoped PDO connection switcher and zero-join reconciliation comparator for Panel Newsletter sync.
 *
 * On the Panel Control Plane (`ammonly_panel`), `usr_panel` only holds DML grants on `p_*` tables while
 * `db.tiers.crm` (`usr_crm`) and `db.tiers.shop` (`usr_shop`) hold isolated grants on `c_*` and `s_*`.
 * Non-Panel tiers (`Shop`, `CRM`) have empty `db.tiers`, guaranteeing Shop never connects to CRM.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class PanelNewsletterTierConnectionPool
{
    private PDO $crmPdo;
    private PDO $shopPdo;

    public function __construct(
        private PDO $panelPdo,
        ?PDO $crmPdo = null,
        ?PDO $shopPdo = null
    ) {
        $this->crmPdo = $crmPdo ?? $panelPdo;
        $this->shopPdo = $shopPdo ?? $panelPdo;
    }

    /**
     * Resolves isolated Panel (`p_`), CRM (`c_`), and Shop (`s_`) PDO connections when running on Panel.
     *
     * @param array<string, mixed>|null $config Optional configuration override for deterministic unit testing.
     */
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
     * Compares Shop subscriptions against CRM records in memory without cross-tier SQL JOINs.
     *
     * @return list<int>
     */
    public function findShopReconciliationIds(int $limit = 100): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $shopStmt = $this->shopPdo->prepare(
            'SELECT `id`, `email`, `status`, `category_states_json` '
            . "FROM `{$shopPrefix}mod_newsletter_subscriptions` ORDER BY `updated_at` DESC, `id` DESC LIMIT :lim"
        );
        $shopStmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $shopStmt->execute();
        $shopRows = $shopStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($shopRows === []) {
            return [];
        }

        $crmByEmail = $this->indexCrmByEmails(array_column($shopRows, 'email'));
        $ids = [];
        foreach ($shopRows as $s) {
            $email = strtolower(trim((string) ($s['email'] ?? '')));
            $c = $crmByEmail[$email] ?? null;
            $statesDiffer = $this->statesDiffer(
                (string) ($s['category_states_json'] ?? ''),
                (string) ($c['category_states_json'] ?? '')
            );
            $statusDiffers = (string) ($s['status'] ?? '') !== (string) ($c['newsletter_status'] ?? '');
            if ($c === null || $statesDiffer || $statusDiffers) {
                $ids[] = (int) $s['id'];
            }
        }

        return $ids;
    }

    /**
     * Compares CRM newsletter records against Shop subscriptions in memory without cross-tier SQL JOINs.
     *
     * @return list<int>
     */
    public function findCrmReconciliationIds(int $limit = 100): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $crmStmt = $this->crmPdo->prepare(
            'SELECT `id`, `email`, `newsletter_status`, `category_states_json`, `special_access` '
            . "FROM `{$crmPrefix}mod_newsletter_records` ORDER BY `updated_at` DESC, `id` DESC LIMIT :lim"
        );
        $crmStmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $crmStmt->execute();
        $crmRows = $crmStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($crmRows === []) {
            return [];
        }

        $shopByEmail = $this->indexShopByEmails(array_column($crmRows, 'email'));
        $ids = [];
        foreach ($crmRows as $c) {
            $email = strtolower(trim((string) ($c['email'] ?? '')));
            $s = $shopByEmail[$email] ?? null;
            if ($this->crmRowNeedsShopSync($c, $s)) {
                $ids[] = (int) $c['id'];
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed>      $crmRow
     * @param array<string, mixed>|null $shopRow
     */
    private function crmRowNeedsShopSync(array $crmRow, ?array $shopRow): bool
    {
        $specialAccess = (int) ($crmRow['special_access'] ?? 1);
        if ($shopRow === null) {
            return $specialAccess === 1;
        }
        $statesDiffer = $this->statesDiffer(
            (string) ($crmRow['category_states_json'] ?? ''),
            (string) ($shopRow['category_states_json'] ?? '')
        );
        $statusDiffers = (string) ($crmRow['newsletter_status'] ?? '') !== (string) ($shopRow['status'] ?? '');
        $revokedInCrm = $specialAccess !== 1 && (string) ($shopRow['status'] ?? '') !== 'unsubscribed';

        return $statesDiffer || $statusDiffers || $revokedInCrm;
    }

    private function statesDiffer(string $leftJson, string $rightJson): bool
    {
        if ($leftJson === $rightJson) {
            return false;
        }
        $engine = new NewsletterCategoryMergeEngine();

        return $engine->parseCategoryStates($leftJson) != $engine->parseCategoryStates($rightJson);
    }

    /**
     * @param list<mixed> $rawEmails
     * @return array<string, array<string, mixed>>
     */
    private function indexCrmByEmails(array $rawEmails): array
    {
        return $this->indexRowsByEmail(
            $this->crmPdo,
            AppTier::crm()->moduleTable('newsletter'),
            '`email`, `newsletter_status`, `category_states_json`',
            $rawEmails
        );
    }

    /**
     * @param list<mixed> $rawEmails
     * @return array<string, array<string, mixed>>
     */
    private function indexShopByEmails(array $rawEmails): array
    {
        return $this->indexRowsByEmail(
            $this->shopPdo,
            AppTier::shop()->prefix() . 'mod_newsletter_subscriptions',
            '`email`, `status`, `category_states_json`',
            $rawEmails
        );
    }

    /**
     * @param list<mixed> $rawEmails
     * @return array<string, array<string, mixed>>
     */
    private function indexRowsByEmail(PDO $pdo, string $table, string $cols, array $rawEmails): array
    {
        $emails = array_values(array_unique(array_filter(
            array_map(static fn(mixed $e): string => strtolower(trim((string) $e)), $rawEmails),
            static fn(string $e): bool => $e !== ''
        )));
        if ($emails === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($emails as $idx => $email) {
            $key = ":e{$idx}";
            $placeholders[] = $key;
            $params[$key] = $email;
        }

        $stmt = $pdo->prepare("SELECT {$cols} FROM `{$table}` WHERE `email` IN (" . implode(', ', $placeholders) . ')');
        $stmt->execute($params);
        $indexed = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $indexed[strtolower(trim((string) ($row['email'] ?? '')))] = $row;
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
