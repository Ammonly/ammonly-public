<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Picklist Reference (1:M) UiType Transformer.
 *
 * Handles UiType: relation_1m_picklist (and aliases: 1M_picklist, picklist_reference).
 * Read: displays the pre-resolved dictionary picklist label from the LEFT JOIN alias.
 * Write: casts to integer ID for FK storage.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class PicklistReferenceTransformer extends AbstractIntegerReferenceTransformer
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, ['relation_1m_picklist', '1M_picklist', 'picklist_reference'], true);
    }
}
