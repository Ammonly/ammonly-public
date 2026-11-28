<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\SpecialAccess;

/**
 * Special Access UiType Transformer.
 *
 * Handles UiType: special_access (and record_status alias).
 * Read: formats integer special access code to human-readable label.
 * Write: validates and casts input to integer in [1, 2, 3, 4] range, defaulting to 1 (AVAILABLE).
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class SpecialAccessTransformer implements UiTypeTransformerInterface
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'special_access' || $uitypeName === 'record_status';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return SpecialAccess::getLabel(SpecialAccess::AVAILABLE);
        }

        $code = (int) $rawValue;
        if (!SpecialAccess::isValid($code)) {
            return SpecialAccess::getLabel(SpecialAccess::AVAILABLE);
        }

        return SpecialAccess::getLabel($code);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): int
    {
        if ($inputValue === null || $inputValue === '') {
            return SpecialAccess::AVAILABLE;
        }

        $code = (int) $inputValue;
        if (!SpecialAccess::isValid($code)) {
            return SpecialAccess::AVAILABLE;
        }

        return $code;
    }
}
