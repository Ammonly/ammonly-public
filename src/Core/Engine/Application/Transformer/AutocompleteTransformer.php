<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Autocomplete Entity Search UiType Transformer.
 *
 * Handles UiType: autocomplete.
 * Functionally identical to EntityReferenceTransformer for read/write,
 * but signals the UI to render a live-search autocomplete input instead
 * of a static dropdown. The resolved label from the LEFT JOIN is displayed.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class AutocompleteTransformer extends AbstractIntegerReferenceTransformer
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'autocomplete';
    }
}
