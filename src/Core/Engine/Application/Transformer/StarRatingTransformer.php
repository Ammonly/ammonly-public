<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Star Rating UiType Transformer.
 *
 * Handles UiType: star_rating (ratings 1 to 5).
 * Read: casts to integer value between 0 and 5.
 * Write: casts to integer value between 0 and 5, or null if unset.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class StarRatingTransformer implements UiTypeTransformerInterface
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'star_rating' || $uitypeName === 'rating';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        $rating = (int) $rawValue;
        return (string) max(0, min(5, $rating));
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        $rating = (int) $inputValue;
        return max(0, min(5, $rating));
    }
}
