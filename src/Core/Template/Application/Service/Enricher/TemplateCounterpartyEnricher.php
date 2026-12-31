<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Enricher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\CounterpartyRolesTransformer;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Template\Application\Service\TemplateRowSecurityFilter;
use App\Core\Template\Domain\Repository\TemplateEnrichmentReadRepositoryInterface;
use App\Core\Template\Infrastructure\Repository\SqlTemplateContextReadRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Domain\Country\IsoCountryCatalog;
use PDO;

/**
 * Enriches record dictionary with associated company, partner, and contact details
 * while enforcing `special_access = 1`, Helpdesk `company_id` SQL & row isolation
 * across both MariaDB and SQLite, record ownership (`canRecord`), and `canField`.
 */
final readonly class TemplateCounterpartyEnricher
{
    private const string MODULE_COMPANIES = 'companies';
    private const string MODULE_PARTNERS = 'partners';
    private const string MODULE_CONTACTS = 'contacts';

    private ?TemplateEnrichmentReadRepositoryInterface $repository;
    private string $tablePrefix;

    public function __construct(
        PDO|TemplateEnrichmentReadRepositoryInterface|null $repositoryOrPdo = null,
        ?string $tablePrefix = null,
        ?TierPrefixResolver $prefixResolver = null,
        private ?PermissionContext $defaultContext = null,
        private ?PermissionGuard $defaultGuard = null,
    ) {
        $this->repository = match (true) {
            $repositoryOrPdo instanceof TemplateEnrichmentReadRepositoryInterface => $repositoryOrPdo,
            $repositoryOrPdo instanceof PDO => new SqlTemplateContextReadRepository($repositoryOrPdo),
            default => null,
        };
        $resolved = $tablePrefix
            ?? ($prefixResolver ?? new TierPrefixResolver(AppTier::from('workspace')))->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved);
    }

    /**
     * @param array<string, mixed> $recordData
     * @return array<string, mixed>
     */
    public function enrich(
        array $recordData,
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null
    ): array {
        $buyerSnap = CounterpartyRolesTransformer::decodeSnapshot($recordData['buyer_snapshot_json'] ?? null);
        if ($buyerSnap !== [] && !empty($buyerSnap['name'])) {
            return $this->enrichFromImmutableDocumentSnapshots($recordData, $buyerSnap);
        }

        $activeContext = $context ?? $this->defaultContext;
        $activeGuard = $permissionGuard ?? $this->defaultGuard;
        if (
            $this->repository === null
            || ($activeContext !== null && (!$activeContext->isAuthenticated() || $activeGuard === null))
        ) {
            return $recordData;
        }

        $recordData = $this->enrichCompany($recordData, $activeContext, $activeGuard);
        $recordData = $this->enrichPartner($recordData, $activeContext, $activeGuard);
        $recordData = $this->enrichContact($recordData, $activeContext, $activeGuard);

        return (new TemplateLogisticsEnricher($this->repository, $this->tablePrefix))
            ->enrich($recordData, $activeContext, $activeGuard);
    }

    /**
     * Populates all PDF/Email print counterparty variables strictly from immutable copied document snapshots.
     *
     * @param array<string, mixed> $recordData
     * @param array<string, mixed> $buyerSnap
     * @return array<string, mixed>
     */
    private function enrichFromImmutableDocumentSnapshots(array $recordData, array $buyerSnap): array
    {
        $bName = trim((string) ($buyerSnap['name'] ?? ''));
        $bTax = trim((string) (
            $buyerSnap['nip'] ?? $buyerSnap['eu_vat_id'] ?? $buyerSnap['foreign_tax_id']
            ?? $buyerSnap['tax_identifier'] ?? ''
        ));
        $bAddr = trim(((string) ($buyerSnap['address_line_1'] ?? '')) . ' '
            . ((string) ($buyerSnap['address_line_2'] ?? '')));

        $bCountry = IsoCountryCatalog::normalizeToCode((string) ($buyerSnap['country_code'] ?? ''));
        $recordData['buyer_name'] = $bName;
        $recordData['buyer_nip'] = $bTax;
        $recordData['buyer_tax_id'] = $bTax;
        $recordData['buyer_address'] = $bAddr;
        $recordData['buyer_country_code'] = $bCountry !== '' ? $bCountry : (string) ($buyerSnap['country_code'] ?? '');
        $recordData['company_name'] = $bName;
        $recordData['company_short_name'] = $bName;
        $recordData['company_tax_id'] = $bTax;
        $recordData['company_nip'] = $bTax;
        $recordData['company_address'] = $bAddr;
        $recordData['company_street'] = (string) ($buyerSnap['street'] ?? '');
        $recordData['company_postal_code'] = (string) ($buyerSnap['postal_code'] ?? '');
        $recordData['company_city'] = (string) ($buyerSnap['city'] ?? '');
        $recordData['company_country_code'] = $recordData['buyer_country_code'];
        $recordData['company_email'] = (string) ($buyerSnap['email'] ?? '');
        $recordData['company_phone'] = (string) ($buyerSnap['phone'] ?? '');
        $recordData['counterparty_name'] = $bName;
        $recordData['counterparty_short_name'] = $bName;

        $recSnap = CounterpartyRolesTransformer::decodeSnapshot($recordData['recipient_snapshot_json'] ?? null);
        $hasRec = $recSnap !== [] && !empty($recSnap['name']);
        $recTax = $hasRec
            ? trim((string) ($recSnap['nip'] ?? $recSnap['eu_vat_id'] ?? $recSnap['foreign_tax_id'] ?? '')) : '';
        $recordData['has_separate_recipient'] = $hasRec;
        $recordData['recipient_name'] = $hasRec ? trim((string) $recSnap['name']) : '';
        $recordData['recipient_nip'] = $recTax;
        $recordData['recipient_tax_id'] = $recTax;
        $recordData['recipient_address'] = $hasRec
            ? trim(((string) ($recSnap['address_line_1'] ?? '')) . ' ' . ((string) ($recSnap['address_line_2'] ?? '')))
            : '';

        $paySnap = CounterpartyRolesTransformer::decodeSnapshot($recordData['payer_snapshot_json'] ?? null);
        $hasPay = $paySnap !== [] && !empty($paySnap['name']);
        $payTax = $hasPay
            ? trim((string) ($paySnap['nip'] ?? $paySnap['eu_vat_id'] ?? $paySnap['foreign_tax_id'] ?? '')) : $bTax;
        $recordData['has_separate_payer'] = $hasPay;
        $recordData['payer_name'] = $hasPay ? trim((string) $paySnap['name']) : $bName;
        $recordData['payer_nip'] = $payTax;
        $recordData['payer_tax_id'] = $payTax;
        $recordData['payer_address'] = $hasPay
            ? trim(((string) ($paySnap['address_line_1'] ?? '')) . ' ' . ((string) ($paySnap['address_line_2'] ?? '')))
            : $bAddr;

        return $recordData;
    }

    /**
     * @param array<string, mixed> $recordData
     * @return array<string, mixed>
     */
    private function enrichCompany(
        array $recordData,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): array {
        $companyId = (int) ($recordData['company_id'] ?? ($recordData['account_id'] ?? 0));
        $comp = $this->fetchAuthorizedCounterpartyRow(
            self::MODULE_COMPANIES,
            'mod_companies_records',
            [
                'name', 'short_name', 'tax_identifier', 'email', 'phone', 'address_street',
                'address_building_number', 'address_apartment_number', 'address_postal_code',
                'address_city', 'address_country',
            ],
            $companyId,
            $context,
            $guard
        );
        if ($comp === null) {
            return $recordData;
        }

        $street = (string) ($comp['address_street'] ?? '');
        $bld = (string) ($comp['address_building_number'] ?? '');
        $post = (string) ($comp['address_postal_code'] ?? '');
        $city = (string) ($comp['address_city'] ?? '');
        $compName = (string) ($comp['name'] ?? '');
        $shortName = (string) ($comp['short_name'] ?? '');

        $recordData['company_name'] = $compName;
        $recordData['company_short_name'] = $shortName;
        $recordData['company_tax_id'] = (string) ($comp['tax_identifier'] ?? '');
        $recordData['company_nip'] = (string) ($comp['tax_identifier'] ?? '');
        $recordData['company_address'] = trim($street . ' ' . $bld . ', ' . $post . ' ' . $city);
        $compCountry = trim((string) ($comp['address_country'] ?? ''));
        $recordData['company_street'] = $street;
        $recordData['company_building'] = $bld;
        $recordData['company_postal_code'] = $post;
        $recordData['company_city'] = $city;
        $recordData['company_country'] = $compCountry;
        $recordData['company_country_code'] = IsoCountryCatalog::normalizeToCode($compCountry);
        $recordData['company_email'] = (string) ($comp['email'] ?? '');
        $recordData['company_phone'] = (string) ($comp['phone'] ?? '');
        $recordData['counterparty_name'] = $compName;
        $recordData['counterparty_short_name'] = $shortName !== '' ? $shortName : $compName;

        return $recordData;
    }

    /**
     * @param array<string, mixed> $recordData
     * @return array<string, mixed>
     */
    private function enrichPartner(
        array $recordData,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): array {
        $partnerId = (int) ($recordData['partner_id'] ?? 0);
        $partner = $this->fetchAuthorizedCounterpartyRow(
            self::MODULE_PARTNERS,
            'mod_partners_records',
            [
                'name', 'short_name', 'tax_identifier', 'email', 'phone', 'address_street',
                'address_building_number', 'address_apartment_number', 'address_postal_code',
                'address_city', 'address_country',
            ],
            $partnerId,
            $context,
            $guard
        );
        if ($partner === null) {
            return $recordData;
        }

        $partnerName = (string) ($partner['name'] ?? '');
        $shortName = (string) ($partner['short_name'] ?? '');
        $partnerCountry = trim((string) ($partner['address_country'] ?? ''));
        $recordData['partner_name'] = $partnerName;
        $recordData['partner_short_name'] = $shortName;
        $recordData['partner_tax_id'] = (string) ($partner['tax_identifier'] ?? '');
        $recordData['partner_email'] = (string) ($partner['email'] ?? '');
        $recordData['partner_phone'] = (string) ($partner['phone'] ?? '');
        $recordData['partner_country'] = $partnerCountry;
        $recordData['partner_country_code'] = IsoCountryCatalog::normalizeToCode($partnerCountry);

        if (empty($recordData['counterparty_name'])) {
            $recordData['counterparty_name'] = $partnerName;
            $recordData['counterparty_short_name'] = $shortName !== '' ? $shortName : $partnerName;
        }

        return $recordData;
    }

    /**
     * @param array<string, mixed> $recordData
     * @return array<string, mixed>
     */
    private function enrichContact(
        array $recordData,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): array {
        $contactId = (int) ($recordData['contact_id'] ?? 0);
        $expectedCompanyId = isset($recordData['company_id']) ? (int) $recordData['company_id'] : null;
        $cont = $this->fetchAuthorizedCounterpartyRow(
            self::MODULE_CONTACTS,
            'mod_contacts_records',
            ['formatted_name', 'email', 'phone', 'job_title'],
            $contactId,
            $context,
            $guard,
            $expectedCompanyId
        );
        if ($cont === null) {
            return $recordData;
        }

        $recordData['contact_name'] = (string) ($cont['formatted_name'] ?? '');
        $recordData['contact_email'] = (string) ($cont['email'] ?? '');
        $recordData['contact_phone'] = (string) ($cont['phone'] ?? '');
        $recordData['contact_job_title'] = (string) ($cont['job_title'] ?? '');

        return $recordData;
    }

    /**
     * @param list<string> $baseColumns
     * @return array<string, mixed>|null
     */
    private function fetchAuthorizedCounterpartyRow(
        string $module,
        string $tableSuffix,
        array $baseColumns,
        int $recordId,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
        ?int $expectedCompanyId = null
    ): ?array {
        $isDenied = $recordId <= 0
            || $this->repository === null
            || ($context !== null && (!$context->isAuthenticated() || $guard === null))
            || ($context !== null && $guard !== null && !$guard->canView($context, $module, $module));
        $effectiveCompanyId = $isDenied
            ? false
            : $this->resolveEffectiveCompanyId($module, $recordId, $context, $expectedCompanyId);
        if ($effectiveCompanyId === false || $this->repository === null) {
            return null;
        }

        $rawTable = $this->tablePrefix . $tableSuffix;
        $withId = $this->repository->fetchCounterpartyRow($rawTable, $baseColumns, $recordId);

        return ($withId !== null
            && TemplateRowSecurityFilter::isRowAccessible($withId, $module, $context, $guard, $effectiveCompanyId))
            ? TemplateRowSecurityFilter::filterRowFields($withId, $module, $context, $guard)
            : null;
    }

    private function resolveEffectiveCompanyId(
        string $module,
        int $recordId,
        ?PermissionContext $context,
        ?int $expectedCompanyId,
    ): int|null|false {
        $actorCompanyId = $context?->actorCompanyId;
        if ($actorCompanyId !== null && $actorCompanyId > 0) {
            return ($module === self::MODULE_COMPANIES && $recordId !== $actorCompanyId)
                ? false
                : $actorCompanyId;
        }

        return $expectedCompanyId;
    }
}
