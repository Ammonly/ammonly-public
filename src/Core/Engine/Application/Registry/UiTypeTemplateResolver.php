<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Registry;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Validates and resolves trusted Twig template paths for registered UiTypes.
 *
 * Prevents path traversal, null-byte injection, arbitrary namespace inclusion,
 * and filesystem probing against raw database or request field names.
 *
 * @package App\Core\Engine\Application\Registry
 */
final readonly class UiTypeTemplateResolver
{
    private const string FORM_TEMPLATE_PATTERN =
        '/^(?:@[a-z0-9_]+\/)?uitypes\/form\/[a-z0-9_]+\.twig$/';

    private const string SEARCH_TEMPLATE_PATTERN =
        '/^(?:@[a-z0-9_]+\/)?uitypes\/search\/[a-z0-9_]+\.twig$/';

    /**
     * Validates a template path for form or search rendering.
     *
     * @throws InvalidArgumentException When the path violates safe template rules.
     */
    public static function assertSafeTemplatePath(string $path, string $surface = 'form'): string
    {
        $normalized = trim($path);
        if (
            $normalized === ''
            || str_contains($normalized, "\0")
            || str_contains($normalized, '\\')
            || str_contains($normalized, '..')
            || str_starts_with($normalized, '/')
        ) {
            throw new InvalidArgumentException("Unsafe UiType {$surface} template path: '{$path}'.");
        }

        $pattern = $surface === 'search' ? self::SEARCH_TEMPLATE_PATTERN : self::FORM_TEMPLATE_PATTERN;
        if (preg_match($pattern, $normalized) !== 1) {
            throw new InvalidArgumentException(
                "UiType {$surface} template path must match safe uitypes/{$surface}/*.twig format: '{$path}'."
            );
        }

        return $normalized;
    }

    /**
     * Safely resolves a registered template path, returning null when absent or invalid.
     */
    public static function resolveSafeOrNull(?string $path, string $surface = 'form'): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        try {
            return self::assertSafeTemplatePath($path, $surface);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
