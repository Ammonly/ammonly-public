<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Direct 1:M Entity Reference UiType Transformer.
 *
 * Handles UiType: relation_1m (ID: 7007).
 * Maps directly to a single target module by integer foreign key.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class Relation1mTransformer extends AbstractIntegerReferenceTransformer
{
    /**
     * {@inheritdoc}
     */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'relation_1m';
    }
}
