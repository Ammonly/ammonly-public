<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa\Qr;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enterprise Reed-Solomon Error Correction Code Generator for QR Codes.
 *
 * Implements Galois Field GF(256) polynomial arithmetic and generator polynomial
 * generation according to ISO/IEC 18004.
 *
 * @package App\Core\Security\Mfa\Qr
 */
final readonly class QrReedSolomonEncoder
{
    /** @var int Galois Field GF(256) size. */
    private const int GF_SIZE = 256;

    /** @var int Primitive polynomial for GF(256): x^8 + x^4 + x^3 + x^2 + 1. */
    private const int GF_PRIMITIVE = 0x11D;

    /**
     * Builds Galois Field GF(256) log and antilog tables.
     *
     * @return array{exp: array<int, int>, log: array<int, int>}
     */
    public function buildGaloisField(): array
    {
        $exp = array_fill(0, 512, 0);
        $log = array_fill(0, 256, 0);
        $x = 1;

        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if ($x >= self::GF_SIZE) {
                $x ^= self::GF_PRIMITIVE;
            }
        }

        for ($i = 255; $i < 512; $i++) {
            $exp[$i] = $exp[$i - 255];
        }

        return ['exp' => $exp, 'log' => $log];
    }

    /**
     * Computes Reed-Solomon generator polynomial for given error correction length.
     *
     * @param int                                               $ecLen Error correction length in bytes.
     * @param array{exp: array<int, int>, log: array<int, int>} $gf    Galois field tables.
     * @return array<int, int> Generator polynomial coefficients.
     */
    public function buildRsGeneratorPoly(int $ecLen, array $gf): array
    {
        $g = [1];
        for ($i = 0; $i < $ecLen; $i++) {
            $term = [1, $gf['exp'][$i]];
            $next = array_fill(0, count($g) + 1, 0);
            $gCount = count($g);
            for ($j = 0; $j < $gCount; $j++) {
                $next[$j] ^= $g[$j];
                $next[$j + 1] ^= $this->gfMultiply($g[$j], $term[1], $gf);
            }
            $g = $next;
        }
        return $g;
    }

    /**
     * Calculates Reed-Solomon parity codewords for a given data block.
     *
     * @param array<int, int>                                   $data      Data codewords.
     * @param int                                               $ecLen     Error correction length in bytes.
     * @param array<int, int>                                   $generator Generator polynomial coefficients.
     * @param array{exp: array<int, int>, log: array<int, int>} $gf        Galois field tables.
     * @return array<int, int> Parity codewords.
     */
    public function calculateReedSolomonEc(array $data, int $ecLen, array $generator, array $gf): array
    {
        $msg = array_merge($data, array_fill(0, $ecLen, 0));
        $dataLen = count($data);
        $gLen = count($generator);

        for ($i = 0; $i < $dataLen; $i++) {
            $lead = $msg[$i];
            if ($lead !== 0) {
                for ($j = 0; $j < $gLen; $j++) {
                    $msg[$i + $j] ^= $this->gfMultiply($generator[$j], $lead, $gf);
                }
            }
        }

        return array_slice($msg, $dataLen);
    }

    /**
     * Multiplies two elements in GF(256).
     *
     * @param int                                               $a  First element.
     * @param int                                               $b  Second element.
     * @param array{exp: array<int, int>, log: array<int, int>} $gf Galois field tables.
     * @return int Product in GF(256).
     */
    public function gfMultiply(int $a, int $b, array $gf): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        return $gf['exp'][$gf['log'][$a] + $gf['log'][$b]];
    }
}
