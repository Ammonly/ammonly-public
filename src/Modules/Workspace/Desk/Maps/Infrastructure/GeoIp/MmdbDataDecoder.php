<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Infrastructure\GeoIp;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Binary data and pointer decoder for MaxMind DB 2.0 format with bounds and recursion guards.
 *
 * @package App\Modules\Workspace\Desk\Maps\Infrastructure\GeoIp
 */
final readonly class MmdbDataDecoder
{
    private const int MAX_DEPTH = 32;

    /**
     * Decodes data item from data section at specified offset.
     *
     * @param string             $content  Raw binary database content.
     * @param int                $fileSize Total length of content buffer.
     * @param int                $treeSize Size of binary search tree in bytes.
     * @param int                $offset   Offset into content buffer.
     * @param int                $depth    Current recursion depth.
     * @param array<int, true>   $visited  Visited pointer offsets to prevent cycles.
     * @return array{0: mixed, 1: int} Array of [decodedValue, nextOffset].
     */
    public function decodeData(
        string $content,
        int $fileSize,
        int $treeSize,
        int $offset,
        int $depth = 0,
        array $visited = []
    ): array {
        $bufLen = min($fileSize, strlen($content));
        if ($depth > self::MAX_DEPTH || $offset < 0 || $offset >= $bufLen) {
            return [null, $offset];
        }

        $ctrl = ord($content[$offset]);
        $type = $ctrl >> 5;
        $size = $ctrl & 0x1F;
        $current = $offset + 1;

        if ($type === 0) {
            if ($current >= $bufLen) {
                return [null, $current];
            }
            $type = ord($content[$current]) + 7;
            $current++;
        }

        $state = ['depth' => $depth, 'visited' => $visited, 'treeSize' => $treeSize];
        if ($type === 1) {
            $res = $this->decodePointer($content, $bufLen, $ctrl, ($ctrl >> 3) & 0x03, $current, $state);
        } else {
            [$size, $current] = $this->resolveSize($content, $bufLen, $size, $current);
            $res = ($size < 0 || $current > $bufLen)
                ? [null, $bufLen]
                : $this->decodeValueByType($content, $bufLen, $type, $size, $current, $state);
        }

        return $res;
    }

    /** @return array{0: int, 1: int} */
    private function resolveSize(string $content, int $bufLen, int $size, int $current): array
    {
        $result = [$size, $current];
        if ($size === 29) {
            $result = ($current + 1 > $bufLen) ? [-1, $bufLen] : [29 + ord($content[$current]), $current + 1];
        } elseif ($size === 30) {
            $result = ($current + 2 > $bufLen)
                ? [-1, $bufLen]
                : [285 + ((ord($content[$current]) << 8) | ord($content[$current + 1])), $current + 2];
        } elseif ($size === 31) {
            $result = ($current + 3 > $bufLen)
                ? [-1, $bufLen]
                : [
                    65821 + ((ord($content[$current]) << 16)
                        | (ord($content[$current + 1]) << 8)
                        | ord($content[$current + 2])),
                    $current + 3,
                ];
        }

        return $result;
    }

    /**
     * @param array{depth: int, visited: array<int, true>, treeSize: int} $state
     * @return array{0: mixed, 1: int}
     */
    private function decodePointer(
        string $content,
        int $bufLen,
        int $ctrl,
        int $pSize,
        int $current,
        array $state
    ): array {
        $needed = $pSize + 1;
        if ($current + $needed > $bufLen) {
            return [null, $bufLen];
        }
        $b1 = ord($content[$current]);
        if ($pSize === 0) {
            $ptr = (($ctrl & 0x07) << 8) | $b1;
            $current += 1;
        } elseif ($pSize === 1) {
            $ptr = 2048 + ((($ctrl & 0x07) << 16) | ($b1 << 8) | ord($content[$current + 1]));
            $current += 2;
        } elseif ($pSize === 2) {
            $ptr = 526336 + ((($ctrl & 0x07) << 24) | ($b1 << 16)
                | (ord($content[$current + 1]) << 8) | ord($content[$current + 2]));
            $current += 3;
        } else {
            $ptr = ($b1 << 24) | (ord($content[$current + 1]) << 16)
                | (ord($content[$current + 2]) << 8) | ord($content[$current + 3]);
            $current += 4;
        }

        $targetOffset = $state['treeSize'] + 16 + $ptr;
        $visited = $state['visited'];
        if (isset($visited[$targetOffset]) || $targetOffset < 0 || $targetOffset >= $bufLen) {
            return [null, $current];
        }
        $visited[$targetOffset] = true;
        $decoded = $this->decodeData(
            $content,
            $bufLen,
            $state['treeSize'],
            $targetOffset,
            $state['depth'] + 1,
            $visited
        );

        return [$decoded[0], $current];
    }

    /**
     * @param array{depth: int, visited: array<int, true>, treeSize: int} $state
     * @return array{0: mixed, 1: int}
     */
    private function decodeValueByType(
        string $content,
        int $bufLen,
        int $type,
        int $size,
        int $current,
        array $state
    ): array {
        return match ($type) {
            2, 4 => $current + $size <= $bufLen
                ? [substr($content, $current, $size), $current + $size]
                : [null, $bufLen],
            3 => $this->decodeDouble($content, $bufLen, $current),
            5, 6, 9, 10 => $this->decodeUint($content, $bufLen, $size, $current),
            7 => $this->decodeMap(
                $content,
                $bufLen,
                $state['treeSize'],
                $size,
                $current,
                $state['depth'],
                $state['visited']
            ),
            8 => $this->decodeInt32($content, $bufLen, $size, $current),
            11 => $this->decodeArray(
                $content,
                $bufLen,
                $state['treeSize'],
                $size,
                $current,
                $state['depth'],
                $state['visited']
            ),
            14 => [$size === 1, $current],
            15 => $this->decodeFloat($content, $bufLen, $current),
            default => [null, min($bufLen, $current + $size)],
        };
    }

    /** @return array{0: float, 1: int} */
    private function decodeDouble(string $content, int $bufLen, int $current): array
    {
        if ($current + 8 > $bufLen) {
            return [0.0, $bufLen];
        }
        $unpacked = unpack('E', substr($content, $current, 8));
        $val = is_array($unpacked) ? ($unpacked[1] ?? 0.0) : 0.0;

        return [(float) $val, $current + 8];
    }

    /** @return array{0: float, 1: int} */
    private function decodeFloat(string $content, int $bufLen, int $current): array
    {
        if ($current + 4 > $bufLen) {
            return [0.0, $bufLen];
        }
        $unpacked = unpack('G', substr($content, $current, 4));
        $val = is_array($unpacked) ? ($unpacked[1] ?? 0.0) : 0.0;

        return [(float) $val, $current + 4];
    }

    /** @return array{0: int, 1: int} */
    private function decodeUint(string $content, int $bufLen, int $size, int $current): array
    {
        if ($size > 8 || $current + $size > $bufLen) {
            return [0, $bufLen];
        }
        $val = 0;
        for ($i = 0; $i < $size; ++$i) {
            $val = ($val << 8) | ord($content[$current + $i]);
        }

        return [$val, $current + $size];
    }

    /** @return array{0: int, 1: int} */
    private function decodeInt32(string $content, int $bufLen, int $size, int $current): array
    {
        if ($size > 4 || $current + $size > $bufLen) {
            return [0, $bufLen];
        }
        $val = 0;
        for ($i = 0; $i < $size; ++$i) {
            $val = ($val << 8) | ord($content[$current + $i]);
        }
        if ($size === 4 && ($val & 0x80000000)) {
            $val -= 0x100000000;
        }

        return [$val, $current + $size];
    }

    /**
     * @param array<int, true> $visited
     * @return array{0: array<string|int, mixed>, 1: int}
     */
    private function decodeMap(
        string $content,
        int $bufLen,
        int $treeSize,
        int $size,
        int $current,
        int $depth,
        array $visited
    ): array {
        $map = [];
        for ($i = 0; $i < $size && $current < $bufLen; ++$i) {
            [$key, $current] = $this->decodeData($content, $bufLen, $treeSize, $current, $depth + 1, $visited);
            [$val, $current] = $this->decodeData($content, $bufLen, $treeSize, $current, $depth + 1, $visited);
            if (is_string($key) || is_int($key)) {
                $map[$key] = $val;
            }
        }

        return [$map, $current];
    }

    /**
     * @param array<int, true> $visited
     * @return array{0: list<mixed>, 1: int}
     */
    private function decodeArray(
        string $content,
        int $bufLen,
        int $treeSize,
        int $size,
        int $current,
        int $depth,
        array $visited
    ): array {
        $arr = [];
        for ($i = 0; $i < $size && $current < $bufLen; ++$i) {
            [$val, $current] = $this->decodeData($content, $bufLen, $treeSize, $current, $depth + 1, $visited);
            $arr[] = $val;
        }

        return [$arr, $current];
    }
}
