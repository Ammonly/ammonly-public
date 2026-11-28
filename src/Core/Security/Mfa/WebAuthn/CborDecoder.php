<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa\WebAuthn;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Deterministic RFC 8949 CBOR decoder for WebAuthn attestation objects and COSE public keys.
 */
final class CborDecoder
{
    private const int MAX_DEPTH = 16;

    /**
     * Decodes a complete CBOR binary buffer and returns the PHP representation.
     */
    public static function decode(string $bytes): mixed
    {
        if ($bytes === '') {
            throw new InvalidArgumentException('Cannot decode empty CBOR buffer.');
        }

        [$value, ] = self::decodeWithOffset($bytes, 0, 0);

        return $value;
    }

    /**
     * Decodes a single CBOR item starting at `$offset` and returns `[decodedValue, nextOffset]`.
     *
     * @return array{0: mixed, 1: int}
     */
    public static function decodeWithOffset(string $bytes, int $offset = 0, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('CBOR nesting depth exceeds maximum allowed limit.');
        }

        $totalLen = strlen($bytes);
        if ($offset < 0 || $offset >= $totalLen) {
            throw new InvalidArgumentException('CBOR read offset out of bounds.');
        }

        $initial = ord($bytes[$offset]);
        $offset++;
        $majorType = ($initial >> 5) & 0x07;
        $additionalInfo = $initial & 0x1F;

        [$argValue, $offset] = self::readLengthOrInt($bytes, $offset, $additionalInfo);

        return match ($majorType) {
            0 => [$argValue, $offset],
            1 => [-1 - $argValue, $offset],
            2 => self::readSlice($bytes, $offset, $argValue),
            3 => self::readSlice($bytes, $offset, $argValue),
            4 => self::readList($bytes, $offset, $argValue, $depth + 1),
            5 => self::readMap($bytes, $offset, $argValue, $depth + 1),
            7 => [self::decodeSimple($additionalInfo), $offset],
            default => throw new InvalidArgumentException('Unsupported CBOR major type: ' . $majorType),
        };
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function readLengthOrInt(string $bytes, int $offset, int $additionalInfo): array
    {
        if ($additionalInfo < 24) {
            return [$additionalInfo, $offset];
        }

        return match ($additionalInfo) {
            24 => [self::readUint($bytes, $offset, 1), $offset + 1],
            25 => [self::readUint($bytes, $offset, 2), $offset + 2],
            26 => [self::readUint($bytes, $offset, 4), $offset + 4],
            27 => [self::readUint($bytes, $offset, 8), $offset + 8],
            default => throw new InvalidArgumentException('Indefinite or reserved CBOR length not allowed.'),
        };
    }

    private static function readUint(string $bytes, int $offset, int $width): int
    {
        if ($offset + $width > strlen($bytes)) {
            throw new InvalidArgumentException('Truncated CBOR integer header.');
        }
        if ($width === 8 && (ord($bytes[$offset]) & 0x80) !== 0) {
            throw new InvalidArgumentException('CBOR 64-bit unsigned integer exceeds signed 64-bit integer range.');
        }

        $result = 0;
        for ($i = 0; $i < $width; $i++) {
            $result = ($result << 8) | ord($bytes[$offset + $i]);
        }

        return $result;
    }

    /**
     * @return array{0: string, 1: int}
     */
    private static function readSlice(string $bytes, int $offset, int $length): array
    {
        if ($length < 0 || $offset + $length > strlen($bytes)) {
            throw new InvalidArgumentException('Truncated CBOR byte/text string.');
        }

        return [substr($bytes, $offset, $length), $offset + $length];
    }

    /**
     * @return array{0: list<mixed>, 1: int}
     */
    private static function readList(string $bytes, int $offset, int $count, int $depth): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            [$item, $offset] = self::decodeWithOffset($bytes, $offset, $depth);
            $items[] = $item;
        }

        return [$items, $offset];
    }

    /**
     * @return array{0: array<int|string, mixed>, 1: int}
     */
    private static function readMap(string $bytes, int $offset, int $count, int $depth): array
    {
        $map = [];
        for ($i = 0; $i < $count; $i++) {
            [$key, $offset] = self::decodeWithOffset($bytes, $offset, $depth);
            [$val, $offset] = self::decodeWithOffset($bytes, $offset, $depth);
            if (!is_int($key) && !is_string($key)) {
                throw new InvalidArgumentException('CBOR map keys must be integers or strings.');
            }
            $map[$key] = $val;
        }

        return [$map, $offset];
    }

    private static function decodeSimple(int $additionalInfo): ?bool
    {
        return match ($additionalInfo) {
            20 => false,
            21 => true,
            22, 23 => null,
            default => throw new InvalidArgumentException('Unsupported CBOR simple value: ' . $additionalInfo),
        };
    }
}
