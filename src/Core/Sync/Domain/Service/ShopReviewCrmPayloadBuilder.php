<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain payload builder transforming Storefront product reviews and CRM Marketing `#104 reviews`
 * records bidirectionally while enforcing canonical status (`pending|approved|rejected|hidden`) invariants.
 *
 * @package App\Core\Sync\Domain\Service
 */
final readonly class ShopReviewCrmPayloadBuilder
{
    public const string STATUS_APPROVED = 'approved';
    public const string STATUS_PENDING = 'pending';
    private const array ALLOWED_STATUSES = ['pending', 'approved', 'rejected', 'hidden'];

    /**
     * @param array<string, mixed>      $shopReview
     * @param array<string, mixed>|null $existingCrm
     * @param array{
     *     company_id: ?int,
     *     contact_id: ?int,
     *     product_id: ?int,
     *     service_id: ?int,
     *     order_id: ?int,
     *     email: string
     * } $crmRefs
     * @return array<string, mixed>
     */
    public function buildCrmReviewPayload(
        array $shopReview,
        int $shopReviewId,
        ?array $existingCrm,
        array $crmRefs,
        int $ownerId,
    ): array {
        $rawTitle = trim((string) ($shopReview['title'] ?? ($shopReview['headline'] ?? '')));
        $numFallback = 'REV-' . str_pad((string) $shopReviewId, 5, '0', STR_PAD_LEFT);
        $number = (string) ($existingCrm['review_number'] ?? $numFallback);
        $title = mb_substr($rawTitle !== '' ? $rawTitle : ('Review ' . $number), 0, 255);
        $shopStatus = $this->normalizeStatus((string) ($shopReview['status'] ?? self::STATUS_PENDING));
        $crmStatus = $existingCrm !== null
            ? $this->normalizeStatus((string) ($existingCrm['review_status'] ?? $shopStatus))
            : $shopStatus;
        $verified = ((int) ($shopReview['verified_purchase'] ?? ($shopReview['is_verified_buyer'] ?? 0))) === 1 ? 1 : 0;
        $author = mb_substr(trim((string) ($shopReview['author_name'] ?? 'Customer')) ?: 'Customer', 0, 128);
        $email = $crmRefs['email'] !== '' ? $crmRefs['email'] : ($existingCrm['author_email'] ?? null);

        return [
            'review_number'        => $number,
            'title'                => $title,
            'review_status'        => $crmStatus,
            'review_source'        => (string) ($existingCrm['review_source'] ?? 'shop_pdp'),
            'rating'               => max(1, min(5, (int) ($shopReview['rating'] ?? 5))),
            'author_name'          => $author,
            'author_email'         => $email,
            'content'              => (string) ($shopReview['content'] ?? ''),
            'pros'                 => $shopReview['pros'] ?? ($existingCrm['pros'] ?? null),
            'cons'                 => $shopReview['cons'] ?? ($existingCrm['cons'] ?? null),
            'seller_reply'         => $existingCrm['seller_reply'] ?? ($shopReview['seller_reply'] ?? null),
            'seller_reply_at'      => $existingCrm['seller_reply_at'] ?? ($shopReview['seller_reply_at'] ?? null),
            'is_verified_purchase' => $verified,
            'contact_id'           => $crmRefs['contact_id'] ?? ($existingCrm['contact_id'] ?? null),
            'company_id'           => $crmRefs['company_id'] ?? ($existingCrm['company_id'] ?? null),
            'product_id'           => $crmRefs['product_id'] ?? ($existingCrm['product_id'] ?? null),
            'service_id'           => $crmRefs['service_id'] ?? ($existingCrm['service_id'] ?? null),
            'order_id'             => $crmRefs['order_id'] ?? ($existingCrm['order_id'] ?? null),
            'shop_review_id'       => $shopReviewId,
            'is_shared'            => 1,
            'special_access'       => (int) ($shopReview['special_access'] ?? 1),
            'status'               => 'active',
            'owner'                => (int) ($existingCrm['owner'] ?? $ownerId),
            'owner_type'           => 'user',
            'created_by'           => (int) ($existingCrm['created_by'] ?? $ownerId),
        ];
    }

    /**
     * @param array<string, mixed>|null $crmReview
     * @return array<string, mixed>
     */
    public function buildShopPatchFromCrm(int $crmReviewId, ?array $crmReview, string $operation): array
    {
        if ($operation === 'delete' || ($crmReview !== null && (int) ($crmReview['special_access'] ?? 1) === 3)) {
            return [
                'crm_review_id'  => $crmReviewId,
                'special_access' => 3,
                'status'         => 'hidden',
                'is_approved'    => 0,
            ];
        }

        $status = $this->normalizeStatus((string) ($crmReview['review_status'] ?? self::STATUS_PENDING));
        $isApproved = $status === self::STATUS_APPROVED && (int) ($crmReview['special_access'] ?? 1) === 1 ? 1 : 0;
        $reply = isset($crmReview['seller_reply']) ? trim((string) $crmReview['seller_reply']) : '';
        $replyAt = $reply !== ''
            ? (string) ($crmReview['seller_reply_at'] ?? gmdate('Y-m-d H:i:s'))
            : null;
        $title = trim((string) ($crmReview['title'] ?? ''));
        $author = mb_substr(trim((string) ($crmReview['author_name'] ?? 'Customer')) ?: 'Customer', 0, 128);

        return [
            'crm_review_id'   => $crmReviewId,
            'status'          => $status,
            'is_approved'     => $isApproved,
            'rating'          => max(1, min(5, (int) ($crmReview['rating'] ?? 5))),
            'author_name'     => $author,
            'title'           => $title !== '' ? mb_substr($title, 0, 255) : null,
            'headline'        => $title !== '' ? mb_substr($title, 0, 255) : null,
            'content'         => (string) ($crmReview['content'] ?? ''),
            'pros'            => $crmReview['pros'] ?? null,
            'cons'            => $crmReview['cons'] ?? null,
            'seller_reply'    => $reply !== '' ? $reply : null,
            'seller_reply_at' => $replyAt,
            'special_access'  => (int) ($crmReview['special_access'] ?? 1),
        ];
    }

    public function normalizeStatus(string $rawStatus): string
    {
        $clean = strtolower(trim($rawStatus));

        return in_array($clean, self::ALLOWED_STATUSES, true) ? $clean : self::STATUS_PENDING;
    }
}
