<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Multi-Domain UiType Transformer.
 *
 * Handles UiType: multi_domain (and aliases domains_input, multi_domains).
 * Read: formats JSON-stored or delimiter-separated domain array into comma-separated display string.
 * Write: parses input, strips protocols/paths/emails, strictly validates FQDN format, drops invalid
 * candidates, and serializes valid domains as JSON.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class MultiDomainTransformer implements UiTypeTransformerInterface
{
    /** Strict RFC 1035 / RFC 1123 domain regex pattern. */
    public const string DOMAIN_REGEX =
        '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD';

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, ['multi_domain', 'domains_input', 'multi_domains'], true);
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '' || $rawValue === '[]') {
            return '';
        }

        $domains = $this->parseDomainList($rawValue);

        return implode(', ', $domains);
    }

    /**
     * Extracts and strictly validates domain list from input value, dropping invalid candidates.
     *
     * @param mixed $inputValue
     * @return array<string, bool>
     */
    private function extractValidDomains(mixed $inputValue): array
    {
        $rawList = $this->parseDomainList($inputValue);
        $processed = [];

        foreach ($rawList as $candidate) {
            $candidateStr = trim((string) $candidate);
            if ($candidateStr === '') {
                continue;
            }
            $normalized = $this->normalizeAndValidateDomain($candidateStr);
            if ($normalized !== null) {
                $processed[$normalized] = true;
            }
        }

        return $processed;
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): ?string
    {
        if ($inputValue === null || $inputValue === '' || $inputValue === [] || $inputValue === '[]') {
            return null;
        }

        $processed = $this->extractValidDomains($inputValue);
        if ($processed === []) {
            return null;
        }

        return (string) json_encode(array_keys($processed), JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<mixed> $items
     * @return list<string>
     */
    private function parseScalarItems(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            if (is_scalar($item)) {
                $result[] = (string) $item;
            }
        }

        return $result;
    }

    /** @return list<string>|null */
    private function parseJsonDomainList(string $trimmed): ?array
    {
        if (!str_starts_with($trimmed, '[') || !str_ends_with($trimmed, ']')) {
            return null;
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $this->parseScalarItems($decoded) : null;
    }

    /**
     * Parses mixed raw input into a list of string domain tokens.
     *
     * @param mixed $input Input value (array, JSON string, or delimiter-separated string).
     * @return list<string> Extracted token strings.
     */
    public function parseDomainList(mixed $input): array
    {
        if (is_array($input)) {
            return $this->parseScalarItems($input);
        }

        if (!is_string($input)) {
            return [];
        }

        return $this->parseStringDomainList($input);
    }

    /** @return list<string> */
    private function parseStringDomainList(string $input): array
    {
        $trimmed = trim($input);
        $jsonParsed = $this->parseJsonDomainList($trimmed);
        if ($jsonParsed !== null) {
            return $jsonParsed;
        }

        $tokens = preg_split('/[,;\s]+/', $trimmed);

        return $tokens !== false
            ? array_values(array_filter($tokens, static fn(string $t): bool => $t !== ''))
            : [];
    }

    /**
     * Cleans, normalizes, and strictly validates a single domain string.
     *
     * @param string $domain Candidate domain token.
     * @return string|null Normalized lowercase domain if valid, null otherwise.
     */
    public function normalizeAndValidateDomain(string $domain): ?string
    {
        $clean = trim(mb_strtolower($domain));
        if ($clean === '') {
            return null;
        }

        $clean = (string) preg_replace('#^https?://#i', '', $clean);
        $clean = (string) preg_replace('#[/:\?\#].*$#', '', $clean);
        $clean = (string) preg_replace('#^.*@#', '', $clean);
        $clean = rtrim($clean, '.');

        if ($clean === '' || strlen($clean) > 253 || preg_match(self::DOMAIN_REGEX, $clean) !== 1) {
            return null;
        }

        return $clean;
    }
}
