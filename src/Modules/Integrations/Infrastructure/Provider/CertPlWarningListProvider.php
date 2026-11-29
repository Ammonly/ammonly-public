<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Integrations\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Integrations\Domain\Contract\SecurityCheckResult;
use App\Modules\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use Exception;
use PDO;
use PDOStatement;

/**
 * CERT Polska Warning List v2 Differential Synchronizer & Subdomain-Aware Inspector.
 *
 * Stores active phishing/malware domains in `p_security_threat_feed_domains` (retiring domains
 * removed upstream) and matches both exact domains and any generated subdomains.
 */
final readonly class CertPlWarningListProvider
{
    public const string FEED_SOURCE = 'cert_pl';
    private const string PROVIDER_NAME = 'CERT Polska Warning List';
    private const string INDEX_TABLE = 'p_security_threat_feed_domains';
    private const int BATCH_INSERT_SIZE = 500;

    public function __construct(
        private ?PDO $pdo = null,
        private ?SsrfProtectionClientInterface $httpClient = null,
    ) {
    }

    public function checkDomain(string $domainOrUrl): SecurityCheckResult
    {
        $domain = $this->extractCleanDomain($domainOrUrl);
        $candidates = ($domain !== '' && $this->pdo !== null) ? $this->buildParentDomainCandidates($domain) : [];
        $matchedDomain = $candidates !== [] ? $this->findMatchedListedDomain($candidates) : null;
        if ($matchedDomain === null) {
            return $this->buildSafeResult($domain);
        }

        return new SecurityCheckResult(
            type: 'cert_pl_warning',
            target: $domain,
            isSafe: false,
            status: 'malicious',
            summary: sprintf(
                'Domain %s matches CERT Polska phishing/malware warning list (%s).',
                $domain,
                $matchedDomain
            ),
            provider: self::PROVIDER_NAME,
            details: [
                'inspected_domain' => $domain,
                'matched_entry'    => $matchedDomain,
                'feed_source'      => self::FEED_SOURCE,
            ],
            cachedTtl: 300,
            threatScore: 95
        );
    }

    /**
     * @return array{imported: int, removed: int, batchId: string}
     */
    public function syncFromPayload(string $rawPayload): array
    {
        $domains = $this->parseDomainsPayload($rawPayload);
        $batchId = bin2hex(random_bytes(8));
        if ($this->pdo === null || $domains === []) {
            return ['imported' => 0, 'removed' => 0, 'batchId' => $batchId];
        }

        $imported = 0;
        $this->pdo->beginTransaction();
        try {
            foreach (array_chunk($domains, self::BATCH_INSERT_SIZE) as $chunk) {
                $imported += $this->upsertDomainChunk($chunk, $batchId);
            }
            $purgeStmt = $this->pdo->prepare(
                'DELETE FROM `' . self::INDEX_TABLE . '` '
                . 'WHERE `feed_source` = :src AND `synced_batch_id` <> :batch'
            );
            $removed = 0;
            if ($purgeStmt instanceof PDOStatement) {
                $purgeStmt->execute([':src' => self::FEED_SOURCE, ':batch' => $batchId]);
                $removed = $purgeStmt->rowCount();
            }
            $this->pdo->commit();
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return ['imported' => $imported, 'removed' => $removed, 'batchId' => $batchId];
    }

    /**
     * @return array{status: string, imported: int, removed: int, etag: string|null}
     */
    public function syncFromConfiguredUrl(string $feedUrl, ?string $previousEtag = null): array
    {
        $cleanUrl = trim($feedUrl);
        if ($cleanUrl === '' || $this->httpClient === null) {
            return ['status' => 'unconfigured', 'imported' => 0, 'removed' => 0, 'etag' => $previousEtag];
        }

        $headers = ['Accept' => 'application/json, text/plain;q=0.9'];
        if ($previousEtag !== null && $previousEtag !== '') {
            $headers['If-None-Match'] = str_replace(["\r", "\n"], '', $previousEtag);
        }

        $response = $this->httpClient->get($cleanUrl, $headers, 20);
        $statusCode = $response['status'];
        $body = $response['body'];
        if ($statusCode === 304 || $statusCode !== 200 || trim($body) === '') {
            $statusLabel = $statusCode === 304 ? 'not_modified' : 'http_error_' . $statusCode;
            return ['status' => $statusLabel, 'imported' => 0, 'removed' => 0, 'etag' => $previousEtag];
        }

        $computedHash = '"' . hash('sha256', $body) . '"';
        $reconciled = ($previousEtag !== null && $previousEtag === $computedHash)
            ? ['status' => 'not_modified', 'imported' => 0, 'removed' => 0]
            : array_merge(['status' => 'synchronized'], $this->syncFromPayload($body));

        return [
            'status'   => $reconciled['status'],
            'imported' => $reconciled['imported'],
            'removed'  => $reconciled['removed'],
            'etag'     => $computedHash,
        ];
    }

    /** @return list<string> */
    public function parseDomainsPayload(string $rawPayload): array
    {
        $trimmed = ltrim($rawPayload, "\xEF\xBB\xBF \t\r\n");
        if ($trimmed === '') {
            return [];
        }
        $firstByte = ord($trimmed[0]);
        if ($firstByte === 91 || $firstByte === 123) {
            return $this->parseJsonDomainsPayload($trimmed);
        }

        return $this->parseTextDomainsPayload($trimmed);
    }

    /** @return list<string> */
    private function parseJsonDomainsPayload(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $rows = isset($decoded['domains']) && is_array($decoded['domains']) ? $decoded['domains'] : $decoded;
        $collected = [];
        foreach ($rows as $entry) {
            $candidate = $this->extractJsonDomainCandidate($entry);
            $norm = $this->extractCleanDomain($candidate);
            if ($norm !== '') {
                $collected[$norm] = true;
            }
        }

        return array_keys($collected);
    }

    private function extractJsonDomainCandidate(mixed $entry): string
    {
        if (is_string($entry)) {
            return $entry;
        }
        if (is_array($entry)) {
            $val = $entry['domain'] ?? $entry['Address'] ?? $entry['DomainAddress'] ?? null;
            return is_string($val) ? $val : '';
        }

        return '';
    }

    /** @return list<string> */
    private function parseTextDomainsPayload(string $text): array
    {
        $collected = [];
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
                continue;
            }
            $parts = preg_split('/[\t,; ]+/', $line) ?: [];
            $first = $parts[0] ?? '';
            $candidate = ($first === '0.0.0.0' || $first === '127.0.0.1') ? ($parts[1] ?? '') : $first;
            $norm = $this->normalizeFeedDomain($candidate);
            if ($norm !== '') {
                $collected[$norm] = true;
            }
        }

        return array_keys($collected);
    }

    private function extractCleanDomain(string $domainOrUrl): string
    {
        $val = trim($domainOrUrl);
        if (str_contains($val, '://')) {
            $host = parse_url($val, PHP_URL_HOST);
            $val = is_string($host) ? $host : '';
        } elseif (str_contains($val, '@')) {
            $val = substr($val, (int) strrpos($val, '@') + 1);
        }

        return $val !== '' ? $this->normalizeFeedDomain($val) : '';
    }

    private function normalizeFeedDomain(string $raw): string
    {
        $clean = strtolower(trim($raw, " \t\n\r\0\x0B.\""));
        if ($clean === '' || !str_contains($clean, '.') || strlen($clean) > 253) {
            return '';
        }
        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7E]/', $clean) === 1) {
            $flags = defined('INTL_IDNA_NONTRANSITIONAL_TO_ASCII')
                ? (int) constant('INTL_IDNA_NONTRANSITIONAL_TO_ASCII')
                : 16;
            $variant = defined('INTL_IDNA_VARIANT_UTS46') ? (int) constant('INTL_IDNA_VARIANT_UTS46') : 1;
            $ascii = idn_to_ascii($clean, $flags, $variant);
            if (is_string($ascii) && $ascii !== '') {
                $clean = strtolower($ascii);
            }
        }

        return preg_match('/^[a-z0-9.-]+\.[a-z0-9-]{2,}$/', $clean) === 1 ? $clean : '';
    }

    /** @return list<string> */
    private function buildParentDomainCandidates(string $domain): array
    {
        $labels = explode('.', $domain);
        $count = count($labels);
        $candidates = [];
        for ($i = 0; $i <= $count - 2; $i++) {
            $candidates[] = implode('.', array_slice($labels, $i));
        }

        return $candidates;
    }

    /** @param list<string> $candidates */
    private function findMatchedListedDomain(array $candidates): ?string
    {
        if ($this->pdo === null) {
            return null;
        }
        $foundDomain = null;
        try {
            $hashes = array_map(
                static fn(string $d): string => hash('sha256', self::FEED_SOURCE . ':' . $d),
                $candidates
            );
            $placeholders = implode(', ', array_fill(0, count($hashes), '?'));
            $sql = 'SELECT `domain` FROM `' . self::INDEX_TABLE . '` '
                . 'WHERE `domain_hash` IN (' . $placeholders . ') LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            if ($stmt instanceof PDOStatement && $stmt->execute($hashes)) {
                $found = $stmt->fetchColumn();
                $foundDomain = is_string($found) && $found !== '' ? $found : null;
            }
        } catch (Exception $e) {
            error_log('[CertPlWarningListProvider] Index lookup failed: ' . $e->getMessage());
        }

        return $foundDomain;
    }

    /** @param list<string> $domains */
    private function upsertDomainChunk(array $domains, string $batchId): int
    {
        if ($this->pdo === null || $domains === []) {
            return 0;
        }
        $tuples = [];
        $params = [];
        foreach ($domains as $idx => $domain) {
            $tuples[] = "(:h{$idx}, :d{$idx}, :r{$idx}, :s{$idx}, :b{$idx}, CURRENT_TIMESTAMP)";
            $params[":h{$idx}"] = hash('sha256', self::FEED_SOURCE . ':' . $domain);
            $params[":d{$idx}"] = $domain;
            $params[":r{$idx}"] = implode('.', array_reverse(explode('.', $domain)));
            $params[":s{$idx}"] = self::FEED_SOURCE;
            $params[":b{$idx}"] = $batchId;
        }

        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $conflict = $isSqlite
            ? ' ON CONFLICT(`domain_hash`) DO UPDATE SET `synced_batch_id` = excluded.`synced_batch_id`, '
                . '`updated_at` = CURRENT_TIMESTAMP'
            : ' ON DUPLICATE KEY UPDATE `synced_batch_id` = VALUES(`synced_batch_id`), '
                . '`updated_at` = CURRENT_TIMESTAMP';
        $sql = 'INSERT INTO `' . self::INDEX_TABLE . '` '
            . '(`domain_hash`, `domain`, `reversed_domain`, `feed_source`, `synced_batch_id`, `updated_at`) VALUES '
            . implode(', ', $tuples)
            . $conflict;
        $stmt = $this->pdo->prepare($sql);
        if ($stmt instanceof PDOStatement) {
            $stmt->execute($params);
        }

        return count($domains);
    }

    private function buildSafeResult(string $domain): SecurityCheckResult
    {
        return new SecurityCheckResult(
            'cert_pl_warning',
            $domain,
            true,
            'safe',
            'Domain is not listed on CERT Polska warning list.',
            self::PROVIDER_NAME,
            ['feed_source' => self::FEED_SOURCE],
            300,
            0
        );
    }

    /** Synchronizes from the active `cert_pl_warnings` record in `#80 integrations`. */
    public function syncFromActiveIntegrationRecord(): string
    {
        if ($this->pdo === null) {
            return 'CERT Polska warning list sync skipped: no database connection.';
        }
        $table = AppTier::from('panel')->moduleTable('integrations');
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `api_url`, `config_parameters` FROM `{$table}` "
            . "WHERE `driver` = 'cert_pl_warnings' AND `status` = 'active' AND `special_access` = 1 LIMIT 1"
        );
        $row = ($stmt instanceof PDOStatement && $stmt->execute()) ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        $feedUrl = is_array($row) ? trim((string) ($row['api_url'] ?? '')) : '';
        if (!is_array($row) || $feedUrl === '') {
            return 'CERT Polska warning list sync skipped: integration is inactive or `api_url` is empty.';
        }

        $rawCfg = $row['config_parameters'] ?? null;
        $config = is_string($rawCfg) && $rawCfg !== '' ? (array) json_decode($rawCfg, true) : [];
        $prevEtag = isset($config['last_etag']) && is_string($config['last_etag']) ? $config['last_etag'] : null;

        $result = $this->syncFromConfiguredUrl($feedUrl, $prevEtag);
        if ($result['etag'] !== null && $result['etag'] !== $prevEtag) {
            $config['last_etag'] = $result['etag'];
            $this->persistSyncMetadata($table, (int) $row['id'], $config, $result['status']);
        }

        return sprintf(
            'CERT Polska warning list sync finished (status=%s, imported=%d, removed=%d).',
            $result['status'],
            $result['imported'],
            $result['removed']
        );
    }

    /** @param array<string, mixed> $config */
    private function persistSyncMetadata(string $table, int $rowId, array $config, string $status): void
    {
        if ($this->pdo === null) {
            return;
        }
        $upd = $this->pdo->prepare(
            "UPDATE `{$table}` SET `config_parameters` = :cfg, `last_tested_at` = CURRENT_TIMESTAMP, "
            . '`last_test_status` = :st, `last_test_response` = :resp WHERE `id` = :id'
        );
        if ($upd instanceof PDOStatement) {
            $upd->execute([
                ':cfg'  => json_encode($config, JSON_UNESCAPED_SLASHES),
                ':st'   => str_starts_with($status, 'http_error') ? 'failure' : 'success',
                ':resp' => 'CERT.pl sync status: ' . $status,
                ':id'   => $rowId,
            ]);
        }
    }
}
