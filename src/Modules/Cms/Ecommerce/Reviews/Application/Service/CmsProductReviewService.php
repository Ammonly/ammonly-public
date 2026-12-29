<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Reviews\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Modules\Cms\Ecommerce\Reviews\Application\DTO\CmsSubmitReviewDto;
use App\Modules\Cms\Ecommerce\Reviews\Infrastructure\Repository\SqlCmsReviewRepository;
use InvalidArgumentException;
use PDO;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Service managing customer product ratings and reviews with Verified Buyer enforcement.
 *
 * @package App\Modules\Cms\Ecommerce\Reviews\Application\Service
 */
final readonly class CmsProductReviewService
{
    private const int MAX_CONTENT_LENGTH = 4000;

    private SqlCmsReviewRepository $repository;

    public function __construct(
        PDO|SqlCmsReviewRepository $pdoOrRepository,
        private ?TranslatorInterface $translator = null,
        private ?CmsSyncOutboxService $outboxService = null
    ) {
        $this->repository = $pdoOrRepository instanceof SqlCmsReviewRepository
            ? $pdoOrRepository
            : new SqlCmsReviewRepository($pdoOrRepository);
    }

    /**
     * Checks if authenticated customer is eligible to submit a review for the target product.
     *
     * @return array{can_review: bool, reason: ?string, order_id: ?int}
     */
    public function canCustomerReview(int $productId, int $customerId): array
    {
        if ($this->repository->hasCustomerReviewed($productId, $customerId)) {
            return [
                'can_review' => false,
                'reason'     => 'You have already submitted a review for this product.',
                'order_id'   => null,
            ];
        }

        $orderId = $this->repository->findVerifiedOrderIdForReview($productId, $customerId);
        if ($orderId === null) {
            return [
                'can_review' => false,
                'reason'     => 'Reviews can only be submitted by verified customers who purchased this product.',
                'order_id'   => null,
            ];
        }

        return [
            'can_review' => true,
            'reason'     => null,
            'order_id'   => $orderId,
        ];
    }

    /**
     * Submits a verified buyer product review atomically.
     *
     * @return array{id: int, status: string}
     * @throws InvalidArgumentException
     */
    public function submitReview(CmsSubmitReviewDto $dto): array
    {
        $this->validateReviewInput($dto);
        $eligibility = $this->assertCustomerEligibility($dto->productId, $dto->customerId);
        $resolvedAuthor = $this->resolveAuthorName($dto->customerId);
        $autoApprove = RuntimeSettingResolver::getBool(
            'cms.reviews_auto_approve',
            $this->repository->getPdo(),
            $this->repository->getTablePrefix(),
            false
        );
        $initialStatus = $autoApprove ? 'approved' : 'pending';
        $id = $this->repository->insertReviewTransactionally(
            $dto,
            (int) $eligibility['order_id'],
            $resolvedAuthor,
            $initialStatus
        );
        $this->outboxService?->enqueueImmediateSync('cms_review', $id, 'create');

        return [
            'id'     => $id,
            'status' => $initialStatus,
        ];
    }

    /**
     * Resolves approved customer reviews with summary metrics and star distribution.
     *
     * @return array{
     *     reviews: list<array<string, mixed>>,
     *     count: int,
     *     average_rating: float,
     *     rating_distribution: array<int, int>
     * }
     */
    public function getProductReviews(int $productId, int $limit = 20, int $offset = 0): array
    {
        $distribution = $this->repository->fetchRatingDistribution($productId);
        $totalCount = 0;
        $weightedSum = 0;
        foreach ($distribution as $rating => $cnt) {
            $totalCount += $cnt;
            $weightedSum += $rating * $cnt;
        }
        $avgScore = $totalCount > 0 ? round($weightedSum / $totalCount, 1) : 0.0;

        $reviews = $totalCount > 0
            ? $this->repository->fetchApprovedReviews($productId, $limit, $offset)
            : [];

        return [
            'reviews'             => $reviews,
            'count'               => $totalCount,
            'average_rating'      => $avgScore,
            'rating_distribution' => $distribution,
        ];
    }

    private function validateReviewInput(CmsSubmitReviewDto $dto): void
    {
        if ($dto->rating < 1 || $dto->rating > 5) {
            throw new InvalidArgumentException('Product rating must be between 1 and 5 stars.');
        }

        $cleanContent = trim($dto->content);
        $len = mb_strlen($cleanContent);
        if ($cleanContent === '' || $len < 5) {
            throw new InvalidArgumentException('Review content must be at least 5 characters long.');
        }
        if ($len > self::MAX_CONTENT_LENGTH) {
            throw new InvalidArgumentException('Review content must not exceed 4000 characters.');
        }
    }

    /**
     * @return array{can_review: bool, reason: ?string, order_id: ?int}
     */
    private function assertCustomerEligibility(int $productId, int $customerId): array
    {
        $eligibility = $this->canCustomerReview($productId, $customerId);
        if (!$eligibility['can_review'] || $eligibility['order_id'] === null) {
            throw new InvalidArgumentException(
                $eligibility['reason'] ?? 'Insufficient permissions to submit a review.'
            );
        }

        return $eligibility;
    }

    private function resolveAuthorName(int $customerId): string
    {
        $format = strtolower(trim(RuntimeSettingResolver::getString(
            'cms.reviews_author_format',
            $this->repository->getPdo(),
            $this->repository->getTablePrefix(),
            'first_name_initial'
        )));
        $custRow = $this->repository->findCustomerProfile($customerId);
        $first = trim((string) ($custRow['first_name'] ?? ''));
        $last = trim((string) ($custRow['last_name'] ?? ''));
        if ($first !== '') {
            $firstInit = mb_strtoupper(mb_substr($first, 0, 1)) . '.';
            $lastInit = $last !== '' ? mb_strtoupper(mb_substr($last, 0, 1)) . '.' : '';
            $formatted = match ($format) {
                'first_name' => $first,
                'initials'   => trim($firstInit . ' ' . $lastInit),
                default      => $first . ($lastInit !== '' ? ' ' . $lastInit : ''),
            };
            return mb_substr($formatted, 0, 128);
        }

        $fallback = 'Verified Customer';
        if ($this->translator !== null) {
            $translated = trim($this->translator->translate('review_verified_customer_author', [], 'cms'));
            if ($translated !== '' && $translated !== 'review_verified_customer_author') {
                $fallback = $translated;
            }
        }

        return $fallback;
    }
}
