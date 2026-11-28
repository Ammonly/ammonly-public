<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mfa\Qr\QrMatrixMaskEvaluator;
use App\Core\Security\Mfa\Qr\QrMatrixPatternPlacer;
use App\Core\Security\Mfa\Qr\QrReedSolomonEncoder;
use InvalidArgumentException;

/**
 * Pure PHP Local Vector SVG QR Code Engine (ISO/IEC 18004 Compliant).
 *
 * Generates self-contained SVG QR codes locally without any external dependencies or network requests.
 * Fully compliant with strict CSP (no external font or image CDNs required).
 *
 * @package App\Core\Security\Mfa
 */
final readonly class QrCodeSvgRenderer implements QrCodeSvgRendererInterface
{
    /**
     * Capacity table for Error Correction Level M:
     * [version => ['totalBytes' => int, 'dataBytes' => int, 'ecBytesPerBlock' => int, 'blocks' => int]].
     */
    private const array VERSION_TABLE = [
        1 => ['total' => 26, 'data' => 16, 'ec' => 10, 'blocks' => 1],
        2 => ['total' => 44, 'data' => 28, 'ec' => 16, 'blocks' => 1],
        3 => ['total' => 70, 'data' => 44, 'ec' => 26, 'blocks' => 1],
        4 => ['total' => 100, 'data' => 64, 'ec' => 18, 'blocks' => 2],
        5 => ['total' => 134, 'data' => 86, 'ec' => 24, 'blocks' => 2],
        6 => ['total' => 172, 'data' => 108, 'ec' => 16, 'blocks' => 4],
        7 => ['total' => 196, 'data' => 124, 'ec' => 18, 'blocks' => 4],
        8 => ['total' => 242, 'data' => 154, 'ec' => 22, 'blocks' => 4],
        9 => ['total' => 292, 'data' => 182, 'ec' => 22, 'blocks' => 5],
        10 => ['total' => 346, 'data' => 216, 'ec' => 26, 'blocks' => 5],
    ];

    private QrReedSolomonEncoder $rsEncoder;
    private QrMatrixMaskEvaluator $maskEvaluator;
    private QrMatrixPatternPlacer $patternPlacer;

    /**
     * QrCodeSvgRenderer constructor.
     *
     * @param QrReedSolomonEncoder|null  $rsEncoder     Reed-Solomon error correction encoder.
     * @param QrMatrixMaskEvaluator|null $maskEvaluator Matrix mask evaluator and formatter.
     * @param QrMatrixPatternPlacer|null $patternPlacer Matrix pattern placer.
     */
    public function __construct(
        ?QrReedSolomonEncoder $rsEncoder = null,
        ?QrMatrixMaskEvaluator $maskEvaluator = null,
        ?QrMatrixPatternPlacer $patternPlacer = null
    ) {
        $this->rsEncoder = $rsEncoder ?? new QrReedSolomonEncoder();
        $this->maskEvaluator = $maskEvaluator ?? new QrMatrixMaskEvaluator();
        $this->patternPlacer = $patternPlacer ?? new QrMatrixPatternPlacer();
    }

    /** {@inheritdoc} */
    public function renderSvg(
        string $payload,
        int $pixelSize = 240,
        string $foregroundColor = '#000000',
        string $backgroundColor = '#ffffff'
    ): string {
        if (trim($payload) === '') {
            throw new InvalidArgumentException('QR payload cannot be empty.');
        }
        if ($pixelSize <= 0) {
            throw new InvalidArgumentException('Pixel size must be greater than zero.');
        }

        $matrix = $this->encodePayload($payload);
        $size = count($matrix);
        $quietZone = 4;
        $totalDimension = $size + ($quietZone * 2);

        $pathData = '';
        for ($r = 0; $r < $size; $r++) {
            for ($c = 0; $c < $size; $c++) {
                if ($matrix[$r][$c]) {
                    $x = $c + $quietZone;
                    $y = $r + $quietZone;
                    $pathData .= "M{$x},{$y}h1v1h-1z ";
                }
            }
        }

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" width="%d" height="%d" ' .
            'shape-rendering="crispEdges">' .
            '<rect width="100%%" height="100%%" fill="%s"/>' .
            '<path d="%s" fill="%s"/>' .
            '</svg>',
            $totalDimension,
            $totalDimension,
            $pixelSize,
            $pixelSize,
            htmlspecialchars($backgroundColor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            trim($pathData),
            htmlspecialchars($foregroundColor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        );
    }

    /** {@inheritdoc} */
    public function renderDataUri(string $payload, int $pixelSize = 240): string
    {
        $svg = $this->renderSvg($payload, $pixelSize);
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * Encodes arbitrary string payload into a 2D boolean matrix of QR modules.
     *
     * @param string $payload Data payload.
     * @return array<int, array<int, bool>> 2D boolean module matrix.
     */
    private function encodePayload(string $payload): array
    {
        $len = strlen($payload);
        $version = $this->determineVersion($len);
        $moduleCount = 17 + ($version * 4);

        $matrix = array_fill(0, $moduleCount, array_fill(0, $moduleCount, null));
        $reserved = array_fill(0, $moduleCount, array_fill(0, $moduleCount, false));

        $this->patternPlacer->placeFinderPatterns($matrix, $reserved, $moduleCount);
        $this->patternPlacer->placeTimingPatterns($matrix, $reserved, $moduleCount);
        if ($version >= 2) {
            $this->patternPlacer->placeAlignmentPatterns($matrix, $reserved, $version);
        }
        $this->patternPlacer->reserveFormatAreas($reserved, $moduleCount);
        if ($version >= 7) {
            $this->patternPlacer->placeVersionInformation($matrix, $reserved, $moduleCount, $version);
        }

        $codewords = $this->generateCodewords($payload, $version);
        $this->patternPlacer->placeDataBits($matrix, $reserved, $moduleCount, $codewords);
        $this->maskEvaluator->applyMaskAndFormat($matrix, $reserved, $moduleCount);

        $result = [];
        for ($r = 0; $r < $moduleCount; $r++) {
            $row = [];
            for ($c = 0; $c < $moduleCount; $c++) {
                $row[] = (bool) ($matrix[$r][$c] ?? false);
            }
            $result[] = $row;
        }

        return $result;
    }

    /**
     * Selects minimum required QR Version capable of holding the payload with Level M error correction.
     *
     * @param int $byteLength Payload length in bytes.
     * @return int QR Version (1-10).
     */
    private function determineVersion(int $byteLength): int
    {
        foreach (self::VERSION_TABLE as $ver => $spec) {
            $headerBits = $ver >= 10 ? 20 : 12;
            $maxDataBytes = (int) floor((($spec['data'] * 8) - $headerBits) / 8);
            if ($byteLength <= $maxDataBytes) {
                return $ver;
            }
        }

        throw new InvalidArgumentException(
            "Payload length ({$byteLength} bytes) exceeds maximum supported QR code capacity."
        );
    }

    /**
     * Generates error-corrected codeword sequence according to QR spec.
     *
     * @param string $payload Text payload.
     * @param int    $version QR version.
     * @return array<int, int> Interleaved codeword bytes.
     */
    private function generateCodewords(string $payload, int $version): array
    {
        $spec = self::VERSION_TABLE[$version];
        $totalDataBytes = $spec['data'];

        $bits = '0100'; // Byte mode indicator
        $charCountBits = $version >= 10 ? 16 : 8;
        $bits .= str_pad(decbin(strlen($payload)), $charCountBits, '0', STR_PAD_LEFT);

        $len = strlen($payload);
        for ($i = 0; $i < $len; $i++) {
            $bits .= str_pad(decbin(ord($payload[$i])), 8, '0', STR_PAD_LEFT);
        }

        $totalBits = $totalDataBytes * 8;
        $diff = $totalBits - strlen($bits);
        if ($diff > 0) {
            $terminatorLen = min(4, $diff);
            $bits .= str_repeat('0', $terminatorLen);
        }

        while ((strlen($bits) % 8) !== 0) {
            $bits .= '0';
        }

        $dataBytes = [];
        $bitLen = strlen($bits);
        for ($i = 0; $i < $bitLen; $i += 8) {
            $dataBytes[] = (int) bindec(substr($bits, $i, 8));
        }

        $padBytes = [0xEC, 0x11];
        $padIdx = 0;
        while (count($dataBytes) < $totalDataBytes) {
            $dataBytes[] = $padBytes[$padIdx % 2];
            $padIdx++;
        }

        return $this->interleaveBlocksWithEc($dataBytes, $spec);
    }

    /**
     * Splits padded data bytes into ISO/IEC 18004 Group 1 & Group 2 blocks, computes RS EC bytes,
     * and interleaves data then error-correction codewords.
     *
     * @param list<int>                                              $dataBytes
     * @param array{total: int, data: int, ec: int, blocks: int}     $spec
     * @return list<int>
     */
    private function interleaveBlocksWithEc(array $dataBytes, array $spec): array
    {
        $blocks = $spec['blocks'];
        $totalDataBytes = $spec['data'];
        $shortBlockSize = intdiv($totalDataBytes, $blocks);
        $longBlockCount = $totalDataBytes % $blocks;
        $shortBlockCount = $blocks - $longBlockCount;
        $maxBlockSize = $longBlockCount > 0 ? $shortBlockSize + 1 : $shortBlockSize;
        $ecBytesPerBlock = $spec['ec'];

        $gf = $this->rsEncoder->buildGaloisField();
        $generator = $this->rsEncoder->buildRsGeneratorPoly($ecBytesPerBlock, $gf);

        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;
        for ($b = 0; $b < $blocks; $b++) {
            $blockLen = $b < $shortBlockCount ? $shortBlockSize : ($shortBlockSize + 1);
            $blockData = array_slice($dataBytes, $offset, $blockLen);
            $offset += $blockLen;
            $dataBlocks[] = $blockData;
            $ecBlocks[] = $this->rsEncoder->calculateReedSolomonEc($blockData, $ecBytesPerBlock, $generator, $gf);
        }

        return $this->mergeInterleavedStreams($dataBlocks, $ecBlocks, $blocks, $maxBlockSize, $ecBytesPerBlock);
    }

    /**
     * @param list<list<int>> $dataBlocks
     * @param list<list<int>> $ecBlocks
     * @return list<int>
     */
    private function mergeInterleavedStreams(
        array $dataBlocks,
        array $ecBlocks,
        int $blocks,
        int $maxBlockSize,
        int $ecBytesPerBlock
    ): array {
        $interleaved = [];
        for ($i = 0; $i < $maxBlockSize; $i++) {
            for ($b = 0; $b < $blocks; $b++) {
                if (isset($dataBlocks[$b][$i])) {
                    $interleaved[] = $dataBlocks[$b][$i];
                }
            }
        }
        for ($i = 0; $i < $ecBytesPerBlock; $i++) {
            for ($b = 0; $b < $blocks; $b++) {
                $interleaved[] = $ecBlocks[$b][$i];
            }
        }

        return $interleaved;
    }
}
