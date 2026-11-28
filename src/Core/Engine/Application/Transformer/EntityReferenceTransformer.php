<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Entity Reference (FK) UiType Transformer.
 *
 * Handles UiType: entity_reference.
 * Read: displays the pre-resolved label from the LEFT JOIN alias
 *       (e.g., rel_{field_key}.{relation_label} AS {field_key}_label).
 *       Falls back to the raw FK integer value if no label is available.
 * Write: casts to int for FK storage.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class EntityReferenceTransformer extends AbstractIntegerReferenceTransformer
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'entity_reference';
    }
}
