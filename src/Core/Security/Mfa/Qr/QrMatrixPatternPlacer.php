<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa\Qr;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Places functional patterns, timing tracks, alignment markers, and data bits onto the QR module matrix.
 *
 * @package App\Core\Security\Mfa\Qr
 */
final readonly class QrMatrixPatternPlacer
{
    /**
     * Places standard finder patterns (7x7 with separator border) at top-left, top-right, and bottom-left.
     *
     * @param array<int, array<int, bool|null>> $matrix
     * @param array<int, array<int, bool>>      $reserved
     */
    public function placeFinderPatterns(array &$matrix, array &$reserved, int $n): void
    {
        $corners = [[0, 0], [0, $n - 7], [$n - 7, 0]];
        foreach ($corners as [$top, $left]) {
            for ($r = -1; $r <= 7; $r++) {
                for ($c = -1; $c <= 7; $c++) {
                    $row = $top + $r;
                    $col = $left + $c;
                    if ($row < 0 || $row >= $n || $col < 0 || $col >= $n) {
                        continue;
                    }
                    $isBlack = ($r >= 0 && $r <= 6 && $c >= 0 && $c <= 6)
                        && ($r === 0 || $r === 6 || $c === 0 || $c === 6
                            || ($r >= 2 && $r <= 4 && $c >= 2 && $c <= 4));
                    $matrix[$row][$col] = $isBlack;
                    $reserved[$row][$col] = true;
                }
            }
        }
    }

    /**
     * Places timing patterns on row 6 and column 6 connecting the finder patterns.
     *
     * @param array<int, array<int, bool|null>> $matrix
     * @param array<int, array<int, bool>>      $reserved
     */
    public function placeTimingPatterns(array &$matrix, array &$reserved, int $n): void
    {
        for ($i = 8; $i < $n - 8; $i++) {
            $val = ($i % 2 === 0);
            if (!$reserved[6][$i]) {
                $matrix[6][$i] = $val;
                $reserved[6][$i] = true;
            }
            if (!$reserved[$i][6]) {
                $matrix[$i][6] = $val;
                $reserved[$i][6] = true;
            }
        }
    }

    /**
     * Places alignment patterns for version 2 and higher.
     *
     * @param array<int, array<int, bool|null>> $matrix
     * @param array<int, array<int, bool>>      $reserved
     */
    public function placeAlignmentPatterns(array &$matrix, array &$reserved, int $version): void
    {
        $centers = match ($version) {
            2 => [6, 18],
            3 => [6, 22],
            4 => [6, 26],
            5 => [6, 30],
            6 => [6, 34],
            7 => [6, 22, 38],
            8 => [6, 24, 42],
            9 => [6, 26, 46],
            10 => [6, 28, 50],
            default => [6, 18],
        };

        foreach ($centers as $cr) {
            foreach ($centers as $cc) {
                if (!$reserved[$cr][$cc]) {
                    $this->stampAlignmentSquare($matrix, $reserved, $cr, $cc);
                }
            }
        }
    }

    /**
     * @param array<int, array<int, bool|null>> $matrix
     * @param array<int, array<int, bool>>      $reserved
     */
    private function stampAlignmentSquare(array &$matrix, array &$reserved, int $cr, int $cc): void
    {
        for ($dr = -2; $dr <= 2; $dr++) {
            for ($dc = -2; $dc <= 2; $dc++) {
                $isBlack = (abs($dr) === 2 || abs($dc) === 2 || ($dr === 0 && $dc === 0));
                $matrix[$cr + $dr][$cc + $dc] = $isBlack;
                $reserved[$cr + $dr][$cc + $dc] = true;
            }
        }
    }

    /**
     * Reserves format information areas adjacent to finder patterns.
     *
     * @param array<int, array<int, bool>> $reserved
     */
    public function reserveFormatAreas(array &$reserved, int $n): void
    {
        for ($i = 0; $i <= 8; $i++) {
            if ($i !== 6) {
                $reserved[8][$i] = true;
                $reserved[$i][8] = true;
            }
        }
        for ($i = 0; $i <= 7; $i++) {
            $reserved[8][$n - 1 - $i] = true;
            $reserved[$n - 1 - $i][8] = true;
        }
        $reserved[$n - 8][8] = true; // Dark module
    }

    /**
     * Computes and places the 18-bit BCH(18, 6) Version Information blocks for Versions >= 7
     * into both the top-right 6x3 and bottom-left 3x6 reserved regions (ISO/IEC 18004 §7.10).
     *
     * @param array<int, array<int, bool|null>> $matrix
     * @param array<int, array<int, bool>>      $reserved
     */
    public function placeVersionInformation(array &$matrix, array &$reserved, int $n, int $version): void
    {
        if ($version < 7) {
            return;
        }

        $versionInfo = $this->encodeVersionInformation($version);
        for ($i = 0; $i < 18; $i++) {
            $isBlack = (($versionInfo >> $i) & 1) === 1;
            $a = intdiv($i, 3);
            $b = $i % 3;

            $matrix[$a][$n - 11 + $b] = $isBlack;
            $reserved[$a][$n - 11 + $b] = true;

            $matrix[$n - 11 + $b][$a] = $isBlack;
            $reserved[$n - 11 + $b][$a] = true;
        }
    }

    /**
     * Encodes QR Version (>= 7) into its 18-bit BCH(18, 6) bitfield per ISO/IEC 18004 Annex D.
     */
    public function encodeVersionInformation(int $version): int
    {
        $bch = $version << 12;
        $generator = 0x1F25;
        for ($i = 5; $i >= 0; $i--) {
            if (($bch & (1 << ($i + 12))) !== 0) {
                $bch ^= ($generator << $i);
            }
        }

        return ($version << 12) | $bch;
    }

    /**
     * Places interleaved data and error-correction bits in a 2-module-wide zigzag pattern.
     *
     * @param array<int, array<int, bool|null>> $matrix
     * @param array<int, array<int, bool>>      $reserved
     * @param array<int, int>                   $codewords
     */
    public function placeDataBits(array &$matrix, array $reserved, int $n, array $codewords): void
    {
        $bits = '';
        foreach ($codewords as $cw) {
            $bits .= str_pad(decbin($cw), 8, '0', STR_PAD_LEFT);
        }

        $bitIdx = 0;
        $upward = true;

        foreach ($this->getZigzagColumnPairs($n) as $rightCol) {
            $this->placeColumnPairBits(
                $matrix,
                $reserved,
                $n,
                $rightCol,
                $upward,
                $bits,
                $bitIdx
            );
            $upward = !$upward;
        }
    }

    /**
     * @return array<int, int>
     */
    public function getZigzagColumnPairs(int $n): array
    {
        $cols = [];
        $col = $n - 1;
        while ($col > 0) {
            if ($col === 6) {
                $col--;
            }
            $cols[] = $col;
            $col -= 2;
        }

        return $cols;
    }

    /**
     * @param array<int, array<int, bool|null>> $matrix
     * @param array<int, array<int, bool>>      $reserved
     */
    private function placeColumnPairBits(
        array &$matrix,
        array $reserved,
        int $n,
        int $rightCol,
        bool $upward,
        string $bits,
        int &$bitIdx
    ): void {
        $bitTotal = strlen($bits);
        for ($rowStep = 0; $rowStep < $n; $rowStep++) {
            $r = $upward ? ($n - 1 - $rowStep) : $rowStep;
            for ($dc = 0; $dc < 2; $dc++) {
                $c = $rightCol - $dc;
                if (!$reserved[$r][$c]) {
                    $val = ($bitIdx < $bitTotal && $bits[$bitIdx] === '1');
                    $matrix[$r][$c] = $val;
                    $bitIdx++;
                }
            }
        }
    }
}
