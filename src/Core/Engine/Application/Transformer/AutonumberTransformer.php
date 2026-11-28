<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Auto Number / Prefix UiType Transformer.
 *
 * Handles UiType: autonumber, prefix_number.
 * Formats sequential generated prefix codes for safe UI display and database writes.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class AutonumberTransformer extends AbstractStringTransformer
{
    /** @var string[] Supported UiType names. */
    private const array SUPPORTED = ['autonumber', 'prefix_number'];

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED, true);
    }
}
