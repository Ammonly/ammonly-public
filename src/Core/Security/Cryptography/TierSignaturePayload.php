<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Cryptography;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ServerRequestInterface;

/**
 * Immutable canonical payload for cryptographic request signing and verification.
 *
 * @package App\Core\Security\Cryptography
 */
final readonly class TierSignaturePayload
{
    public string $httpMethod;
    public string $normalizedPath;
    public int $timestamp;
    public string $nonce;
    public string $bodyHash;
    public string $queryString;
    public string $actorTokenHash;

    /**
     * TierSignaturePayload constructor.
     *
     * @param string $httpMethod     HTTP verb (GET, POST, PUT, DELETE, PATCH).
     * @param string $normalizedPath Target endpoint URI path (e.g. /api/v1/crm/accounts).
     * @param int    $timestamp      Unix timestamp of the request.
     * @param string $nonce          Cryptographic single-use nonce.
     * @param string $bodyHash       SHA-256 hash of the request body content.
     * @param string $queryString    Raw URI query string (without leading '?').
     * @param string $actorTokenHash SHA-256 hash of X-Actor-Token when present.
     */
    public function __construct(
        string $httpMethod,
        string $normalizedPath,
        int $timestamp,
        string $nonce,
        string $bodyHash,
        string $queryString = '',
        string $actorTokenHash = ''
    ) {
        $this->httpMethod     = strtoupper(trim($httpMethod));
        $this->normalizedPath = '/' . ltrim(trim($normalizedPath), '/');
        $this->timestamp      = $timestamp;
        $this->nonce          = trim($nonce);
        $this->bodyHash       = strtolower(trim($bodyHash));
        $this->queryString    = ltrim(trim($queryString), '?');
        $this->actorTokenHash = strtolower(trim($actorTokenHash));
    }

    /**
     * Factory creating payload from raw request elements.
     *
     * @param string $method      HTTP method.
     * @param string $path        Target path.
     * @param int    $time        Timestamp.
     * @param string $nonce       Unique nonce.
     * @param string $rawBody     Raw request body string.
     * @param string $queryString Raw query string.
     * @param string $actorToken  Raw X-Actor-Token header value.
     * @return self New payload instance.
     */
    public static function fromRaw(
        string $method,
        string $path,
        int $time,
        string $nonce,
        string $rawBody,
        string $queryString = '',
        string $actorToken = ''
    ): self {
        $actorHash = trim($actorToken) !== '' ? hash('sha256', trim($actorToken)) : '';

        return new self($method, $path, $time, $nonce, hash('sha256', $rawBody), $queryString, $actorHash);
    }

    /**
     * Extracts raw or canonicalized JSON request body string for HMAC signature verification.
     */
    public static function extractSignableBody(ServerRequestInterface $request): string
    {
        $stream = $request->getBody();
        $raw = (string) $stream;
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        if ($raw !== '') {
            return $raw;
        }
        $parsed = $request->getParsedBody();

        return is_array($parsed) && $parsed !== []
            ? (string) json_encode($parsed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : '';
    }

    /**
     * Formats the canonical string to be hashed and signed.
     *
     * Format: METHOD\nPATH\nTIMESTAMP\nNONCE\nBODY_HASH[\nQUERY_STRING\nACTOR_TOKEN_HASH]
     *
     * @return string Normalized canonical representation.
     */
    public function toCanonicalString(): string
    {
        $parts = [
            $this->httpMethod,
            $this->normalizedPath,
            (string) $this->timestamp,
            $this->nonce,
            $this->bodyHash,
        ];

        if ($this->queryString !== '' || $this->actorTokenHash !== '') {
            $parts[] = $this->queryString;
            $parts[] = $this->actorTokenHash;
        }

        return implode("\n", $parts);
    }
}
