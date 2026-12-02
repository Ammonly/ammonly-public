<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Resolves canonical layout slot fallback positions so imported shell templates
 * seamlessly render Ammonly seeded UI/CMS plugins without duplicating native slots.
 *
 * @package App\Core\Layout\Application\Service
 */
final readonly class PositionFallbackResolver
{
    /** @var array<string, list<string>> */
    private const array CANONICAL_SLOT_FALLBACK_MAP = [
        'menu'     => ['sidebar-left'],
        'sidebar'  => ['sidebar-left'],
        'banner'   => ['hero-banner'],
        'top'      => ['main-top'],
        'bottom'   => ['main-bottom'],
        'top-a'    => ['home-featured'],
        'top-b'    => ['home-categories'],
        'bottom-a' => ['home-trust'],
        'topbar'   => ['announcement-bar'],
    ];

    /**
     * Returns canonical Ammonly fallback position codes for a layout slot position name.
     *
     * @return list<string>
     */
    public static function resolveCanonicalFallbacks(string $positionCode): array
    {
        $clean = strtolower(trim($positionCode));

        return self::CANONICAL_SLOT_FALLBACK_MAP[$clean] ?? [];
    }

    /**
     * Checks whether a position expression references any position that benefits from canonical slot fallback mapping.
     */
    public static function expressionHasCanonicalFallbacks(string $expression): bool
    {
        if (preg_match_all('/[\w-]+/', strtolower($expression), $matches) < 1) {
            return false;
        }
        foreach ($matches[0] as $token) {
            if (isset(self::CANONICAL_SLOT_FALLBACK_MAP[$token])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extracts sanitized fallback positions from runtime options (`fallback_positions` or `slot_fallback`).
     *
     * @param array<string, mixed> $options
     * @return list<string>
     */
    public static function extractFallbackPositions(array $options, string $primaryPosition): array
    {
        $rawList = self::collectRawCandidates($options, $primaryPosition);
        if ($rawList === []) {
            return [];
        }

        $primaryClean = strtolower(trim($primaryPosition));
        $result = [];
        foreach ($rawList as $candidate) {
            $slug = trim($candidate);
            if ($slug !== '' && strtolower($slug) !== $primaryClean && preg_match('/^[\w-]{1,64}$/', $slug) === 1) {
                $result[] = $slug;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private static function collectRawCandidates(array $options, string $primaryPosition): array
    {
        $candidates = [];
        $explicit = $options['fallback_positions'] ?? null;
        if (is_array($explicit)) {
            foreach ($explicit as $item) {
                if (is_string($item)) {
                    $candidates[] = $item;
                }
            }
        } elseif (is_string($explicit) && trim($explicit) !== '') {
            $candidates = explode(',', $explicit);
        }

        if (($options['slot_fallback'] ?? false) === true) {
            $candidates = array_merge($candidates, self::resolveCanonicalFallbacks($primaryPosition));
        }

        return $candidates;
    }
}
