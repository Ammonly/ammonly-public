<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Reviews\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for public storefront product review form submissions (`POST /shop/p/{slug}/review`).
 *
 * Hydrated and validated exclusively via `RequestValidationService` (`yiisoft/hydrator-validator`).
 *
 * @package App\Modules\Cms\Ecommerce\Reviews\Application\DTO
 */
final readonly class CmsReviewFormRequestDto
{
    private const string MSG_MIN_CONTENT = 'Review content must be at least 5 characters long.';

    public function __construct(
        #[Number(
            min: 1,
            max: 5,
            lessThanMinMessage: 'Product rating must be between 1 and 5 stars.',
            greaterThanMaxMessage: 'Product rating must be between 1 and 5 stars.'
        )]
        public int $rating = 5,
        #[Required(message: self::MSG_MIN_CONTENT)]
        #[Length(
            min: 5,
            max: 5000,
            lessThanMinMessage: self::MSG_MIN_CONTENT,
            greaterThanMaxMessage: 'Review content is too long.'
        )]
        #[Callback(method: 'validateNonBlankContent')]
        public string $content = '',
        #[Length(max: 255, skipOnEmpty: true, greaterThanMaxMessage: 'Review title is too long.')]
        public ?string $title = null,
        #[Length(max: 128, skipOnEmpty: true, greaterThanMaxMessage: 'Author name is too long.')]
        public ?string $authorName = null,
        #[Length(max: 255, skipOnEmpty: true, greaterThanMaxMessage: 'Pros summary is too long.')]
        public ?string $pros = null,
        #[Length(max: 255, skipOnEmpty: true, greaterThanMaxMessage: 'Cons summary is too long.')]
        public ?string $cons = null,
    ) {
    }

    public function validateNonBlankContent(mixed $value): Result
    {
        $result = new Result();
        if (!is_string($value) || mb_strlen(trim($value)) < 5) {
            $result->addError(self::MSG_MIN_CONTENT);
        }

        return $result;
    }

    /**
     * Converts validated request input into the domain review submission DTO for a verified customer.
     */
    public function toSubmitDto(int $productId, int $customerId): CmsSubmitReviewDto
    {
        return new CmsSubmitReviewDto(
            productId: $productId,
            customerId: $customerId,
            rating: $this->rating,
            content: trim($this->content),
            title: self::normalizeOptional($this->title),
            authorName: self::normalizeOptional($this->authorName),
            pros: self::normalizeOptional($this->pros),
            cons: self::normalizeOptional($this->cons),
        );
    }

    private static function normalizeOptional(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
