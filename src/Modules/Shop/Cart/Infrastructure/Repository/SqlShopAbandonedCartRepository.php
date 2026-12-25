<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * PDO repository for Tier 4 Shop abandoned cart eligibility queries and recovery token persistence.
 *
 * Queries exclusively canonical Shop tables (`s_mod_cart_records`, `s_mod_users_records`,
 * `s_mod_contacts_records`, `s_mod_newsletter_records`, and `s_mod_orders_records`).
 */
final readonly class SqlShopAbandonedCartRepository
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function findEligibleAbandonedCarts(string $minCutoff, string $maxCutoff, int $limit = 50): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $cartCols = SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::shop()->moduleTable('cart'));
        if (!isset($cartCols['id'], $cartCols['session_token'], $cartCols['updated_at'])) {
            return [];
        }

        $joins = [];
        $emailParts = [];
        $nameParts = [];
        $localeParts = [];
        $this->appendIdentityJoins($cartCols, $joins, $emailParts, $nameParts, $localeParts);
        if ($emailParts === []) {
            return [];
        }

        $emailExpr = $this->formatCoalesceExpression($emailParts, 'NULL');
        $nameExpr = $this->formatCoalesceExpression($nameParts, "''");
        $localeExpr = $this->formatCoalesceExpression($localeParts, "'en'");
        $currExpr = isset($cartCols['currency']) ? 'c.`currency`' : "'EUR'";

        $where = [
            'c.`items_count` > 0',
            'c.`total_gross` > 0',
            'c.`recovery_sent_at` IS NULL',
            '(c.`is_recovered` IS NULL OR c.`is_recovered` = 0)',
            'c.`updated_at` BETWEEN :max_cut AND :min_cut',
            "{$emailExpr} IS NOT NULL",
        ];
        if (isset($cartCols['special_access'])) {
            $where[] = 'c.`special_access` = 1';
        }
        if (isset($cartCols['cart_status'])) {
            $where[] = "(c.`cart_status` IS NULL OR c.`cart_status` IN ('active', 'abandoned'))";
        }
        $ordCols = SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::shop()->moduleTable('orders'));
        $this->appendNoSubsequentOrderGuard($cartCols, $ordCols, $joins, $where);

        $sql = 'SELECT c.`id`, c.`session_token`, c.`user_id`, c.`total_gross`, c.`updated_at`, '
            . "{$currExpr} AS `currency`, {$emailExpr} AS `customer_email`, "
            . "{$nameExpr} AS `customer_name`, {$localeExpr} AS `locale` "
            . "FROM `{$shopPrefix}mod_cart_records` c " . implode(' ', $joins)
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY c.`updated_at` ASC LIMIT :lim';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':min_cut', $minCutoff);
        $stmt->bindValue(':max_cut', $maxCutoff);
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return ?array{id: int, session_token: string} */
    public function findCartTokenRowByRecoveryToken(string $cleanToken): ?array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::shop()->moduleTable('cart')) === []) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `session_token` FROM `{$shopPrefix}mod_cart_records` WHERE `recovery_token` = :tok LIMIT 1"
        );
        $stmt->execute([':tok' => $cleanToken]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row)
            ? ['id' => (int) $row['id'], 'session_token' => (string) $row['session_token']]
            : null;
    }

    public function markCartRecovered(int $cartId, string $nowStr): void
    {
        $shopPrefix = AppTier::shop()->prefix();
        $stmt = $this->pdo->prepare(
            "UPDATE `{$shopPrefix}mod_cart_records` SET `is_recovered` = 1, `updated_at` = :now WHERE `id` = :id"
        );
        $stmt->execute([':now' => $nowStr, ':id' => $cartId]);
    }

    public function stampCartRecoverySent(
        int $cartId,
        string $token,
        string $nowStr,
        ?string $couponCode = null
    ): void {
        $shopPrefix = AppTier::shop()->prefix();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::shop()->moduleTable('cart'));
        if ($couponCode !== null && $couponCode !== '' && isset($cols['coupon_code'])) {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$shopPrefix}mod_cart_records` "
                . 'SET `recovery_token` = :tok, `recovery_sent_at` = :now, `coupon_code` = :cpn WHERE `id` = :id'
            );
            $stmt->execute([':tok' => $token, ':now' => $nowStr, ':cpn' => $couponCode, ':id' => $cartId]);
            return;
        }

        $stmt = $this->pdo->prepare(
            "UPDATE `{$shopPrefix}mod_cart_records` SET `recovery_token` = :tok, `recovery_sent_at` = :now "
                . "WHERE `id` = :id"
        );
        $stmt->execute([':tok' => $token, ':now' => $nowStr, ':id' => $cartId]);
    }

    /**
     * @param array<string, mixed> $cartCols
     * @param list<string>         $joins
     * @param list<string>         $emailParts
     * @param list<string>         $nameParts
     * @param list<string>         $localeParts
     */
    private function appendIdentityJoins(
        array $cartCols,
        array &$joins,
        array &$emailParts,
        array &$nameParts,
        array &$localeParts
    ): void {
        $this->appendUserJoin($cartCols, $joins, $emailParts, $nameParts, $localeParts);
        $this->appendContactJoin($cartCols, $joins, $emailParts, $nameParts);
        if (isset($cartCols['customer_first_name'])) {
            $nameParts[] = 'c.`customer_first_name`';
        }
        $this->appendNewsletterJoin($cartCols, $joins, $emailParts, $nameParts, $localeParts);
    }

    /**
     * @param array<string, mixed> $cartCols
     * @param list<string>         $joins
     * @param list<string>         $emailParts
     * @param list<string>         $nameParts
     * @param list<string>         $localeParts
     */
    private function appendUserJoin(
        array $cartCols,
        array &$joins,
        array &$emailParts,
        array &$nameParts,
        array &$localeParts
    ): void {
        $shopPrefix = AppTier::shop()->prefix();
        $userCols = SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::shop()->moduleTable('users'));
        if (!isset($userCols['id'], $userCols['email'], $cartCols['user_id'])) {
            return;
        }
        $joins[] = "LEFT JOIN `{$shopPrefix}mod_users_records` u ON u.`id` = c.`user_id`";
        $emailParts[] = 'u.`email`';
        foreach (['first_name', 'username'] as $col) {
            if (isset($userCols[$col])) {
                $nameParts[] = "u.`{$col}`";
            }
        }
        if (isset($userCols['locale'])) {
            $localeParts[] = 'u.`locale`';
        }
    }

    /**
     * @param array<string, mixed> $cartCols
     * @param list<string>         $joins
     * @param list<string>         $emailParts
     * @param list<string>         $nameParts
     */
    private function appendContactJoin(
        array $cartCols,
        array &$joins,
        array &$emailParts,
        array &$nameParts
    ): void {
        $shopPrefix = AppTier::shop()->prefix();
        $contactCols = SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::shop()->moduleTable('contacts'));
        if (!isset($contactCols['id'], $contactCols['email'], $cartCols['contact_id'])) {
            return;
        }
        $joins[] = "LEFT JOIN `{$shopPrefix}mod_contacts_records` ct ON ct.`id` = c.`contact_id`";
        $emailParts[] = 'ct.`email`';
        if (isset($contactCols['first_name'])) {
            $nameParts[] = 'ct.`first_name`';
        }
    }

    /**
     * @param array<string, mixed> $cartCols
     * @param list<string>         $joins
     * @param list<string>         $emailParts
     * @param list<string>         $nameParts
     * @param list<string>         $localeParts
     */
    private function appendNewsletterJoin(
        array $cartCols,
        array &$joins,
        array &$emailParts,
        array &$nameParts,
        array &$localeParts
    ): void {
        $newsTable = AppTier::shop()->moduleTable('form_submissions');
        $newsCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $newsTable);
        $statusCol = $this->resolveNewsletterStatusColumn($newsCols);
        if (!isset($newsCols['email'], $newsCols[$statusCol], $cartCols['customer_email'])) {
            return;
        }
        $tf1 = isset($newsCols['form_type']) ? " AND ns1.`form_type` = 'newsletter'" : '';
        $tf2 = isset($newsCols['form_type']) ? "AND ns2.`form_type` = 'newsletter' " : '';
        $sa = isset($newsCols['special_access']) ? ' AND ns1.`special_access` = 1' : '';
        $fnExpr = isset($newsCols['first_name']) ? ', MAX(ns1.`first_name`) AS `first_name`' : '';
        $langExpr = isset($newsCols['language_code']) ? ', MAX(ns1.`language_code`) AS `language_code`' : '';
        $sa2 = isset($newsCols['special_access']) ? 'AND ns2.`special_access` = 1 ' : '';
        $unsubGuard = isset($newsCols['occurred_at'], $newsCols['campaign_public_name'])
            ? " AND NOT EXISTS (SELECT 1 FROM `{$newsTable}` ns2 "
                . 'WHERE LOWER(ns2.`email`) = LOWER(ns1.`email`) '
                . 'AND ns2.`campaign_public_name` = ns1.`campaign_public_name` '
                . "AND ns2.`{$statusCol}` = 'unsubscribed' {$tf2}{$sa2}"
                . 'AND (ns2.`occurred_at` > ns1.`occurred_at` '
                . 'OR (ns2.`occurred_at` = ns1.`occurred_at` AND ns2.`id` > ns1.`id`)))'
            : '';
        $joins[] = "LEFT JOIN (SELECT MIN(ns1.`email`) AS `email`{$fnExpr}{$langExpr} "
            . "FROM `{$newsTable}` ns1 "
            . "WHERE ns1.`{$statusCol}` = 'confirmed'{$tf1}{$sa}{$unsubGuard} "
            . 'GROUP BY LOWER(ns1.`email`)) ns ON LOWER(ns.`email`) = LOWER(c.`customer_email`)';
        $emailParts[] = 'ns.`email`';
        if (isset($newsCols['first_name'])) {
            $nameParts[] = 'ns.`first_name`';
        }
        if (isset($newsCols['language_code'])) {
            $localeParts[] = 'ns.`language_code`';
        }
    }

    /** @param array<string, mixed> $newsCols */
    private function resolveNewsletterStatusColumn(array $newsCols): string
    {
        if (isset($newsCols['submission_status'])) {
            return 'submission_status';
        }

        return isset($newsCols['newsletter_status']) ? 'newsletter_status' : 'status';
    }

    /** @param list<string> $parts */
    private function formatCoalesceExpression(array $parts, string $emptyDefault): string
    {
        if ($parts === []) {
            return $emptyDefault;
        }
        if (count($parts) === 1) {
            return $parts[0];
        }

        return sprintf('COALESCE(%s)', implode(', ', $parts));
    }

    /**
     * @param array<string, mixed> $cartCols
     * @param array<string, mixed> $ordCols
     * @param list<string>         $joins
     * @param list<string>         $where
     */
    private function appendNoSubsequentOrderGuard(
        array $cartCols,
        array $ordCols,
        array &$joins,
        array &$where
    ): void {
        $shopPrefix = AppTier::shop()->prefix();
        if (!isset($ordCols['id'])) {
            return;
        }
        $timeCond = isset($ordCols['created_at']) ? ' AND ord.`created_at` >= c.`updated_at`' : '';
        $matchConds = [];
        foreach (['user_id', 'contact_id'] as $fk) {
            if (isset($ordCols[$fk], $cartCols[$fk])) {
                $matchConds[] = "(c.`{$fk}` IS NOT NULL AND ord.`{$fk}` = c.`{$fk}`{$timeCond})";
            }
        }
        if ($matchConds !== []) {
            $joins[] = "LEFT JOIN `{$shopPrefix}mod_orders_records` ord ON (" . implode(' OR ', $matchConds) . ')';
            $where[] = 'ord.`id` IS NULL';
        }
    }
}
