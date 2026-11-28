<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * User Reference (Rel2User) UiType Transformer.
 *
 * Handles UiType: user_reference (rel2user).
 * Read: displays pre-resolved user username label or falls back to FK integer.
 * Write: casts valid user ID inputs to integer or null.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class UserReferenceTransformer extends AbstractIntegerReferenceTransformer
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'user_reference' || $uitypeName === 'rel2user';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        $valStr = (string) $inputValue;
        if (str_starts_with($valStr, 'struct_')) {
            return (int) substr($valStr, 7);
        }

        return is_numeric($inputValue) ? (int) $inputValue : null;
    }
}
