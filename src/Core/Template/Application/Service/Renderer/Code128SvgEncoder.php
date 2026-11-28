<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Renderer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure-PHP ISO/IEC 15417 Code 128B vector SVG barcode encoder.
 *
 * Encodes arbitrary printable ASCII payloads (values 32..126) with Start-B, modulo-103
 * checksum, Stop symbol, and quiet zones into deterministic, scannable `<svg>` bar patterns.
 */
final readonly class Code128SvgEncoder
{
    private const int START_CODE_B = 104;
    private const int STOP_CODE = 106;
    private const int QUIET_ZONE_MODULES = 6;

    /** @var array<int, string> Standard ISO/IEC 15417 bar/space width patterns (indices 0..106). */
    private const array PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    /**
     * Renders a scannable Code 128B inline `<svg>` for the given payload.
     */
    public static function renderSvg(string $payload, int $height = 42, int $moduleWidth = 2): string
    {
        $codes = self::encodeCode128B($payload);
        $barHeight = max(16, $height - 6);
        $x = self::QUIET_ZONE_MODULES * $moduleWidth;
        $rects = '';

        foreach ($codes as $code) {
            $pattern = self::PATTERNS[$code] ?? self::PATTERNS[0];
            $len = strlen($pattern);
            for ($i = 0; $i < $len; $i++) {
                $w = ((int) $pattern[$i]) * $moduleWidth;
                if ($i % 2 === 0) {
                    $rects .= sprintf('<rect x="%d" y="2" width="%d" height="%d" fill="#000000"/>', $x, $w, $barHeight);
                }
                $x += $w;
            }
        }

        $totalWidth = $x + (self::QUIET_ZONE_MODULES * $moduleWidth);
        $displayWidth = min(280, max(120, $totalWidth));

        return sprintf(
            '<svg width="%d" height="%d" viewBox="0 0 %d %d" xmlns="http://www.w3.org/2000/svg">%s</svg>',
            $displayWidth,
            $height,
            $totalWidth,
            $height,
            $rects
        );
    }

    /** @return non-empty-list<int> */
    private static function encodeCode128B(string $payload): array
    {
        $clean = preg_replace('/[^\x20-\x7E]/', '', $payload) ?? '';
        if ($clean === '') {
            $clean = '-';
        }
        $clean = substr($clean, 0, 64);

        $codes = [self::START_CODE_B];
        $checksum = self::START_CODE_B;
        $length = strlen($clean);

        for ($i = 0; $i < $length; $i++) {
            $val = ord($clean[$i]) - 32;
            $codes[] = $val;
            $checksum += $val * ($i + 1);
        }

        $codes[] = $checksum % 103;
        $codes[] = self::STOP_CODE;

        return $codes;
    }
}
