<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopComplaintTicketSyncService;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Cart\Application\Service\ShopEwalletService;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Checkout\Application\Service\ShopInputSanitizer;
use App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopAftersalesExtendedRepository;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use App\Modules\Shop\Shared\Application\Service\ShopMagicByteUploadValidator;
use App\Shared\Utils\JsonArrayHelper;
use InvalidArgumentException;
use PDO;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Customer Portal 2.0 Aftersales Threading (`#50/#2050 Tickets` + `#85/#2085 Comments` via `s_*` mirror),
 * Shopping Lists, and configurable eWallet Return Bonus Service.
 */
final readonly class ShopPortalAftersalesThreadService
{
    private SqlShopAftersalesExtendedRepository $repository;
    private ShopComplaintTicketSyncService $ticketSyncService;
    private ShopEwalletService $ewallet;
    private StorefrontConfigService $configService;

    public function __construct(
        PDO $pdo,
        private ?ShopMagicByteUploadValidator $uploadValidator = null,
        ?ShopEwalletService $ewalletService = null,
        ?SqlShopAftersalesExtendedRepository $repository = null,
        ?ShopComplaintTicketSyncService $ticketSyncService = null,
        private ?ShopSyncOutboxService $outboxService = null,
        ?StorefrontConfigService $configService = null
    ) {
        $this->repository = $repository ?? new SqlShopAftersalesExtendedRepository($pdo);
        $this->ticketSyncService = $ticketSyncService
            ?? new ShopComplaintTicketSyncService($pdo, null, null, $outboxService);
        $this->ewallet = $ewalletService ?? new ShopEwalletService($pdo);
        $this->configService = $configService ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo));
    }

    /**
     * Loads an authenticated customer's RMA complaint along with synced `#50/#2050 Ticket` status and `#85 Comments`.
     *
     * @return ?array{complaint: array<string, mixed>, comments: list<array<string, mixed>>}
     */
    public function getComplaintWithThread(int $complaintId, int $customerId): ?array
    {
        if ($complaintId <= 0 || $customerId <= 0) {
            return null;
        }
        $row = $this->repository->findCustomerComplaintWithOrder($complaintId, $customerId);
        if ($row === null) {
            return null;
        }
        $enriched = $this->ticketSyncService->enrichComplaintRowFromTickets($row);
        $comments = $this->repository->fetchComplaintComments($complaintId);

        return ['complaint' => $enriched, 'comments' => $comments];
    }

    /**
     * Pre-validates an uploaded RMA complaint attachment (size, magic bytes, image dimensions) before DB writes.
     */
    public function assertValidComplaintAttachment(?UploadedFileInterface $photo): void
    {
        if ($photo === null || $photo->getError() === UPLOAD_ERR_NO_FILE) {
            return;
        }
        if ($photo->getError() !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Uploaded file transfer failed.');
        }
        $this->uploadValidator?->validateOnly($photo, ['image', 'pdf']);
    }

    /**
     * Posts a customer RMA message (+ optional magic-byte validated defect photo) to `s_mod_complaint_comments_records`
     * and enqueues immediate sync to `#85/#2085 Comments`.
     */
    public function postComplaintReply(
        int $complaintId,
        int $customerId,
        string $message,
        ?UploadedFileInterface $photo = null
    ): int {
        $thread = $this->getComplaintWithThread($complaintId, $customerId);
        if ($thread === null) {
            throw new InvalidArgumentException('Complaint not found.');
        }
        $cleanMsg = ShopInputSanitizer::sanitizeText($message, 2000);
        if ($cleanMsg === '') {
            throw new InvalidArgumentException('Message cannot be empty.');
        }

        $comp = $thread['complaint'];
        $attachmentsJson = null;
        if ($photo !== null && $photo->getError() === UPLOAD_ERR_OK && $this->uploadValidator !== null) {
            $stored = $this->uploadValidator->validateAndStore($photo, ['image', 'pdf'], 'shop_rma');
            $existing = JsonArrayHelper::decode((string) ($comp['attachments_json'] ?? '[]'));
            $existing[] = $stored;
            $this->repository->updateComplaintAttachments(
                $complaintId,
                (string) json_encode($existing, JSON_UNESCAPED_UNICODE)
            );
            $attachmentsJson = (string) json_encode([$stored], JSON_UNESCAPED_UNICODE);
            $cleanMsg .= ' [Attachment: ' . $stored['filename'] . ']';
        }

        $author = trim((string) ($comp['contact_person'] ?? 'Customer')) ?: 'Customer';
        $commentId = $this->repository->insertComplaintComment($complaintId, $cleanMsg, $author, $attachmentsJson);
        if ($commentId > 0) {
            $this->outboxService?->enqueueImmediateSync('shop_complaint_comment', $commentId, 'create');
        }

        return $commentId;
    }

    public function saveCartAsShoppingList(int $customerId, string $listName, Cart $cart): int
    {
        if ($customerId <= 0 || $cart->isEmpty()) {
            throw new InvalidArgumentException('Cannot save an empty cart as a shopping list.');
        }
        $cleanName = ShopInputSanitizer::sanitizeText($listName, 120) ?: ('List ' . date('Y-m-d'));
        $items = [];
        foreach ($cart->items as $it) {
            $items[] = [
                'item_type'  => $it->itemType,
                'product_id' => $it->productId,
                'variant_id' => $it->variantId,
                'service_id' => $it->serviceId,
                'item_name'  => $it->itemName,
                'sku'        => $it->sku,
                'quantity'   => $it->quantity,
            ];
        }

        return $this->repository->insertShoppingListWithItems($customerId, $cleanName, $items);
    }

    /** @return list<array<string, mixed>> */
    public function listShoppingLists(int $customerId): array
    {
        return $this->repository->fetchShoppingLists($customerId);
    }

    public function loadShoppingListIntoCart(
        int $listId,
        int $customerId,
        string $sessionToken,
        ShopCartService $cartService
    ): Cart {
        $rows = $this->repository->fetchOwnedShoppingListItems($listId, $customerId);
        if ($rows === null) {
            throw new InvalidArgumentException('Shopping list not found.');
        }
        foreach ($rows as $row) {
            $type = (string) ($row['item_type'] ?? 'product');
            $targetId = $type === 'service' ? (int) ($row['service_id'] ?? 0) : (int) ($row['product_id'] ?? 0);
            $varId = isset($row['variant_id']) ? (int) $row['variant_id'] : null;
            if ($targetId > 0) {
                try {
                    $cartService->addItem($sessionToken, $customerId, $type, $targetId, $varId, (int) $row['quantity']);
                } catch (\RuntimeException | InvalidArgumentException $e) {
                    error_log('[ShopPortalAftersalesThreadService] List item unavailable: ' . $e->getMessage());
                }
            }
        }

        return $cartService->getOrCreateCart($sessionToken, $customerId);
    }

    /**
     * Stages the customer's requested eWallet payout method upon form submission (`status = 'submitted'`)
     * without crediting any spendable or escrow wallet balance prior to warehouse approval.
     */
    public function stageEwalletReturnBonusRequest(int $returnId, int $customerId): void
    {
        if ($returnId > 0 && $customerId > 0) {
            $this->repository->stageReturnPayoutMethod($returnId, $customerId, 'ewallet_bonus');
        }
    }

    /**
     * Settles an approved (`status = 'received'`) consumer return onto customer eWallet with configured bonus rate.
     * Rejects unapproved (`status = 'submitted'`) or already-settled returns.
     */
    public function applyEwalletReturnBonus(int $returnId, int $customerId, float $baseRefundGross): float
    {
        if ($returnId <= 0 || $customerId <= 0 || $baseRefundGross <= 0.0) {
            return 0.0;
        }
        $bonusRate = $this->configService->returnEwalletBonusRate();
        $bonusGross = round($baseRefundGross * (1.0 + $bonusRate), 2);
        if (!$this->repository->settleApprovedReturnAsEwalletBonus($returnId, $customerId, $bonusGross)) {
            return 0.0;
        }
        if ($this->repository->isEwalletTableAvailable()) {
            $this->ewallet->creditReward($customerId, $bonusGross, 0, 'return_bonus', null, 0);
        }

        return $bonusGross;
    }
}
