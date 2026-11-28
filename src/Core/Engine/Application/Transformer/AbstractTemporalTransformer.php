<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Formatter\DateTimeFormatter;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Translation\Domain\Contract\LocaleContextInterface;

/**
 * Base Abstract Temporal (Date/Time) Transformer.
 *
 * Provides shared locale-aware temporal read formatting and strict parsing.
 *
 * @package App\Core\Engine\Application\Transformer
 */
abstract class AbstractTemporalTransformer implements UiTypeTransformerInterface
{
    public function __construct(
        private readonly ?LocaleContextInterface $localeContext = null,
    ) {
    }

    /**
     * Returns database storage date/time format string.
     */
    abstract protected function getDbFormat(): string;

    /**
     * Whether temporal field includes time component.
     */
    abstract protected function includesTime(): bool;

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        $locale = $this->localeContext?->getLocale() ?? DateTimeFormatter::resolveActiveLocale();

        return DateTimeFormatter::format(
            $rawValue,
            $field->getDisplayFormat(),
            $locale,
            $this->includesTime()
        );
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        $date = DateTimeFormatter::parse($inputValue);

        return $date !== null ? $date->format($this->getDbFormat()) : null;
    }
}
