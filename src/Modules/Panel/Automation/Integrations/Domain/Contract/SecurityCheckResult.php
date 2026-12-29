<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Result data transfer object for security inspection of IP, domain or link.
 */
final readonly class SecurityCheckResult
{
    /**
     * @param string              $type       Type of inspected entity ('ip', 'domain', 'url', 'spf_dkim').
     * @param string              $target     Target value (e.g. IP address, domain name, full URL).
     * @param bool                $isSafe     Whether the target is considered clean and safe.
     * @param string              $status     Normalized status ('safe', 'suspicious', 'dangerous', 'unknown').
     * @param string              $summary    Human-readable one-line summary message.
     * @param string              $provider   Provider identifier (e.g. 'abuseipdb', 'google_safe_browsing').
     * @param array<string, mixed>$details    Detailed technical metrics and engine breakdown.
     * @param int                 $cachedTtl  Recommended cache time-to-live in seconds.
     */
    public function __construct(
        public string $type,
        public string $target,
        public bool $isSafe,
        public string $status,
        public string $summary,
        public string $provider,
        public array $details = [],
        public int $cachedTtl = 86400,
        public ?int $threatScore = null
    ) {
    }

    /**
     * Serializes result to associative array for JSON storage or API responses.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type'         => $this->type,
            'target'       => $this->target,
            'is_safe'      => $this->isSafe,
            'status'       => $this->status,
            'summary'      => $this->summary,
            'provider'     => $this->provider,
            'details'      => $this->details,
            'cached_ttl'   => $this->cachedTtl,
            'threat_score' => $this->threatScore,
        ];
    }

    /**
     * Reconstructs result object from serialized cache array.
     *
     * @param array<string, mixed> $data Serialized array data.
     * @return self
     */
    public static function fromArray(array $data): self
    {
        return new self(
            type: (string) ($data['type'] ?? 'unknown'),
            target: (string) ($data['target'] ?? ''),
            isSafe: (bool) ($data['is_safe'] ?? false),
            status: (string) ($data['status'] ?? 'unknown'),
            summary: (string) ($data['summary'] ?? ''),
            provider: (string) ($data['provider'] ?? 'unknown'),
            details: (array) ($data['details'] ?? []),
            cachedTtl: (int) ($data['cached_ttl'] ?? 86400),
            threatScore: isset($data['threat_score']) ? (int) $data['threat_score'] : null
        );
    }
}
