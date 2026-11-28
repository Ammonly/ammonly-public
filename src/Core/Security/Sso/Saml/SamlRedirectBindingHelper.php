<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Saml;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Http\SafeUriParser;
use InflateContext;
use UnexpectedValueException;

/**
 * SAML 2.0 HTTP-Redirect binding helper providing strict HTTPS endpoint validation,
 * bounded raw-DEFLATE inflation (without error suppression), and HPP-hardened query signature checks.
 */
final readonly class SamlRedirectBindingHelper
{
    private const int MAX_INFLATED_XML_BYTES = 524288;
    private const int INFLATE_CHUNK_BYTES = 8192;
    private const string ERR_INFLATE_FAILED = 'Failed to inflate SAML HTTP-Redirect LogoutRequest.';

    /** @var array<string, int> */
    private const array REDIRECT_SIGNATURE_ALGORITHMS = [
        'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256' => OPENSSL_ALGO_SHA256,
        'http://www.w3.org/2001/04/xmldsig-more#rsa-sha384' => OPENSSL_ALGO_SHA384,
        'http://www.w3.org/2001/04/xmldsig-more#rsa-sha512' => OPENSSL_ALGO_SHA512,
    ];

    /**
     * Validates that a SAML IdP redirect endpoint uses a clean `https://` URL without userinfo.
     */
    public static function assertHttpsRedirectUrl(string $rawUrl, string $fieldName): string
    {
        $trimmed = trim($rawUrl);
        $parsed = SafeUriParser::parse($trimmed);
        if (
            $parsed === null
            || $parsed->scheme !== 'https'
            || $parsed->host === null
            || $parsed->hasCredentials()
        ) {
            throw new UnexpectedValueException('SAML ' . $fieldName . ' must use a valid https:// URL.');
        }

        return $trimmed;
    }

    /**
     * Inflates a raw DEFLATE SAML HTTP-Redirect payload with a strict 512 KiB output cap.
     */
    public function inflateBoundedRawDeflate(string $compressed): string
    {
        $compressedLen = strlen($compressed);
        if ($compressedLen === 0 || $compressedLen > self::MAX_INFLATED_XML_BYTES) {
            throw new UnexpectedValueException('SAML HTTP-Redirect payload exceeds maximum compressed length.');
        }

        $inflateError = null;
        set_error_handler(static function (int $severity, string $message) use (&$inflateError): bool {
            $inflateError = $severity >= 0 ? $message : '';
            return true;
        });

        try {
            $context = inflate_init(ZLIB_ENCODING_RAW);
            if ($context === false) {
                throw new UnexpectedValueException('Failed to initialize SAML raw DEFLATE stream.');
            }

            $output = $this->inflateChunksBounded($context, $compressed, $compressedLen);
            if ($inflateError !== null) {
                throw new UnexpectedValueException(self::ERR_INFLATE_FAILED);
            }

            return $output;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Verifies a SAML 2.0 HTTP-Redirect query-string cryptographic signature with HPP defenses.
     */
    public function verifyHttpRedirectSignature(
        string $encodedSamlRequest,
        ?string $relayState,
        string $sigAlg,
        string $signatureB64,
        string $idpX509Cert,
        ?string $rawQueryString
    ): void {
        $algUri = trim($sigAlg);
        if (!isset(self::REDIRECT_SIGNATURE_ALGORITHMS[$algUri])) {
            throw new UnexpectedValueException('Unsupported SAML HTTP-Redirect SigAlg: ' . $algUri);
        }

        $sigBytes = base64_decode(trim($signatureB64), true);
        if ($sigBytes === false || $sigBytes === '') {
            throw new UnexpectedValueException('Malformed base64 SAML HTTP-Redirect Signature.');
        }

        $signedQuery = $this->buildCanonicalRedirectSignedString(
            $encodedSamlRequest,
            $relayState,
            $algUri,
            $rawQueryString
        );
        $certPem = SamlXmlSignatureVerifier::normalizeX509Certificate($idpX509Cert);
        $verified = openssl_verify($signedQuery, $sigBytes, $certPem, self::REDIRECT_SIGNATURE_ALGORITHMS[$algUri]);
        if ($verified !== 1) {
            throw new UnexpectedValueException(
                'SAML HTTP-Redirect LogoutRequest cryptographic signature verification failed.'
            );
        }
    }

    private function inflateChunksBounded(
        InflateContext $context,
        string $compressed,
        int $compressedLen
    ): string {
        $output = '';
        for ($offset = 0; $offset < $compressedLen; $offset += self::INFLATE_CHUNK_BYTES) {
            $slice = substr($compressed, $offset, self::INFLATE_CHUNK_BYTES);
            $isFinal = ($offset + self::INFLATE_CHUNK_BYTES) >= $compressedLen;
            $chunk = inflate_add($context, $slice, $isFinal ? ZLIB_FINISH : ZLIB_NO_FLUSH);
            if ($chunk === false) {
                throw new UnexpectedValueException(self::ERR_INFLATE_FAILED);
            }
            if ((strlen($output) + strlen($chunk)) > self::MAX_INFLATED_XML_BYTES) {
                throw new UnexpectedValueException(
                    'SAML HTTP-Redirect LogoutRequest exceeds maximum 512 KiB XML limit.'
                );
            }
            $output .= $chunk;
        }

        if ($output === '') {
            throw new UnexpectedValueException(self::ERR_INFLATE_FAILED);
        }

        return $output;
    }

    private function buildCanonicalRedirectSignedString(
        string $encodedSamlRequest,
        ?string $relayState,
        string $algUri,
        ?string $rawQueryString
    ): string {
        if ($rawQueryString !== null && trim($rawQueryString) !== '') {
            $rawTokens = $this->extractRawQueryTokens($rawQueryString);
            if (isset($rawTokens['SAMLRequest'], $rawTokens['SigAlg'])) {
                $this->assertRawQueryTokenConsistency($rawTokens, $encodedSamlRequest, $relayState, $algUri);
                $parts = ['SAMLRequest=' . $rawTokens['SAMLRequest']];
                if (isset($rawTokens['RelayState']) && $rawTokens['RelayState'] !== '') {
                    $parts[] = 'RelayState=' . $rawTokens['RelayState'];
                }
                $parts[] = 'SigAlg=' . $rawTokens['SigAlg'];
                return implode('&', $parts);
            }
        }

        $parts = ['SAMLRequest=' . rawurlencode(trim($encodedSamlRequest))];
        if ($relayState !== null && $relayState !== '') {
            $parts[] = 'RelayState=' . rawurlencode($relayState);
        }
        $parts[] = 'SigAlg=' . rawurlencode($algUri);

        return implode('&', $parts);
    }

    /**
     * @param array<string, string> $rawTokens
     */
    private function assertRawQueryTokenConsistency(
        array $rawTokens,
        string $encodedSamlRequest,
        ?string $relayState,
        string $algUri
    ): void {
        if (
            !hash_equals(trim($encodedSamlRequest), rawurldecode($rawTokens['SAMLRequest']))
            || !hash_equals($algUri, rawurldecode($rawTokens['SigAlg']))
        ) {
            throw new UnexpectedValueException(
                'SAML HTTP-Redirect raw query parameters mismatch parsed values (HPP blocked).'
            );
        }
        $rawRelay = isset($rawTokens['RelayState']) ? rawurldecode($rawTokens['RelayState']) : '';
        $parsedRelay = $relayState ?? '';
        if ($rawRelay !== '' && !hash_equals($parsedRelay, $rawRelay)) {
            throw new UnexpectedValueException(
                'SAML HTTP-Redirect RelayState query parameter mismatch (HPP blocked).'
            );
        }
    }

    /**
     * @return array<string, string>
     */
    private function extractRawQueryTokens(string $rawQueryString): array
    {
        $tokens = [];
        $seenKeys = [];
        foreach (explode('&', ltrim($rawQueryString, '?')) as $pair) {
            if ($pair === '' || !str_contains($pair, '=')) {
                continue;
            }
            [$rawKey, $rawVal] = explode('=', $pair, 2);
            $decodedKey = rawurldecode($rawKey);
            if (!in_array($decodedKey, ['SAMLRequest', 'RelayState', 'SigAlg', 'Signature'], true)) {
                continue;
            }
            if (isset($seenKeys[$decodedKey])) {
                throw new UnexpectedValueException(
                    'Duplicate SAML HTTP-Redirect query parameter rejected: ' . $decodedKey
                );
            }
            $seenKeys[$decodedKey] = true;
            if ($decodedKey !== 'Signature') {
                $tokens[$decodedKey] = $rawVal;
            }
        }

        return $tokens;
    }
}
