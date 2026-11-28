<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable validation and UI control descriptor for a single system setting parameter.
 *
 * @package App\Core\Settings\Domain\Model
 */
final readonly class SettingValidationRule
{
    /**
     * @param string                                    $inputType Control archetype.
     * @param bool                                      $required  Whether empty values are rejected.
     * @param int|null                                  $min       Optional minimum numeric bound.
     * @param int|null                                  $max       Optional maximum numeric bound.
     * @param int                                       $maxLength Maximum string character length.
     * @param list<array{value: string, label: string}> $options   Allowed select options.
     * @param string|null                               $pattern   Optional validation regex without delimiters.
     * @param string|null                               $unit      Optional display unit badge (e.g. 's', 'days').
     * @param string|null                               $format    Optional semantic format identifier.
     */
    public function __construct(
        public string  $inputType,
        public bool    $required = true,
        public ?int    $min = null,
        public ?int    $max = null,
        public int     $maxLength = 1024,
        public array   $options = [],
        public ?string $pattern = null,
        public ?string $unit = null,
        public ?string $format = null,
    ) {
    }

    /**
     * Serializes validation metadata for REST API catalog responses.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'input_type' => $this->inputType,
            'required'   => $this->required,
            'min'        => $this->min,
            'max'        => $this->max,
            'max_length' => $this->maxLength,
            'options'    => $this->options,
            'pattern'    => $this->pattern,
            'unit'       => $this->unit,
            'format'     => $this->format,
        ];
    }
}
