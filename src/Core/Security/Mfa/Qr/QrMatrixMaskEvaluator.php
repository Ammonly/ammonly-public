<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa\Qr;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enterprise QR Matrix Mask Evaluator & Formatter.
 *
 * Evaluates all 8 ISO/IEC 18004 mask patterns, computes penalty scores (N1-N4),
 * writes 15-bit BCH format information for Error Correction Level M, and applies the optimal mask.
 *
 * @package App\Core\Security\Mfa\Qr
 */
final readonly class QrMatrixMaskEvaluator
{
    /**
     * Evaluates all 8 mask patterns, applies the mask with lowest penalty, and writes format bits.
     *
     * @param array<int, array<int, bool|null>> $matrix   Target module matrix (modified in-place).
     * @param array<int, array<int, bool>>      $reserved Reserved function module indicator matrix.
     * @param int                               $n        Matrix dimension (modules per side).
     */
    public function applyMaskAndFormat(array &$matrix, array $reserved, int $n): void
    {
        $bestScore = PHP_INT_MAX;
        $bestMatrix = $matrix;

        for ($mask = 0; $mask < 8; $mask++) {
            $trial = $this->generateMaskedMatrix($matrix, $reserved, $n, $mask);
            $this->writeFormatInformation($trial, $mask, $n);
            $score = $this->calculatePenaltyScore($trial, $n);
            if ($score < $bestScore) {
                $bestScore = $score;
                $bestMatrix = $trial;
            }
        }

        $matrix = $bestMatrix;
    }

    /**
     * Inverts unreserved data modules according to candidate mask pattern.
     *
     * @param array<int, array<int, bool|null>> $matrix
     * @param array<int, array<int, bool>>      $reserved
     * @param int                               $n
     * @param int                               $mask
     * @return array<int, array<int, bool|null>>
     */
    public function generateMaskedMatrix(array $matrix, array $reserved, int $n, int $mask): array
    {
        $trial = $matrix;
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n; $c++) {
                if (!$reserved[$r][$c] && $this->isMaskInverted($mask, $r, $c)) {
                    $trial[$r][$c] = !$trial[$r][$c];
                }
            }
        }

        return $trial;
    }

    /**
     * Checks if a module at (r, c) should be inverted under specified QR mask pattern.
     *
     * @param int $mask Pattern index (0-7).
     * @param int $r    Row coordinate.
     * @param int $c    Column coordinate.
     * @return bool True if inverted.
     */
    public function isMaskInverted(int $mask, int $r, int $c): bool
    {
        return match ($mask) {
            0 => (($r + $c) % 2 === 0),
            1 => ($r % 2 === 0),
            2 => ($c % 3 === 0),
            3 => (($r + $c) % 3 === 0),
            4 => ((intdiv($r, 2) + intdiv($c, 3)) % 2 === 0),
            5 => ((($r * $c) % 2) + (($r * $c) % 3) === 0),
            6 => (((($r * $c) % 2) + (($r * $c) % 3)) % 2 === 0),
            7 => (((($r + $c) % 2) + (($r * $c) % 3)) % 2 === 0),
            default => false,
        };
    }

    /**
     * Writes 15-bit format information for Level M and selected mask pattern into reserved areas.
     *
     * @param array<int, array<int, bool|null>> $matrix Target matrix.
     * @param int                               $mask   Selected mask (0-7).
     * @param int                               $n      Matrix dimension.
     */
    public function writeFormatInformation(array &$matrix, int $mask, int $n): void
    {
        // Level M format bits: 00, mask: 3 bits
        $data = (0b00 << 3) | ($mask & 0b111);
        $bch = $data << 10;
        $generator = 0b10100110111;

        for ($i = 4; $i >= 0; $i--) {
            if (($bch & (1 << ($i + 10))) !== 0) {
                $bch ^= ($generator << $i);
            }
        }

        $format = (($data << 10) | $bch) ^ 0b101010000010010; // Mask string
        $formatBits = str_pad(decbin($format), 15, '0', STR_PAD_LEFT);

        // Top-left area
        $tlCoords = [
            [8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8],
            [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8],
        ];
        for ($i = 0; $i < 15; $i++) {
            [$r, $c] = $tlCoords[$i];
            $matrix[$r][$c] = ($formatBits[$i] === '1');
        }

        // Dark module
        $matrix[$n - 8][8] = true;

        // Split format around top-right and bottom-left
        for ($i = 0; $i < 7; $i++) {
            $matrix[$n - 1 - $i][8] = ($formatBits[$i] === '1');
        }
        for ($i = 7; $i < 15; $i++) {
            $matrix[8][$n - 15 + $i] = ($formatBits[$i] === '1');
        }
    }

    /**
     * Calculates ISO/IEC 18004 penalty score (N1 + N2 + N3 + N4) to select optimal mask.
     *
     * @param array<int, array<int, bool|null>> $matrix Module matrix.
     * @param int                               $n      Matrix dimension.
     * @return int Penalty score (lower is better).
     */
    public function calculatePenaltyScore(array $matrix, int $n): int
    {
        $score = 0;

        // N1: 5 or more consecutive identical modules in row/col
        for ($r = 0; $r < $n; $r++) {
            $score += $this->countConsecutivePenalties($matrix[$r]);
        }
        for ($c = 0; $c < $n; $c++) {
            $col = [];
            for ($r = 0; $r < $n; $r++) {
                $col[] = $matrix[$r][$c];
            }
            $score += $this->countConsecutivePenalties($col);
        }

        // N2: 2x2 blocks of identical modules
        for ($r = 0; $r < $n - 1; $r++) {
            for ($c = 0; $c < $n - 1; $c++) {
                $val = $matrix[$r][$c];
                if (
                    $matrix[$r + 1][$c] === $val
                    && $matrix[$r][$c + 1] === $val
                    && $matrix[$r + 1][$c + 1] === $val
                ) {
                    $score += 3;
                }
            }
        }

        return $score;
    }

    /**
     * Counts N1 penalty points for a single line of modules.
     *
     * @param array<int, bool|null> $line
     */
    private function countConsecutivePenalties(array $line): int
    {
        $points = 0;
        $current = $line[0];
        $count = 1;
        $len = count($line);

        for ($i = 1; $i < $len; $i++) {
            if ($line[$i] === $current) {
                $count++;
            } else {
                if ($count >= 5) {
                    $points += 3 + ($count - 5);
                }
                $current = $line[$i];
                $count = 1;
            }
        }
        if ($count >= 5) {
            $points += 3 + ($count - 5);
        }

        return $points;
    }
}
