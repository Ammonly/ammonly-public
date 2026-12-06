<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use Exception;

/** Resolves CRM party entities (Contact, Company, Partner) for email context across tiers. */
final readonly class EmailContextPartyResolver
{
    private const string ROUTE_COMPANIES = '/companies/';
    private const string ROUTE_PARTNERS = '/partners/';
    private const string ROUTE_CONTACTS = '/contacts/';
    private string $tablePrefix;

    public function __construct(private PDO $pdo, ?string $tablePrefix = null)
    {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * @param array<string> $addresses
     * @return array{id: int, name: string, email: string, url: string}|null
     */
    public function resolveContact(array $addresses): ?array
    {
        if ($addresses === []) {
            return null;
        }
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_contacts_records');
        $sql = "SELECT `id`, `first_name`, `last_name`, `email` FROM {$table} "
            . 'WHERE (`email` = :e1 OR `secondary_email` = :e2) AND `special_access` = 1 LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        foreach ($addresses as $email) {
            $stmt->execute([':e1' => $email, ':e2' => $email]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row !== false) {
                $id = (int) $row['id'];
                $name = trim($row['first_name'] . ' ' . $row['last_name']);
                return [
                    'id'    => $id,
                    'name'  => $name !== '' ? $name : (string) $row['email'],
                    'email' => (string) $row['email'],
                    'url'   => self::ROUTE_CONTACTS . $id,
                ];
            }
        }

        return null;
    }

    /**
     * @return array{id: int, name: string, url: string, match_reason: string}|null
     */
    public function resolveCompanyByRelationalLink(int $contactId): ?array
    {
        $cmpTable = $this->tablePrefix . 'mod_companies_records';
        $relTable = $this->tablePrefix . 'rel_companies_contacts_records';
        $sql = "SELECT c.`id`, c.`name` FROM `{$relTable}` r "
            . "JOIN `{$cmpTable}` c ON c.`id` = r.`company_id` "
            . "WHERE r.`contact_id` = :cid LIMIT 1";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':cid' => $contactId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row !== false) {
                $id = (int) $row['id'];
                return [
                    'id'           => $id,
                    'name'         => (string) $row['name'],
                    'url'          => self::ROUTE_COMPANIES . $id,
                    'match_reason' => 'contact_rel',
                ];
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    /**
     * @param array<string> $allAddresses Candidate email addresses.
     * @return array{id: int, name: string, url: string, match_reason: string}|null
     */
    public function resolveCompanyByExactEmail(array $allAddresses): ?array
    {
        $filtered = array_values(array_unique(array_filter(array_map('trim', $allAddresses))));
        if ($filtered === []) {
            return null;
        }

        $cmpTable = $this->tablePrefix . 'mod_companies_records';
        $placeholders = implode(',', array_fill(0, count($filtered), '?'));
        $sql = "SELECT `id`, `name`, `email` FROM `{$cmpTable}` WHERE `email` IN ({$placeholders})";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($filtered);
            $indexed = [];
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $key = strtolower(trim((string) ($r['email'] ?? '')));
                if ($key !== '') {
                    $indexed[$key] = $r;
                }
            }
            foreach ($allAddresses as $email) {
                $k = strtolower(trim($email));
                if (isset($indexed[$k])) {
                    $id = (int) $indexed[$k]['id'];
                    return [
                        'id' => $id,
                        'name' => (string) $indexed[$k]['name'],
                        'url' => self::ROUTE_COMPANIES . $id,
                        'match_reason' => 'exact_email',
                    ];
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    /**
     * @param array<string> $allAddresses Candidate email addresses.
     * @return array{id: int, name: string, url: string, match_reason?: string}|null
     */
    public function resolveCompany(?int $contactId, array $allAddresses): ?array
    {
        if ($contactId !== null && $contactId > 0) {
            $relMatch = $this->resolveCompanyByRelationalLink($contactId);
            if ($relMatch !== null) {
                return $relMatch;
            }
        }

        $domains = $this->extractDomains($allAddresses);
        if ($domains !== []) {
            $domainMatch = $this->resolveCompanyByDomains($domains);
            if ($domainMatch !== null) {
                return $domainMatch;
            }
        }

        return $this->resolveCompanyByExactEmail($allAddresses);
    }

    /**
     * @param array<string> $addresses Candidate email addresses.
     * @return array{id: int, name: string, email: string, url: string, match_reason: string}|null
     */
    public function resolvePartnerByExactEmail(array $addresses): ?array
    {
        $filtered = array_values(array_unique(array_filter(array_map('trim', $addresses))));
        if ($filtered === []) {
            return null;
        }

        $table = $this->tablePrefix . 'mod_partners_records';
        $placeholders = implode(',', array_fill(0, count($filtered), '?'));
        $sql = "SELECT `id`, `name`, `email`, `secondary_email` FROM `{$table}` "
            . "WHERE (`email` IN ({$placeholders}) OR `secondary_email` IN ({$placeholders})) "
            . "AND (`special_access` IS NULL OR `special_access` = 1)";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([...$filtered, ...$filtered]);
            $indexed = [];
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                foreach (['email', 'secondary_email'] as $col) {
                    $addr = strtolower(trim((string) ($r[$col] ?? '')));
                    if ($addr !== '') {
                        $indexed[$addr] = $r;
                    }
                }
            }
            foreach ($addresses as $email) {
                $row = $indexed[strtolower(trim($email))] ?? null;
                if ($row !== null) {
                    $id = (int) $row['id'];
                    $name = trim((string) ($row['name'] ?? ''));
                    return [
                        'id'           => $id,
                        'name'         => $name !== '' ? $name : (string) $row['email'],
                        'email'        => (string) ($row['email'] ?? ''),
                        'url'          => self::ROUTE_PARTNERS . $id,
                        'match_reason' => 'exact_email',
                    ];
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    /**
     * @param array<string> $addresses Candidate email addresses.
     * @return array{id: int, name: string, email: string, url: string, match_reason?: string}|null
     */
    public function resolvePartner(array $addresses): ?array
    {
        if ($addresses === []) {
            return null;
        }

        $domains = $this->extractDomains($addresses);
        if ($domains !== []) {
            $domainMatch = $this->resolvePartnerByDomains($domains);
            if ($domainMatch !== null) {
                return $domainMatch;
            }
        }

        return $this->resolvePartnerByExactEmail($addresses);
    }

    /** @param list<string> $domains */
    private function findFirstDomainMatchRow(string $sql, array $domains): ?array
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            foreach ($domains as $dom) {
                $escaped = SqlParameterSanitizer::escapeLikeWildcards(strtolower(trim($dom)));
                if ($escaped === '') {
                    continue;
                }
                $stmt->execute([
                    ':likeJson'  => '%"' . $escaped . '"%',
                    ':likePlain' => '%' . $escaped . '%',
                    ':likeEmail' => '%@' . $escaped,
                ]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    if (is_array($row) && $this->matchesExactDomain($row, strtolower(trim($dom)))) {
                        $row['_matched_domain'] = $dom;
                        return $row;
                    }
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    /** @param array<string, mixed> $row */
    private function matchesExactDomain(array $row, string $targetDomain): bool
    {
        $email = strtolower(trim((string) ($row['email'] ?? '')));
        if ($email !== '' && str_ends_with($email, '@' . $targetDomain)) {
            return true;
        }
        $rawDomains = (string) ($row['domains'] ?? '');
        $decoded = $rawDomains !== '' ? json_decode($rawDomains, true) : null;
        $tokens = is_array($decoded) ? $decoded : preg_split('/[\s,;]+/', $rawDomains);
        $matched = false;
        foreach (is_array($tokens) ? $tokens : [] as $token) {
            if (is_string($token) && strtolower(trim($token)) === $targetDomain) {
                $matched = true;
                break;
            }
        }

        return $matched;
    }

    /**
     * @param list<string> $domains
     * @return array{id: int, name: string, url: string, match_reason?: string}|null
     */
    public function resolveCompanyByDomains(array $domains): ?array
    {
        $cmpTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_companies_records');
        $sql = "SELECT `id`, `name`, `email`, `domains` FROM {$cmpTable} "
            . "WHERE (`domains` LIKE :likeJson OR `domains` LIKE :likePlain OR `email` LIKE :likeEmail) "
            . "AND `special_access` = 1 ORDER BY `id` ASC LIMIT 25";

        $row = $this->findFirstDomainMatchRow($sql, $domains);
        if ($row === null) {
            return null;
        }

        $id = (int) $row['id'];
        return [
            'id'           => $id,
            'name'         => (string) $row['name'],
            'url'          => self::ROUTE_COMPANIES . $id,
            'match_reason' => 'domain (' . (string) $row['_matched_domain'] . ')',
        ];
    }

    /**
     * @param list<string> $domains
     * @return array{id: int, name: string, email: string, url: string, match_reason?: string}|null
     */
    public function resolvePartnerByDomains(array $domains): ?array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_partners_records');
        $sql = "SELECT `id`, `name`, `email`, `domains` FROM {$table} "
            . "WHERE (`domains` LIKE :likeJson OR `domains` LIKE :likePlain OR `email` LIKE :likeEmail) "
            . "AND `special_access` = 1 ORDER BY `id` ASC LIMIT 25";

        $row = $this->findFirstDomainMatchRow($sql, $domains);
        if ($row === null) {
            return null;
        }

        $id = (int) $row['id'];
        return [
            'id'           => $id,
            'name'         => (string) ($row['name'] ?? ''),
            'email'        => (string) ($row['email'] ?? ''),
            'url'          => self::ROUTE_PARTNERS . $id,
            'match_reason' => 'domain (' . (string) $row['_matched_domain'] . ')',
        ];
    }

    /** @return array<string, mixed>|null */
    private function fetchRecordById(string $module, string $cols, int $id): ?array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . "mod_{$module}_records");
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM {$table} WHERE `id` = :id AND `special_access` = 1 LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array{id: int, name: string, url: string}|null */
    public function fetchCompanyRecord(int $id): ?array
    {
        $row = $this->fetchRecordById('companies', '`id`, `name`', $id);
        return $row !== null
            ? ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'url' => self::ROUTE_COMPANIES . $id]
            : null;
    }

    /** @return array{id: int, name: string, email: string, url: string}|null */
    public function fetchPartnerRecord(int $id): ?array
    {
        $row = $this->fetchRecordById('partners', '`id`, `name`, `email`', $id);
        return $row !== null ? [
            'id' => (int) $row['id'], 'name' => (string) $row['name'],
            'email' => (string) ($row['email'] ?? ''), 'url' => self::ROUTE_PARTNERS . $id,
        ] : null;
    }

    /** @return array{id: int, name: string, email: string, url: string}|null */
    public function fetchContactRecord(int $id): ?array
    {
        $row = $this->fetchRecordById('contacts', '`id`, `first_name`, `last_name`, `email`', $id);
        if ($row === null) {
            return null;
        }
        $name = trim($row['first_name'] . ' ' . $row['last_name']);
        return [
            'id' => (int) $row['id'], 'name' => $name !== '' ? $name : (string) $row['email'],
            'email' => (string) $row['email'], 'url' => self::ROUTE_CONTACTS . $id,
        ];
    }

    /** @param array<string> $addresses @return list<string> */
    public function extractDomains(array $addresses): array
    {
        $domains = [];
        $commonPublic = ['gmail.com', 'wp.pl', 'onet.pl', 'interia.pl', 'o2.pl',
            'yahoo.com', 'hotmail.com', 'outlook.com'];
        foreach ($addresses as $em) {
            $clean = trim(strtolower($em));
            $pos = strrpos($clean, '@');
            if ($pos !== false) {
                $dom = substr($clean, $pos + 1);
                if ($dom !== '' && !in_array($dom, $commonPublic, true)) {
                    $domains[$dom] = true;
                }
            }
        }
        return array_keys($domains);
    }
}
