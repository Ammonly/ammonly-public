<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Formatter\DateTimeFormatter;
use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Date Picker UiType Transformer.
 *
 * Handles UiTypes: date_picker, date.
 * Read: formats date according to FieldMetadata display_format configuration.
 * Write: normalizes to standard Y-m-d for SQL DATE storage.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class DateTransformer extends AbstractTemporalTransformer
{
    /** @var string Standard database format. */
    private const string DB_FORMAT = 'Y-m-d';

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'date_picker' || $uitypeName === 'date';
    }

    /** {@inheritdoc} */
    protected function getDbFormat(): string
    {
        return self::DB_FORMAT;
    }

    /** {@inheritdoc} */
    protected function includesTime(): bool
    {
        return false;
    }
}
