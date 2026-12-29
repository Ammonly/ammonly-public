<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * CMS Tier Local Outbox Writer & Debounce Service (`{prefix}core_sync_outbox`).
 *
 * Buffers high-frequency cart mutations (`sync.cart_debounce_seconds`) while queuing
 * customer inquiries, form/newsletter opt-ins, appointments, tickets, and placed orders
 * immediately (`0s`) in `t3_core_sync_outbox` for downward Panel Control Plane ingestion
 * (`OneWayPanelSyncHubService`). Never initiates upward HTTP calls to Panel.
 */
final readonly class CmsSyncOutboxService
{
    public const int DEFAULT_CART_DEBOUNCE_SECONDS = 45;

    private ?SqlCoreSyncOutboxRepository $outbox;

    public function __construct(
        ?SqlCoreSyncOutboxRepository $repository = null,
        private ?PDO $pdo = null,
    ) {
        $this->outbox = $repository
            ?? ($pdo instanceof PDO ? new SqlCoreSyncOutboxRepository($pdo, self::resolveCmsTier()) : null);
    }

    public function enqueueCartSync(
        int $cartId,
        ?string $payloadHash = null,
        ?int $debounceSeconds = null,
    ): void {
        if ($cartId <= 0 || $this->outbox === null || !$this->outbox->hasOutboxTable()) {
            return;
        }
        $tier = self::resolveCmsTier();
        $effectiveDebounce = $debounceSeconds ?? RuntimeSettingResolver::getInt(
            'sync.cart_debounce_seconds',
            $this->pdo,
            $tier->prefix(),
            self::DEFAULT_CART_DEBOUNCE_SECONDS
        );
        $payload = $payloadHash !== null ? ['payload_hash' => $payloadHash] : [];
        $this->outbox->enqueue('cms_carts', $cartId, 'update', $payload, null, max(0, $effectiveDebounce));
    }

    public function enqueueImmediateSync(
        string $entityType,
        int $entityId,
        string $operation = 'create',
        ?string $payloadHash = null,
    ): void {
        $canonical = self::normalizeCanonicalModuleName($entityType);
        if ($entityId <= 0 || $canonical === '' || $this->outbox === null || !$this->outbox->hasOutboxTable()) {
            return;
        }
        $cleanOp = trim($operation) !== '' ? trim($operation) : 'update';
        $payload = $payloadHash !== null ? ['payload_hash' => $payloadHash] : [];
        $this->outbox->enqueue($canonical, $entityId, $cleanOp, $payload);
    }

    /**
     * Enqueues a hub outbox event carrying an explicit JSON payload (e.g. `ephemeral_hydration_request`,
     * `newsletter_unsubscribe_request`, `ephemeral_form_submissions`, `quote_sign_submission`).
     *
     * @param array<string, mixed> $payload
     */
    public function enqueueHubPayloadEvent(
        string $moduleName,
        int $recordId,
        string $operation,
        array $payload,
        ?AppTier $tier = null,
    ): ?string {
        $cleanModule = self::normalizeCanonicalModuleName($moduleName);
        if ($cleanModule === '') {
            return null;
        }
        $repo = ($tier !== null && $this->pdo instanceof PDO)
            ? new SqlCoreSyncOutboxRepository($this->pdo, $tier)
            : $this->outbox;
        if ($repo === null || !$repo->hasOutboxTable()) {
            return null;
        }

        return $repo->enqueue($cleanModule, max(0, $recordId), $operation, $payload);
    }

    public static function normalizeCanonicalModuleName(string $entityType): string
    {
        $clean = strtolower(trim($entityType));

        return match ($clean) {
            'cms_order', 'shop_order', 'shop_orders'             => 'cms_orders',
            'cms_inquiry', 'shop_inquiry', 'shop_inquiries'      => 'cms_inquiries',
            'cms_form', 'shop_form', 'shop_forms'                => 'cms_forms',
            'cms_quote', 'shop_quote', 'shop_quotes'             => 'cms_quotes',
            'cms_ticket', 'shop_ticket', 'shop_tickets'          => 'cms_tickets',
            'cms_complaint', 'shop_complaint', 'shop_complaints' => 'cms_complaints',
            'cms_return', 'shop_return', 'shop_returns'          => 'cms_returns',
            'cms_cart', 'shop_cart', 'shop_carts'                => 'cms_carts',
            'cms_review', 'shop_review', 'shop_reviews'          => 'cms_reviews',
            'shop_newsletter', 'shop_newsletter_subscriptions'   => 'cms_newsletter',
            default                                              => $clean,
        };
    }

    private static function resolveCmsTier(): AppTier
    {
        return AppTier::cms();
    }
}
