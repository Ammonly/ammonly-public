<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use NoDiscard;

/**
 * Immutable RFC 3986 normalized URI value object.
 *
 * Enforces PHP 8.5 #[NoDiscard] semantics on all derived transformations and projections
 * while providing normalized host (unbracketed IPv6) and scheme representations.
 *
 * @package App\Shared\Http
 */
final readonly class ParsedUri
{
    public ?string $scheme;
    public ?string $host;

    public function __construct(
        ?string $scheme = null,
        ?string $host = null,
        public ?int $port = null,
        public ?string $path = null,
        public ?string $query = null,
        public ?string $fragment = null,
        public ?string $user = null,
        public ?string $pass = null,
    ) {
        $this->scheme = $scheme !== null && $scheme !== '' ? strtolower($scheme) : null;
        $normalizedHost = $host !== null ? strtolower(trim($host, '[]')) : '';
        $this->host = $normalizedHost !== '' ? $normalizedHost : null;
    }

    /**
     * Returns a new ParsedUri instance with an updated scheme.
     */
    #[NoDiscard]
    public function withScheme(?string $scheme): self
    {
        return new self(
            scheme: $scheme,
            host: $this->host,
            port: $this->port,
            path: $this->path,
            query: $this->query,
            fragment: $this->fragment,
            user: $this->user,
            pass: $this->pass,
        );
    }

    /**
     * Returns a new ParsedUri instance with an updated path.
     */
    #[NoDiscard]
    public function withPath(?string $path): self
    {
        return new self(
            scheme: $this->scheme,
            host: $this->host,
            port: $this->port,
            path: $path,
            query: $this->query,
            fragment: $this->fragment,
            user: $this->user,
            pass: $this->pass,
        );
    }

    /**
     * Checks whether embedded userinfo credentials are present in the authority.
     */
    #[NoDiscard]
    public function hasCredentials(): bool
    {
        return ($this->user !== null && $this->user !== '')
            || ($this->pass !== null && $this->pass !== '');
    }

    /**
     * Resolves explicit port or standard default port for http/https schemes.
     */
    #[NoDiscard]
    public function effectivePort(): ?int
    {
        if ($this->port !== null) {
            return $this->port;
        }

        return match ($this->scheme) {
            'https' => 443,
            'http' => 80,
            default => null,
        };
    }

    /**
     * Builds normalized origin string (scheme://host[:port]) or null when scheme/host is absent.
     */
    #[NoDiscard]
    public function origin(): ?string
    {
        if ($this->scheme === null || $this->host === null) {
            return null;
        }

        $formattedHost = str_contains($this->host, ':') ? '[' . $this->host . ']' : $this->host;
        $portSuffix = $this->port !== null ? ':' . $this->port : '';

        return $this->scheme . '://' . $formattedHost . $portSuffix;
    }

    /**
     * Exports non-null URI components compatible with legacy parse_url() consumers.
     *
     * @return array{
     *     scheme?: string,
     *     host?: string,
     *     port?: int,
     *     user?: string,
     *     pass?: string,
     *     path?: string,
     *     query?: string,
     *     fragment?: string
     * }
     */
    #[NoDiscard]
    public function toComponents(): array
    {
        $raw = [
            'scheme' => $this->scheme,
            'host' => $this->host,
            'port' => $this->port,
            'user' => $this->user,
            'pass' => $this->pass,
            'path' => $this->path,
            'query' => $this->query,
            'fragment' => $this->fragment,
        ];

        return array_filter($raw, static fn(string|int|null $val): bool => $val !== null);
    }
}
