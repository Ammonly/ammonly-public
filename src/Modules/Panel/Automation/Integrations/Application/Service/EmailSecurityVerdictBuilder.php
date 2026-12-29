<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\SecurityCheckResult;

/**
 * Consolidates domain (SPF/DKIM/DMARC/CERT.PL/DBL), IP (RBL/AbuseIPDB/VirusTotal),
 * and URL security check results into a 4-tier severity verdict (`safe`, `inconclusive`,
 * `warning`, `danger`) with structured localization tokens for Webmail banners.
 */
final readonly class EmailSecurityVerdictBuilder
{
    /**
     * @param array<string, mixed> $results
     * @return array<string, mixed>
     */
    public function build(array $results, int $totalItems, int $cachedHits): array
    {
        $domainResult = ($results['domain'] ?? null) instanceof SecurityCheckResult ? $results['domain'] : null;
        $ipResult = ($results['ip'] ?? null) instanceof SecurityCheckResult ? $results['ip'] : null;
        /** @var list<SecurityCheckResult> $urlResults */
        $urlResults = array_values(array_filter(
            (array) ($results['urls'] ?? []),
            static fn(mixed $r): bool => $r instanceof SecurityCheckResult
        ));

        $threats = [];
        $warnings = [];
        $inconclusiveDomain = '';
        $this->classifyDomainResult($domainResult, $threats, $warnings, $inconclusiveDomain);
        $this->classifyFinding($ipResult, $threats, $warnings);
        foreach ($urlResults as $uRes) {
            $this->classifyFinding($uRes, $threats, $warnings);
        }

        $totalUrls = count($urlResults);
        $meta = $this->resolvePresentation($threats, $warnings, $inconclusiveDomain, $totalUrls);
        $checkedDomain = $inconclusiveDomain;
        if ($checkedDomain === '' && $domainResult !== null) {
            $checkedDomain = $domainResult->target;
        }

        return [
            'is_safe'            => $meta['is_safe'],
            'status'             => $meta['status'],
            'badge_class'        => $meta['badge_class'],
            'icon'               => $meta['icon'],
            'headline'           => $meta['headline'],
            'headline_type'      => $meta['headline_type'],
            'checked_domain'     => $checkedDomain,
            'primary_finding'    => $meta['primary_finding'],
            'url_count'          => $totalUrls,
            'threats'            => $threats,
            'warnings'           => $warnings,
            'total_items'        => $totalItems,
            'cached_items_count' => $cachedHits,
            'from_cache'         => $totalItems > 0 && $cachedHits === $totalItems,
            'domain_result'      => $domainResult?->toArray(),
            'ip_result'          => $ipResult?->toArray(),
            'url_results'        => array_map(static fn(SecurityCheckResult $r): array => $r->toArray(), $urlResults),
        ];
    }

    /**
     * @param list<string> $threats
     * @param list<string> $warnings
     */
    private function classifyDomainResult(
        ?SecurityCheckResult $domainResult,
        array &$threats,
        array &$warnings,
        string &$inconclusiveDomain,
    ): void {
        if ($domainResult === null || $domainResult->isSafe) {
            return;
        }
        if ($domainResult->status === 'dangerous') {
            $threats[] = $domainResult->summary;
        } elseif ($this->isInconclusiveSpfOnly($domainResult)) {
            $inconclusiveDomain = $domainResult->target;
        } else {
            $warnings[] = $domainResult->summary;
        }
    }

    /**
     * @param list<string> $threats
     * @param list<string> $warnings
     */
    private function classifyFinding(?SecurityCheckResult $res, array &$threats, array &$warnings): void
    {
        if ($res === null || $res->isSafe) {
            return;
        }
        if ($res->status === 'dangerous') {
            $threats[] = $res->summary;
        } else {
            $warnings[] = $res->summary;
        }
    }

    private function isInconclusiveSpfOnly(SecurityCheckResult $domainResult): bool
    {
        return $domainResult->type === 'spf_dkim'
            && $domainResult->status === 'suspicious'
            && ($domainResult->details['spf_status'] ?? '') === 'unverified'
            && ($domainResult->details['dkim_status'] ?? '') !== 'fail';
    }

    /**
     * @param list<string> $threats
     * @param list<string> $warnings
     * @return array{
     *     is_safe: bool,
     *     status: string,
     *     badge_class: string,
     *     icon: string,
     *     headline: string,
     *     headline_type: string,
     *     primary_finding: string
     * }
     */
    private function resolvePresentation(
        array $threats,
        array $warnings,
        string $inconclusiveDomain,
        int $totalUrls,
    ): array {
        if ($threats !== []) {
            return $this->buildVerdictMeta(
                false,
                'danger',
                'danger',
                'bi-shield-fill-exclamation',
                "Threat detected: {$threats[0]}",
                'threat',
                $threats[0]
            );
        }

        if ($warnings !== []) {
            $meta = $this->buildVerdictMeta(
                false,
                'warning',
                'warning',
                'bi-shield-exclamation',
                "Security warning: {$warnings[0]}",
                'warning',
                $warnings[0]
            );
        } elseif ($inconclusiveDomain !== '') {
            $meta = $this->buildVerdictMeta(
                false,
                'inconclusive',
                'secondary',
                'bi-shield-shaded',
                "No threats found (inconclusive SPF/DMARC for {$inconclusiveDomain})",
                'inconclusive',
                $inconclusiveDomain
            );
        } else {
            $urlMsg = $totalUrls > 0 ? "and links ({$totalUrls})" : 'no links';
            $meta = $this->buildVerdictMeta(
                true,
                'safe',
                'success',
                'bi-shield-fill-check',
                "Message verified: Sender, SPF/DKIM {$urlMsg} – secure.",
                'safe',
                ''
            );
        }

        return $meta;
    }

    /**
     * @return array{
     *     is_safe: bool,
     *     status: string,
     *     badge_class: string,
     *     icon: string,
     *     headline: string,
     *     headline_type: string,
     *     primary_finding: string
     * }
     */
    private function buildVerdictMeta(
        bool $isSafe,
        string $status,
        string $badgeClass,
        string $icon,
        string $headline,
        string $headlineType,
        string $primaryFinding,
    ): array {
        return [
            'is_safe'         => $isSafe,
            'status'          => $status,
            'badge_class'     => $badgeClass,
            'icon'            => $icon,
            'headline'        => $headline,
            'headline_type'   => $headlineType,
            'primary_finding' => $primaryFinding,
        ];
    }
}
