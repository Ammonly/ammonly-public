<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Oidc;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mfa\WebAuthn\CoseKeyToPemConverter;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Cryptographic JWS / OIDC ID Token verifier enforcing asymmetric algorithms ONLY
 * (`RS256`, `RS384`, `RS512`, `ES256`, `ES384`, `EdDSA`) and strictly rejecting `none` / `HS*`.
 */
final class JwtSignatureVerifier
{
    /** @var list<string> Explicitly whitelisted asymmetric JWS algorithms. */
    private const array ALLOWED_ALGORITHMS = ['RS256', 'RS384', 'RS512', 'ES256', 'ES384', 'EdDSA'];

    /**
     * Verifies a compact JWS (`header.payload.signature`) against an IdP JWKS keyset.
     *
     * @param list<array<string, mixed>> $jwksKeys
     * @return array{header: array<string, mixed>, claims: array<string, mixed>}
     */
    public function verify(string $jwt, array $jwksKeys): array
    {
        $parts = explode('.', trim($jwt));
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new UnexpectedValueException('Malformed JWT structure or empty JWS signature.');
        }

        $header = $this->decodeJsonSegment($parts[0], 'header');
        $claims = $this->decodeJsonSegment($parts[1], 'payload');
        $signature = self::base64UrlDecode($parts[2]);
        if ($signature === '') {
            throw new UnexpectedValueException('Empty decoded JWT signature.');
        }

        $alg = is_string($header['alg'] ?? null) ? $header['alg'] : '';
        if (!in_array($alg, self::ALLOWED_ALGORITHMS, true)) {
            throw new UnexpectedValueException('Forbidden or unsupported JWT signing algorithm: ' . $alg);
        }

        $kid = is_string($header['kid'] ?? null) && $header['kid'] !== '' ? $header['kid'] : null;
        $jwk = $this->selectMatchingJwk($jwksKeys, $alg, $kid);

        $signingInput = $parts[0] . '.' . $parts[1];
        if (!$this->verifySignatureWithJwk($signingInput, $signature, $alg, $jwk)) {
            throw new UnexpectedValueException('JWT cryptographic signature verification failed.');
        }

        return [
            'header' => $header,
            'claims' => $claims,
        ];
    }

    /**
     * @param list<array<string, mixed>> $jwksKeys
     * @return array<string, mixed>
     */
    private function selectMatchingJwk(array $jwksKeys, string $alg, ?string $kid): array
    {
        if ($jwksKeys === []) {
            throw new UnexpectedValueException('JWKS keyset is empty.');
        }

        $expectedKty = $this->expectedKeyType($alg);
        if ($kid !== null) {
            return $this->findMatchingKeyById($jwksKeys, $kid, $alg, $expectedKty);
        }

        $candidates = [];
        foreach ($jwksKeys as $key) {
            $use = is_string($key['use'] ?? null) ? $key['use'] : 'sig';
            if ($use === 'sig' && ($key['kty'] ?? '') === $expectedKty) {
                $candidates[] = $key;
            }
        }

        if (count($candidates) !== 1) {
            throw new UnexpectedValueException('Ambiguous or missing JWK signing key when JWT header omits kid.');
        }

        $this->assertJwkCompatible($candidates[0], $alg, $expectedKty);

        return $candidates[0];
    }

    /**
     * @param list<array<string, mixed>> $jwksKeys
     * @return array<string, mixed>
     */
    private function findMatchingKeyById(array $jwksKeys, string $kid, string $alg, string $expectedKty): array
    {
        foreach ($jwksKeys as $key) {
            $use = is_string($key['use'] ?? null) ? $key['use'] : 'sig';
            if ($use === 'sig' && is_string($key['kid'] ?? null) && hash_equals($key['kid'], $kid)) {
                $this->assertJwkCompatible($key, $alg, $expectedKty);
                return $key;
            }
        }

        throw new UnknownJwkKeyIdException('JWT key ID "' . $kid . '" was not found in JWKS.');
    }

    /**
     * @param array<string, mixed> $jwk
     */
    private function assertJwkCompatible(array $jwk, string $alg, string $expectedKty): void
    {
        if (($jwk['kty'] ?? '') !== $expectedKty) {
            throw new UnexpectedValueException('JWK kty does not match JWT algorithm ' . $alg . '.');
        }
        if (is_string($jwk['alg'] ?? null) && $jwk['alg'] !== '' && $jwk['alg'] !== $alg) {
            throw new UnexpectedValueException('JWK alg restriction conflicts with JWT header alg.');
        }
    }

    /**
     * @param array<string, mixed> $jwk
     */
    private function verifySignatureWithJwk(string $signingInput, string $signature, string $alg, array $jwk): bool
    {
        if ($alg === 'EdDSA') {
            if (!function_exists('sodium_crypto_sign_verify_detached')) {
                throw new UnexpectedValueException('EdDSA JWT verification requires the PHP sodium extension.');
            }
            $x = is_string($jwk['x'] ?? null) ? self::base64UrlDecode($jwk['x']) : '';
            if (($jwk['crv'] ?? '') !== 'Ed25519' || strlen($x) !== 32 || strlen($signature) !== 64) {
                throw new UnexpectedValueException('Invalid Ed25519 JWK or signature length.');
            }
            return sodium_crypto_sign_verify_detached($signature, $signingInput, $x);
        }

        $pem = $this->jwkToPem($jwk, $alg);
        $opensslAlg = match ($alg) {
            'RS256', 'ES256' => OPENSSL_ALGO_SHA256,
            'RS384', 'ES384' => OPENSSL_ALGO_SHA384,
            'RS512'          => OPENSSL_ALGO_SHA512,
            default          => throw new InvalidArgumentException('Unsupported OpenSSL algorithm: ' . $alg),
        };

        $derOrRawSig = match ($alg) {
            'ES256' => CoseKeyToPemConverter::ecdsaJoseToDer($signature, 32),
            'ES384' => CoseKeyToPemConverter::ecdsaJoseToDer($signature, 48),
            default => $signature,
        };

        return openssl_verify($signingInput, $derOrRawSig, $pem, $opensslAlg) === 1;
    }

    /**
     * @param array<string, mixed> $jwk
     */
    private function jwkToPem(array $jwk, string $alg): string
    {
        $x5cPem = $this->extractX5cCertificatePem($jwk);
        if ($x5cPem !== null) {
            return $x5cPem;
        }

        if (str_starts_with($alg, 'RS')) {
            $n = is_string($jwk['n'] ?? null) ? self::base64UrlDecode($jwk['n']) : '';
            $e = is_string($jwk['e'] ?? null) ? self::base64UrlDecode($jwk['e']) : '';
            return CoseKeyToPemConverter::rsaModExpToPem($n, $e);
        }

        $curve = $alg === 'ES384' ? 'P-384' : 'P-256';
        if (is_string($jwk['crv'] ?? null) && $jwk['crv'] !== $curve) {
            throw new UnexpectedValueException('JWK EC curve does not match ' . $alg . '.');
        }
        $x = is_string($jwk['x'] ?? null) ? self::base64UrlDecode($jwk['x']) : '';
        $y = is_string($jwk['y'] ?? null) ? self::base64UrlDecode($jwk['y']) : '';

        return CoseKeyToPemConverter::ecPointToPem($x, $y, $curve);
    }

    /**
     * @param array<string, mixed> $jwk
     */
    private function extractX5cCertificatePem(array $jwk): ?string
    {
        $firstCert = is_array($jwk['x5c'] ?? null) ? ($jwk['x5c'][0] ?? null) : null;
        if (!is_string($firstCert)) {
            return null;
        }

        $cleanCert = preg_replace('/\s+/', '', $firstCert) ?? '';

        return $cleanCert !== ''
            ? "-----BEGIN CERTIFICATE-----\n" . chunk_split($cleanCert, 64, "\n") . "-----END CERTIFICATE-----\n"
            : null;
    }

    private function expectedKeyType(string $alg): string
    {
        return match ($alg) {
            'RS256', 'RS384', 'RS512' => 'RSA',
            'ES256', 'ES384'          => 'EC',
            'EdDSA'                   => 'OKP',
            default                   => throw new InvalidArgumentException('Unsupported algorithm: ' . $alg),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonSegment(string $segment, string $label): array
    {
        $decodedBytes = self::base64UrlDecode($segment);
        $data = json_decode($decodedBytes, true);
        if (!is_array($data)) {
            throw new UnexpectedValueException('Malformed JWT ' . $label . ' JSON segment.');
        }

        return $data;
    }

    public static function base64UrlDecode(string $input): string
    {
        $remainder = strlen($input) % 4;
        $padded = $remainder > 0 ? $input . str_repeat('=', 4 - $remainder) : $input;
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);
        if ($decoded === false) {
            throw new UnexpectedValueException('Invalid base64url encoding in JWT segment.');
        }

        return $decoded;
    }

    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
