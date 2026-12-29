<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Reviews\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data transfer object encapsulating verified customer product review input.
 *
 * @package App\Modules\Cms\Ecommerce\Reviews\Application\DTO
 */
final readonly class CmsSubmitReviewDto
{
    public function __construct(
        public int $productId,
        public int $customerId,
        public int $rating,
        public string $content,
        public ?string $title = null,
        public ?string $authorName = null,
        public ?string $pros = null,
        public ?string $cons = null
    ) {
    }
}
