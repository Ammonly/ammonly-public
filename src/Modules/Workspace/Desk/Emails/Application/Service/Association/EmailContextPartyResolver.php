<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\EmailContextEntityLookupRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlEmailContextEntityLookupRepository;
use PDO;

/** Resolves CRM party entities (Contact, Company, Partner) for email context across tiers. */
final readonly class EmailContextPartyResolver
{
    private const string ROUTE_COMPANIES = '/companies/';
    private const string ROUTE_PARTNERS = '/partners/';
    private const string ROUTE_CONTACTS = '/contacts/';
    private const array PUBLIC_EMAIL_DOMAINS = [
        'gmail.com',
        'wp.pl',
        'onet.pl',
        'interia.pl',
        'o2.pl',
        'yahoo.com',
        'hotmail.com',
        'outlook.com',
    ];

    private EmailContextEntityLookupRepositoryInterface $lookupRepo;

    public function __construct(
        PDO $pdo,
        ?string $tablePrefix = null,
        ?EmailContextEntityLookupRepositoryInterface $lookupRepo = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->lookupRepo = $lookupRepo ?? new SqlEmailContextEntityLookupRepository($pdo, $resolvedPrefix);
    }

    /**
     * @param array<string> $addresses
     * @return array{id: int, name: string, email: string, url: string}|null
     */
    public function resolveContact(array $addresses): ?array
    {
        $row = $this->lookupRepo->findContactByEmails($addresses);
        if ($row === null) {
            return null;
        }

        return [
            'id'    => $row['id'],
            'name'  => $row['name'],
            'email' => $row['email'],
            'url'   => self::ROUTE_CONTACTS . $row['id'],
        ];
    }

    /**
     * @return array{id: int, name: string, url: string, match_reason: string}|null
     */
    public function resolveCompanyByRelationalLink(int $contactId): ?array
    {
        $row = $this->lookupRepo->findLinkedCompanyForContact($contactId);
        if ($row === null) {
            return null;
        }

        return [
            'id'           => $row['id'],
            'name'         => $row['name'],
            'url'          => self::ROUTE_COMPANIES . $row['id'],
            'match_reason' => 'contact_rel',
        ];
    }

    /**
     * @param array<string> $allAddresses
     * @return array{id: int, name: string, url: string, match_reason: string}|null
     */
    public function resolveCompanyByExactEmail(array $allAddresses): ?array
    {
        $row = $this->lookupRepo->findPartyByExactEmails('company', $allAddresses);
        if ($row === null) {
            return null;
        }

        return [
            'id'           => $row['id'],
            'name'         => $row['name'],
            'url'          => self::ROUTE_COMPANIES . $row['id'],
            'match_reason' => 'exact_email',
        ];
    }

    /**
     * @param array<string> $allAddresses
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
     * @param array<string> $addresses
     * @return array{id: int, name: string, email: string, url: string, match_reason: string}|null
     */
    public function resolvePartnerByExactEmail(array $addresses): ?array
    {
        $row = $this->lookupRepo->findPartyByExactEmails('partner', $addresses);
        if ($row === null) {
            return null;
        }

        return [
            'id'           => $row['id'],
            'name'         => $row['name'],
            'email'        => $row['email'],
            'url'          => self::ROUTE_PARTNERS . $row['id'],
            'match_reason' => 'exact_email',
        ];
    }

    /**
     * @param array<string> $addresses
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

    /**
     * @param list<string> $domains
     * @return array{id: int, name: string, url: string, match_reason?: string}|null
     */
    public function resolveCompanyByDomains(array $domains): ?array
    {
        $row = $this->lookupRepo->findPartyByDomains('company', $domains);
        if ($row === null) {
            return null;
        }

        return [
            'id'           => $row['id'],
            'name'         => $row['name'],
            'url'          => self::ROUTE_COMPANIES . $row['id'],
            'match_reason' => 'domain (' . $row['matched_domain'] . ')',
        ];
    }

    /**
     * @param list<string> $domains
     * @return array{id: int, name: string, email: string, url: string, match_reason?: string}|null
     */
    public function resolvePartnerByDomains(array $domains): ?array
    {
        $row = $this->lookupRepo->findPartyByDomains('partner', $domains);
        if ($row === null) {
            return null;
        }

        return [
            'id'           => $row['id'],
            'name'         => $row['name'],
            'email'        => $row['email'],
            'url'          => self::ROUTE_PARTNERS . $row['id'],
            'match_reason' => 'domain (' . $row['matched_domain'] . ')',
        ];
    }

    /** @return array{id: int, name: string, url: string}|null */
    public function fetchCompanyRecord(int $id): ?array
    {
        $row = $this->lookupRepo->findEntityRecordById('company', $id);

        return $row !== null
            ? ['id' => (int) $row['id'], 'name' => (string) ($row['name'] ?? ''), 'url' => self::ROUTE_COMPANIES . $id]
            : null;
    }

    /** @return array{id: int, name: string, email: string, url: string}|null */
    public function fetchPartnerRecord(int $id): ?array
    {
        $row = $this->lookupRepo->findEntityRecordById('partner', $id);

        return $row !== null ? [
            'id'    => (int) $row['id'],
            'name'  => (string) ($row['name'] ?? ''),
            'email' => (string) ($row['email'] ?? ''),
            'url'   => self::ROUTE_PARTNERS . $id,
        ] : null;
    }

    /** @return array{id: int, name: string, email: string, url: string}|null */
    public function fetchContactRecord(int $id): ?array
    {
        $row = $this->lookupRepo->findEntityRecordById('contact', $id);
        if ($row === null) {
            return null;
        }
        $email = (string) ($row['email'] ?? '');
        $name = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));

        return [
            'id'    => (int) $row['id'],
            'name'  => $name !== '' ? $name : $email,
            'email' => $email,
            'url'   => self::ROUTE_CONTACTS . $id,
        ];
    }

    /**
     * @param array<string> $addresses
     * @return list<string>
     */
    public function extractDomains(array $addresses): array
    {
        $domains = [];
        foreach ($addresses as $em) {
            $clean = trim(strtolower($em));
            $pos = strrpos($clean, '@');
            if ($pos !== false) {
                $dom = substr($clean, $pos + 1);
                if ($dom !== '' && !in_array($dom, self::PUBLIC_EMAIL_DOMAINS, true)) {
                    $domains[$dom] = true;
                }
            }
        }

        return array_keys($domains);
    }
}
