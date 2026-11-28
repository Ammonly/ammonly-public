<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Maps semantic user color identifiers to hex color codes for charts and badges.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class UserColorPalette
{
    /** @var array<string, string> Map of semantic color keys to hex color tokens. */
    public const array COLOR_MAP = [
        'primary'   => '#206bc4',
        'success'   => '#2fb344',
        'warning'   => '#f59f00',
        'danger'    => '#d63939',
        'info'      => '#4299e1',
        'indigo'    => '#4263eb',
        'purple'    => '#ae3ec9',
        'pink'      => '#d6336c',
        'teal'      => '#0ca678',
        'secondary' => '#6c757d',
    ];

    /** @var list<string> Sequence of vibrant fallback colors. */
    public const array FALLBACK_PALETTE = [
        '#206bc4', '#ae3ec9', '#0ca678', '#f59f00', '#d63939',
        '#4263eb', '#2fb344', '#d6336c', '#4299e1', '#6c757d',
    ];

    /**
     * Resolves a hex color string from a semantic user color key.
     *
     * @param string|null $colorKey      Semantic color name (e.g. 'purple', 'teal').
     * @param int         $fallbackIndex Deterministic fallback index if key is unknown.
     * @return string Hex color token (e.g. '#ae3ec9').
     */
    public static function resolveHex(?string $colorKey, int $fallbackIndex = 0): string
    {
        $clean = strtolower(trim((string) $colorKey));
        if (isset(self::COLOR_MAP[$clean])) {
            return self::COLOR_MAP[$clean];
        }

        if (preg_match('/^#[0-9a-f]{3,8}$/i', $clean) === 1) {
            return $clean;
        }

        $safeIdx = abs($fallbackIndex) % count(self::FALLBACK_PALETTE);
        return self::FALLBACK_PALETTE[$safeIdx];
    }

    /**
     * Computes fallback initials if initials field is unset in user record.
     */
    public static function fallbackInitials(string $firstName, string $lastName, string $username): string
    {
        $f = mb_substr(trim($firstName), 0, 1);
        $l = mb_substr(trim($lastName), 0, 1);
        $res = mb_strtoupper($f . $l);
        if ($res === '') {
            $res = mb_strtoupper(mb_substr(trim($username), 0, 2));
        }

        return $res !== '' ? $res : 'U';
    }
}
