<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for an Axis-1 `<:fn:>` or `<:fn(field_key):>` smart regex function token.
 *
 * Encapsulates structural PCRE sub-pattern matching, algorithmic checksum validation (`true`/`false`),
 * canonical DB storage normalization, and client-side input mask metadata.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface PatternFunctionInterface
{
    /** Unique lowercase snake_case token name used as `<:name:>` inside `input_pattern` (e.g. `nip`, `pesel`). */
    public function name(): string;

    /** Human-readable English label (translated via i18n catalogs in UI). */
    public function label(): string;

    /**
     * List of canonical `UIType` machine names allowed to embed this function token (e.g. `['string_input']`).
     *
     * @return list<string>
     */
    public function compatibleUiTypes(): array;

    /** Safe inner PCRE sub-pattern (without delimiters or named outer group) matching candidate substrings. */
    public function subPattern(): string;

    /**
     * Validates the matched candidate substring (e.g. mod-11, mod-10, mod-97 checksum).
     *
     * @param string               $matchedValue  Substring captured by `subPattern()`.
     * @param array<string, mixed> $context       Active form/record payload for cross-field arguments.
     * @param string|null          $argumentField Optional referenced field key from `<:fn(field_key):>`.
     */
    public function validate(string $matchedValue, array $context = [], ?string $argumentField = null): bool;

    /**
     * Normalizes a valid matched substring to its canonical, index-optimal database representation.
     *
     * @param string               $matchedValue  Substring captured by `subPattern()`.
     * @param array<string, mixed> $context       Active form/record payload for cross-field arguments.
     * @param string|null          $argumentField Optional referenced field key from `<:fn(field_key):>`.
     */
    public function toStorage(string $matchedValue, array $context = [], ?string $argumentField = null): string;

    /**
     * Declarative input-mask descriptor exported to frontend JS for idle-pause formatting.
     *
     * @return array<string, mixed>
     */
    public function inputMaskSpec(): array;
}
