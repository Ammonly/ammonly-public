<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Reviews\Infrastructure\Cron;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderServiceInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTransactionalMailerService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsLayoutRepository;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use App\Shared\Utils\JsonArrayHelper;
use DateTimeImmutable;
use PDO;

/**
 * Scheduled CRON task (`shop_post_delivery_review_invite`) dispatching verified-buyer review invitations
 * via `CmsTransactionalMailerService` (`CMS_REVIEW_INVITATION`) using `#8` window settings and
 * stamping `s_mod_orders_records.review_invited_at` idempotently.
 */
final readonly class CmsPostDeliveryReviewInviteCronJob implements CronTaskInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private ?PDO $pdo = null,
        private ?SystemMailSenderServiceInterface $mailSender = null,
        private string $storeBaseUrl = '',
        private ?CmsTransactionalMailerService $transactionalMailer = null,
    ) {
    }

    public function run(): string
    {
        $shopPrefix = CmsTierContext::prefix();
        $shopOrdersTable = CmsTierContext::tier()->moduleTable('orders');
        $pdo = $this->resolveShopConnection();
        $ordCols = $pdo instanceof PDO ? SqlTableSchemaHelper::getTableColumns($pdo, $shopOrdersTable) : [];
        if (!$pdo instanceof PDO || $ordCols === [] || !isset($ordCols['review_invited_at'])) {
            return 'ShopPostDeliveryReviewInvite: skipped (no Shop database schema).';
        }

        $wf = \App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsWorkflowConfigReader::resolve(
            $pdo,
            403,
            'CMS_REVIEW_INVITATION'
        );
        if (!$wf['enabled']) {
            return 'ShopPostDeliveryReviewInvite: skipped (workflow #403 inactive).';
        }

        $config = new CmsConfigService(new SqlCmsLayoutRepository($pdo));
        $minDays = $wf['delay_days'] ?? $config->reviewInviteMinDays();
        $maxDays = max($minDays, $config->reviewInviteMaxDays());
        $batchLimit = $config->reviewInviteBatchLimit();
        $dateCol = isset($ordCols['delivered_at']) ? 'COALESCE(`delivered_at`, `updated_at`)' : '`updated_at`';
        $cutoffMin = (new DateTimeImmutable(sprintf('-%d days', $maxDays)))->format(self::DATETIME_FORMAT);
        $cutoffMax = (new DateTimeImmutable(sprintf('-%d days', $minDays)))->format(self::DATETIME_FORMAT);

        $stmt = $pdo->prepare(
            "SELECT `id`, `order_number`, `shipping_address` FROM `{$shopPrefix}mod_orders_records` "
            . "WHERE `status` = 'delivered' AND `review_invited_at` IS NULL "
            . "AND {$dateCol} BETWEEN :cmin AND :cmax AND `special_access` = 1 "
            . 'ORDER BY `id` ASC LIMIT :lim'
        );
        $stmt->bindValue(':cmin', $cutoffMin);
        $stmt->bindValue(':cmax', $cutoffMax);
        $stmt->bindValue(':lim', max(1, $batchLimit), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $sender = $this->mailSender ?? new SystemMailSenderService($pdo, tablePrefix: CmsTierContext::prefix());
        $mailer = $this->transactionalMailer ?? new CmsTransactionalMailerService($pdo, $sender, null, $config);
        $claimStmt = $pdo->prepare(
            "UPDATE `{$shopPrefix}mod_orders_records` SET `review_invited_at` = :inv "
            . 'WHERE `id` = :id AND `review_invited_at` IS NULL'
        );
        $releaseStmt = $pdo->prepare(
            "UPDATE `{$shopPrefix}mod_orders_records` SET `review_invited_at` = NULL WHERE `id` = :id"
        );
        $baseUrl = $this->resolveCanonicalBaseUrl();
        $sent = 0;

        foreach ($rows as $row) {
            $orderId = (int) $row['id'];
            $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
            $addr = JsonArrayHelper::decode((string) ($row['shipping_address'] ?? '{}'));
            $email = trim((string) ($addr['email'] ?? ''));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $claimStmt->execute([':inv' => '1970-01-01 00:00:01', ':id' => $orderId]);
                continue;
            }
            $claimStmt->execute([':inv' => $now, ':id' => $orderId]);
            if ($claimStmt->rowCount() !== 1) {
                continue;
            }

            $name = trim((string) ($addr['first_name'] ?? ($addr['name'] ?? '')));
            $locale = trim((string) ($addr['locale'] ?? ($addr['language_code'] ?? $config->defaultLocale())));
            $orderNo = (string) $row['order_number'];
            $reviewUrl = $baseUrl . '/cms/account/orders';

            $dispatched = $mailer->sendTemplate(
                $wf['template_code'],
                $email,
                $name,
                ['order_number' => $orderNo, 'review_url' => $reviewUrl],
                $locale
            );
            if ($dispatched) {
                $sent++;
            } else {
                $releaseStmt->execute([':id' => $orderId]);
            }
        }

        return sprintf('ShopPostDeliveryReviewInvite: dispatched %d invitation(s).', $sent);
    }

    private function resolveCanonicalBaseUrl(): string
    {
        $configured = rtrim(trim($this->storeBaseUrl), '/');
        if ($configured !== '') {
            return $configured;
        }
        $allowed = (new TrustedDomainService())->getAllowedDomains();
        $host = isset($allowed[0]) && trim($allowed[0]) !== '' ? strtolower(trim($allowed[0])) : 'localhost';

        return 'https://' . $host;
    }

    private function resolveShopConnection(): ?PDO
    {
        $basePdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if (!$basePdo instanceof PDO) {
            return null;
        }
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        $hosted = \App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
            CmsTierContext::tier(),
            $basePdo,
            'mod_orders_records'
        );

        return $hosted ? $basePdo : null;
    }
}
