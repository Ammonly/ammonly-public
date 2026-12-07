<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Infrastructure\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Twig\Attribute\AsTwigFilter;
use Twig\Extension\AttributeExtension;

/**
 * `|flag(default)`: reads an on/off setting and falls back to the default only when the value is missing.
 *
 * Twig's `default` filter also replaces `false`, `0` and `'0'`, so `setting|default(true)` could never be switched
 * off. Here a missing, `null` or blank value keeps the default; an explicit `false`, `0`, `'0'`, `'false'`, `'off'`
 * or `'no'` (and an empty list) is off; anything else is on.
 *
 * @package App\Core\Template\Infrastructure\Twig
 */
final class FlagTwigExtension extends AttributeExtension
{
    private const array OFF_WORDS = ['0', 'false', 'off', 'no'];

    #[AsTwigFilter('flag', alwaysAllowedInSandbox: true)]
    public static function flag(mixed $value, bool $default = true): bool
    {
        $clean = is_string($value) ? strtolower(trim($value)) : null;

        return match (true) {
            $value === null, $clean === '' => $default,
            $clean !== null => !in_array($clean, self::OFF_WORDS, true),
            is_array($value) => $value !== [],
            default => (bool) $value,
        };
    }
}
