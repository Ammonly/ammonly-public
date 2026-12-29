<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\SecurityCheckResult;
use Closure;
use Exception;

/**
 * Native DNS & Authentication-Results Inspector for SPF, DKIM, and DMARC verification.
 */
final class DnsSpfDkimProvider
{
    private const string PROVIDER_NAME = 'DNS / SPF / DKIM Inspector';
    private const int MAX_CACHE_ENTRIES = 256;

    /** @var array<string, string|null> Bounded in-memory DNS TXT lookup cache. */
    private static array $txtCache = [];

    /** @var list<string> Lowercased trusted receiving MTA authserv-id hostnames. */
    private readonly array $trustedAuthservIds;

    /** @var Closure(string): list<string>|null Optional DNS TXT resolver for testing. */
    private readonly ?Closure $dnsTxtResolver;

    /** @var Closure(string): list<string>|null Optional DNS host-IP resolver for testing `a`/`mx` SPF mechanisms. */
    private readonly ?Closure $dnsHostIpResolver;

    /**
     * @param list<string>                        $trustedAuthservIds Trusted receiving MTA authserv-ids.
     * @param Closure(string): list<string>|null  $dnsTxtResolver     Optional DNS TXT resolver.
     * @param Closure(string): list<string>|null  $dnsHostIpResolver  Optional host A/AAAA/MX IP resolver.
     */
    public function __construct(
        array $trustedAuthservIds = [],
        ?Closure $dnsTxtResolver = null,
        ?Closure $dnsHostIpResolver = null,
    ) {
        $normalized = [];
        foreach ($trustedAuthservIds as $id) {
            $clean = strtolower(trim($id));
            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }
        $this->trustedAuthservIds = array_values(array_unique($normalized));
        $this->dnsTxtResolver = $dnsTxtResolver;
        $this->dnsHostIpResolver = $dnsHostIpResolver;
    }

    /**
     * Returns a clone with merged trusted receiving MTA authserv-id hostnames.
     *
     * @param list<string> $additionalIds
     */
    public function withTrustedAuthservIds(array $additionalIds): self
    {
        if ($additionalIds === []) {
            return $this;
        }

        return new self(
            array_merge($this->trustedAuthservIds, $additionalIds),
            $this->dnsTxtResolver,
            $this->dnsHostIpResolver
        );
    }

    /**
     * Inspects sender email domain and authentication headers for SPF, DKIM, and DMARC compliance.
     *
     * @param string                $senderDomain Sender domain name (e.g. 'company.com').
     * @param string|null           $senderIp     Optional sender IP address.
     * @param array<string, string> $headers      Email message headers.
     */
    public function inspect(string $senderDomain, ?string $senderIp = null, array $headers = []): SecurityCheckResult
    {
        $domain = strtolower(trim($senderDomain));
        if ($domain === '' || !str_contains($domain, '.')) {
            return $this->buildInvalidDomainResult($domain);
        }

        $trustedAuth = $this->parseTrustedAuthResults($headers, $domain);
        [$spfRecord, $dmarcRecord] = $trustedAuth['spf'] === 'fail'
            ? [null, null]
            : $this->queryDnsRecords($domain);

        $evaluator = new SpfRecordEvaluator(
            fn(string $host, string $prefix): ?string => $this->findTxtRecord($host, $prefix),
            $this->dnsHostIpResolver
        );
        $spfStatus = $trustedAuth['spf'] !== 'none'
            ? $trustedAuth['spf']
            : $evaluator->evaluate($spfRecord, $senderIp, $domain);
        $dkimStatus = $trustedAuth['dkim'] !== 'none' ? $trustedAuth['dkim'] : 'unknown';
        $dmarcStatus = $trustedAuth['dmarc'];

        if ($spfStatus === 'fail' || $dmarcStatus === 'fail') {
            $failContext = $trustedAuth['raw'] !== '' ? $trustedAuth['raw'] : ($spfRecord ?? '');
            return $this->buildAuthFailResult(
                $domain,
                $failContext,
                $spfStatus,
                $dkimStatus,
                $dmarcStatus
            );
        }

        $isSafe = ($spfStatus === 'pass' || $dkimStatus === 'pass')
            && $dkimStatus !== 'fail';
        $hasDmarc = $dmarcRecord !== null || $dmarcStatus === 'pass';

        return new SecurityCheckResult(
            type: 'spf_dkim',
            target: $domain,
            isSafe: $isSafe,
            status: $isSafe ? 'safe' : 'suspicious',
            summary: $this->buildVerificationSummary($domain, $isSafe, $hasDmarc),
            provider: self::PROVIDER_NAME,
            details: [
                'spf_status'   => $spfStatus,
                'spf_record'   => $spfRecord,
                'dmarc_status' => $dmarcStatus,
                'dmarc_record' => $dmarcRecord,
                'dkim_status'  => $dkimStatus,
                'sender_ip'    => $senderIp,
            ],
            cachedTtl: 43200,
            threatScore: $isSafe ? 0 : 50
        );
    }

    /**
     * @param array<string, string> $headers
     * @return array{spf: string, dkim: string, dmarc: string, raw: string}
     */
    private function parseTrustedAuthResults(array $headers, string $domain): array
    {
        $raw = trim((string) ($headers['authentication-results'] ?? ''));
        if ($raw === '') {
            return ['spf' => 'none', 'dkim' => 'none', 'dmarc' => 'none', 'raw' => ''];
        }

        $lower = strtolower($raw);
        $explicitSpfFail = preg_match('/\bspf=(fail|softfail)\b/', $lower) === 1;
        $explicitDkimFail = preg_match('/\bdkim=fail\b/', $lower) === 1;
        $explicitDmarcFail = preg_match('/\bdmarc=fail\b/', $lower) === 1;
        $rawAuthserv = trim((string) preg_replace('/\([^)]*\)/', '', explode(';', $lower, 2)[0]));
        $authservId = strtolower(trim(explode(' ', $rawAuthserv)[0]));
        $isTrustedMta = $authservId !== '' && in_array($authservId, $this->trustedAuthservIds, true);
        if (!$isTrustedMta) {
            $anyFail = $explicitSpfFail || $explicitDkimFail || $explicitDmarcFail;
            return [
                'spf'   => $explicitSpfFail ? 'fail' : 'none',
                'dkim'  => $explicitDkimFail ? 'fail' : 'none',
                'dmarc' => $explicitDmarcFail ? 'fail' : 'none',
                'raw'   => $anyFail ? $lower : '',
            ];
        }

        $dmarc = 'none';
        if ($explicitDmarcFail) {
            $dmarc = 'fail';
        } elseif (preg_match('/\bdmarc=pass\b/', $lower) === 1) {
            $dmarc = 'pass';
        }

        return [
            'spf'   => $this->extractAlignedSpfResult($lower, $domain),
            'dkim'  => $this->extractAlignedDkimResult($lower, $domain),
            'dmarc' => $dmarc,
            'raw'   => $lower,
        ];
    }

    private function extractAlignedSpfResult(string $authHeader, string $domain): string
    {
        if (preg_match('/\bspf=(fail|softfail)\b/', $authHeader) === 1) {
            return 'fail';
        }
        $result = 'none';
        if (preg_match('/\bspf=pass\b/', $authHeader) === 1) {
            $result = 'pass';
            if (preg_match('/smtp\.mailfrom=([^\s;]+)/', $authHeader, $m) === 1) {
                $mailFrom = $m[1];
                $mailDomain = str_contains($mailFrom, '@')
                    ? substr($mailFrom, (int) strrpos($mailFrom, '@') + 1)
                    : $mailFrom;
                $result = $this->isDomainAligned($mailDomain, $domain) ? 'pass' : 'none';
            }
        }

        return $result;
    }

    private function extractAlignedDkimResult(string $authHeader, string $domain): string
    {
        if (preg_match('/\bdkim=fail\b/', $authHeader) === 1) {
            return 'fail';
        }
        $aligned = preg_match('/\bdkim=pass\b/', $authHeader) === 1
            && preg_match('/header\.d=([^\s;]+)/', $authHeader, $m) === 1
            && $this->isDomainAligned($m[1], $domain);

        return $aligned ? 'pass' : 'none';
    }

    private function isDomainAligned(string $candidate, string $senderDomain): bool
    {
        $clean = rtrim(strtolower(trim($candidate, " \t\n\r\0\x0B\"'<>")), '.');
        return $clean === $senderDomain || str_ends_with($clean, '.' . $senderDomain);
    }

    private function buildInvalidDomainResult(string $domain): SecurityCheckResult
    {
        return new SecurityCheckResult(
            type: 'spf_dkim',
            target: $domain,
            isSafe: false,
            status: 'suspicious',
            summary: 'Sender domain is invalid or does not have a valid FQDN record',
            provider: self::PROVIDER_NAME,
            details: ['reason' => 'Invalid domain format'],
            cachedTtl: 3600,
            threatScore: 50
        );
    }

    private function buildAuthFailResult(
        string $domain,
        string $authHeader,
        string $spfStatus,
        string $dkimStatus,
        string $dmarcStatus,
    ): SecurityCheckResult {
        $label = $dmarcStatus === 'fail' && $spfStatus !== 'fail'
            ? "DMARC FAIL: Sender failed domain alignment policy for {$domain}"
            : "SPF FAIL: Sender server is not authorized to send on behalf of {$domain}";

        return new SecurityCheckResult(
            type: 'spf_dkim',
            target: $domain,
            isSafe: false,
            status: 'dangerous',
            summary: $label,
            provider: self::PROVIDER_NAME,
            details: [
                'spf'          => $spfStatus,
                'spf_status'   => $spfStatus,
                'dkim'         => $dkimStatus === 'unknown' ? 'none' : $dkimStatus,
                'dkim_status'  => $dkimStatus === 'unknown' ? 'none' : $dkimStatus,
                'dmarc'        => $dmarcStatus,
                'dmarc_status' => $dmarcStatus,
                'auth_header'  => $authHeader,
            ],
            cachedTtl: 43200,
            threatScore: 85
        );
    }

    private function buildVerificationSummary(string $domain, bool $isSafe, bool $hasDmarc): string
    {
        if ($isSafe) {
            $dmarcSuffix = $hasDmarc ? ', DMARC: OK' : '';
            return "Domain authorization verified (SPF: PASS{$dmarcSuffix})";
        }

        return "Inconclusive SPF/DMARC verification for domain {$domain}";
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function queryDnsRecords(string $domain): array
    {
        try {
            return [
                $this->findTxtRecord($domain, 'v=spf1'),
                $this->findTxtRecord('_dmarc.' . $domain, 'v=dmarc1'),
            ];
        } catch (Exception $e) {
            error_log($e->getMessage());
            return [null, null];
        }
    }

    private function findTxtRecord(string $hostname, string $prefix): ?string
    {
        if ($this->dnsTxtResolver !== null) {
            return $this->matchTxtPrefix(($this->dnsTxtResolver)($hostname), $prefix);
        }

        $cacheKey = $hostname . '|' . $prefix;
        if (array_key_exists($cacheKey, self::$txtCache)) {
            return self::$txtCache[$cacheKey];
        }
        if (count(self::$txtCache) >= self::MAX_CACHE_ENTRIES) {
            self::$txtCache = [];
        }

        return self::$txtCache[$cacheKey] = $this->matchTxtPrefix($this->querySystemDnsTxt($hostname), $prefix);
    }

    /**
     * @return list<string>
     */
    private function querySystemDnsTxt(string $hostname): array
    {
        set_error_handler(static fn(): bool => true);
        try {
            $records = dns_get_record($hostname, DNS_TXT);
        } finally {
            restore_error_handler();
        }
        if (!is_array($records)) {
            return [];
        }

        $texts = [];
        foreach ($records as $rec) {
            $txt = (string) ($rec['txt'] ?? $rec['entries'][0] ?? '');
            if ($txt !== '') {
                $texts[] = $txt;
            }
        }

        return $texts;
    }

    /**
     * @param list<string> $texts
     */
    private function matchTxtPrefix(array $texts, string $prefix): ?string
    {
        foreach ($texts as $txt) {
            if (str_starts_with(strtolower($txt), $prefix)) {
                return $txt;
            }
        }

        return null;
    }
}
