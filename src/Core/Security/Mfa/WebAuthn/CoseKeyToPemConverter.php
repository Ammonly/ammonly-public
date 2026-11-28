<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa\WebAuthn;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Converts COSE (RFC 9052) and JWK (RFC 7517) public keys into OpenSSL SubjectPublicKeyInfo PEM,
 * and converts JOSE raw R||S ECDSA signatures into ASN.1 DER format.
 */
final class CoseKeyToPemConverter
{
    public const int ALG_ES256 = -7;
    public const int ALG_ES384 = -35;
    public const int ALG_EDDSA = -8;
    public const int ALG_RS256 = -257;

    /**
     * Converts a decoded COSE key map into `[pemString, coseAlg]`.
     *
     * @param array<int|string, mixed> $coseKey
     * @return array{0: string, 1: int}
     */
    public static function coseToPem(array $coseKey): array
    {
        $kty = isset($coseKey[1]) ? (int) $coseKey[1] : 0;
        $alg = isset($coseKey[3]) ? (int) $coseKey[3] : 0;

        return match (true) {
            $kty === 2 && ($alg === self::ALG_ES256 || $alg === self::ALG_ES384) => self::ecCoseToPem($coseKey, $alg),
            $kty === 3 && $alg === self::ALG_RS256 => self::rsaCoseToPem($coseKey),
            $kty === 1 && $alg === self::ALG_EDDSA => self::okpCoseToPem($coseKey),
            default => throw new InvalidArgumentException('Unsupported COSE key type or algorithm.'),
        };
    }

    /**
     * @param array<int|string, mixed> $coseKey
     * @return array{0: string, 1: int}
     */
    private static function ecCoseToPem(array $coseKey, int $alg): array
    {
        $crv = isset($coseKey[-1]) ? (int) $coseKey[-1] : 0;
        $x = is_string($coseKey[-2] ?? null) ? $coseKey[-2] : '';
        $y = is_string($coseKey[-3] ?? null) ? $coseKey[-3] : '';
        $curve = match ($crv) {
            1 => 'P-256',
            2 => 'P-384',
            default => throw new InvalidArgumentException('Unsupported COSE EC curve: ' . $crv),
        };

        return [self::ecPointToPem($x, $y, $curve), $alg];
    }

    /**
     * @param array<int|string, mixed> $coseKey
     * @return array{0: string, 1: int}
     */
    private static function rsaCoseToPem(array $coseKey): array
    {
        $n = is_string($coseKey[-1] ?? null) ? $coseKey[-1] : '';
        $e = is_string($coseKey[-2] ?? null) ? $coseKey[-2] : '';

        return [self::rsaModExpToPem($n, $e), self::ALG_RS256];
    }

    /**
     * @param array<int|string, mixed> $coseKey
     * @return array{0: string, 1: int}
     */
    private static function okpCoseToPem(array $coseKey): array
    {
        $crv = isset($coseKey[-1]) ? (int) $coseKey[-1] : 0;
        $x = is_string($coseKey[-2] ?? null) ? $coseKey[-2] : '';
        if ($crv !== 6) {
            throw new InvalidArgumentException('Only Ed25519 OKP curve is supported.');
        }

        return [self::ed25519ToPem($x), self::ALG_EDDSA];
    }

    /**
     * Converts uncompressed EC coordinates (P-256 or P-384) into SubjectPublicKeyInfo PEM.
     */
    public static function ecPointToPem(string $x, string $y, string $curve = 'P-256'): string
    {
        [$expectedLen, $curveOid] = match ($curve) {
            'P-256' => [32, "\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07"],
            'P-384' => [48, "\x06\x05\x2b\x81\x04\x00\x22"],
            default => throw new InvalidArgumentException('Unsupported EC curve: ' . $curve),
        };

        if (strlen($x) !== $expectedLen || strlen($y) !== $expectedLen) {
            throw new InvalidArgumentException('Invalid EC coordinate byte length for ' . $curve);
        }

        $ecPublicKeyOid = "\x06\x07\x2a\x86\x48\xce\x3d\x02\x01";
        $algIdentifier = self::asn1Sequence($ecPublicKeyOid . $curveOid);
        $bitString = self::asn1BitString("\x04" . $x . $y);
        $spki = self::asn1Sequence($algIdentifier . $bitString);

        return self::derToPem($spki);
    }

    /**
     * Converts RSA modulus (`n`) and public exponent (`e`) into SubjectPublicKeyInfo PEM.
     */
    public static function rsaModExpToPem(string $n, string $e): string
    {
        $nTrimmed = ltrim($n, "\x00");
        $eTrimmed = ltrim($e, "\x00");
        if (strlen($nTrimmed) < 128 || $eTrimmed === '') {
            throw new InvalidArgumentException('RSA modulus must be at least 1024 bits and exponent non-empty.');
        }

        $rsaPubKey = self::asn1Sequence(self::asn1Integer($nTrimmed) . self::asn1Integer($eTrimmed));
        $rsaEncryptionAlg = self::asn1Sequence("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
        $spki = self::asn1Sequence($rsaEncryptionAlg . self::asn1BitString($rsaPubKey));

        return self::derToPem($spki);
    }

    /**
     * Converts a 32-byte Ed25519 public key into SubjectPublicKeyInfo PEM.
     */
    public static function ed25519ToPem(string $publicKeyBytes): string
    {
        if (strlen($publicKeyBytes) !== 32) {
            throw new InvalidArgumentException('Ed25519 public key must be exactly 32 bytes.');
        }

        $ed25519Alg = self::asn1Sequence("\x06\x03\x2b\x65\x70");
        $spki = self::asn1Sequence($ed25519Alg . self::asn1BitString($publicKeyBytes));

        return self::derToPem($spki);
    }

    /**
     * Converts a JOSE raw `R || S` ECDSA signature into ASN.1 DER `SEQUENCE { INTEGER r, INTEGER s }`.
     */
    public static function ecdsaJoseToDer(string $rawSignature, int $partLength = 32): string
    {
        if (strlen($rawSignature) !== $partLength * 2) {
            throw new InvalidArgumentException('Invalid raw ECDSA signature length.');
        }

        $r = ltrim(substr($rawSignature, 0, $partLength), "\x00");
        $s = ltrim(substr($rawSignature, $partLength, $partLength), "\x00");
        $rBytes = $r === '' ? "\x00" : $r;
        $sBytes = $s === '' ? "\x00" : $s;

        return self::asn1Sequence(self::asn1Integer($rBytes) . self::asn1Integer($sBytes));
    }

    private static function asn1Sequence(string $content): string
    {
        return "\x30" . self::asn1Length(strlen($content)) . $content;
    }

    private static function asn1BitString(string $content): string
    {
        $payload = "\x00" . $content;
        return "\x03" . self::asn1Length(strlen($payload)) . $payload;
    }

    private static function asn1Integer(string $positiveBytes): string
    {
        $padded = (ord($positiveBytes[0]) & 0x80) !== 0 ? "\x00" . $positiveBytes : $positiveBytes;
        return "\x02" . self::asn1Length(strlen($padded)) . $padded;
    }

    private static function asn1Length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $temp = '';
        $rem = $length;
        while ($rem > 0) {
            $temp = chr($rem & 0xFF) . $temp;
            $rem >>= 8;
        }

        return chr(0x80 | strlen($temp)) . $temp;
    }

    private static function derToPem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }
}
