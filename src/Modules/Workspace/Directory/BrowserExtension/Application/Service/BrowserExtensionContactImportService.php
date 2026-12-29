<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Exception\BrowserExtensionException;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Repository\BrowserExtensionCandidateLookupInterface;

/**
 * Application service analyzing candidate extension contacts (BOLA-filtered duplicate & company matching)
 * and importing approved contact batches through `UniversalCrudServiceInterface` (preserving UIType validation,
 * field permissions, ownership assignment, and create audit logs).
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Application\Service
 */
final readonly class BrowserExtensionContactImportService
{
    private const string NON_DIGIT_PATTERN = '/\D+/';
    private const array FREE_EMAIL_DOMAINS = [
        'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'icloud.com',
        'yahoo.com', 'proton.me', 'protonmail.com', 'wp.pl', 'onet.pl', 'op.pl', 'vp.pl',
        'interia.pl', 'interia.eu', 'o2.pl', 'tlen.pl', 'gazeta.pl', 'poczta.fm',
    ];

    private BrowserExtensionEntityPayloadBuilder $payloadBuilder;

    public function __construct(
        private UniversalCrudServiceInterface $crudService,
        private PermissionGuard $permissionGuard,
        private BrowserExtensionCandidateLookupInterface $candidateLookup,
        ?BrowserExtensionEntityPayloadBuilder $payloadBuilder = null,
    ) {
        $this->payloadBuilder = $payloadBuilder ?? new BrowserExtensionEntityPayloadBuilder();
    }

    /**
     * Evaluates incoming candidates for existing contact duplicates and matching CRM companies (`companies:<id>`).
     *
     * @param list<array<string, mixed>> $candidates
     * @return array<string, array{
     *     duplicate_contact: ?array{id: int, name: string, match_on: string},
     *     matched_company: ?array{id: int, name: string, tax_identifier: string, relation: string}
     * }>
     */
    public function analyzeCandidates(array $candidates, PermissionContext $context): array
    {
        [$emails, $phones, $taxIds, $domains, $names] = $this->collectLookupKeys($candidates);
        $accessibleContacts = $this->filterAccessible(
            $this->candidateLookup->findCandidateContactDuplicates($emails, $phones),
            $context,
            'contacts'
        );
        $accessibleCompanies = $this->permissionGuard->canView($context, 'companies', 'companies')
            ? $this->filterAccessible(
                $this->candidateLookup->findCandidateCompanies($taxIds, $domains, $names),
                $context,
                'companies'
            )
            : [];

        $results = [];
        foreach (array_slice($candidates, 0, 50) as $cand) {
            if (!is_array($cand)) {
                continue;
            }
            $itemId = trim((string) ($cand['client_item_id'] ?? ''));
            if ($itemId === '') {
                continue;
            }
            $results[$itemId] = [
                'duplicate_contact' => $this->matchDuplicateContact($cand, $accessibleContacts),
                'matched_company'   => $this->matchCompany($cand, $accessibleCompanies),
            ];
        }

        return $results;
    }

    /**
     * Imports approved multi-entity rows (`contacts`, `companies`, `opportunities`, `tickets`)
     * via `UniversalCrudServiceInterface::create(...)` with optional linked company auto-creation.
     *
     * @param list<array<string, mixed>> $contacts
     * @return array{
     *     imported: list<array{client_item_id: string, record_id: int, module: string, company_id?: int}>,
     *     errors: list<array<string, string>>
     * }
     */
    public function importApprovedBatch(array $contacts, PermissionContext $context): array
    {
        $imported = [];
        $errors = [];

        foreach (array_slice($contacts, 0, 50) as $idx => $rawRow) {
            if (!is_array($rawRow)) {
                continue;
            }
            $clientItemId = trim((string) ($rawRow['client_item_id'] ?? ('idx_' . $idx)));
            try {
                $entry = $this->importSingleRow($rawRow, $clientItemId, $context);
                if ($entry !== null) {
                    $imported[] = $entry;
                }
            } catch (\Exception $e) {
                $errors[] = [
                    'client_item_id' => $clientItemId,
                    'message'        => 'Failed to import captured record due to validation or access constraints.',
                ];
                error_log('[BrowserExtensionImport] Record create failed: ' . $e->getMessage());
            }
        }

        return ['imported' => $imported, 'errors' => $errors];
    }

    /**
     * @param array<string, mixed> $rawRow
     * @return array{client_item_id: string, record_id: int, module: string, company_id?: int}|null
     */
    private function importSingleRow(array $rawRow, string $clientItemId, PermissionContext $context): ?array
    {
        $entity = $this->payloadBuilder->resolveTargetEntity($rawRow, $context->actorTierId);
        if (!$this->permissionGuard->canAction($context, 'create', $entity)) {
            throw new BrowserExtensionException("Missing create permission for {$entity}.");
        }

        [$verifiedCompanyId, $createdCompanyId] = $this->resolveOrCreateCompany($rawRow, $entity, $context);
        $companyRel = $verifiedCompanyId !== null ? 'companies:' . $verifiedCompanyId : null;
        $payload = match ($entity) {
            'companies'     => $this->payloadBuilder->buildCompanyPayload($rawRow),
            'opportunities' => $this->payloadBuilder->buildOpportunityPayload($rawRow, $verifiedCompanyId),
            'tickets'       => $this->payloadBuilder->buildTicketPayload($rawRow, $context),
            default         => $this->payloadBuilder->buildContactPayload($rawRow, $companyRel),
        };

        $recordId = $this->crudService->create($entity, $payload, $context);
        if ($recordId <= 0) {
            return null;
        }
        $result = ['client_item_id' => $clientItemId, 'record_id' => $recordId, 'module' => $entity];
        if ($createdCompanyId !== null && $createdCompanyId > 0) {
            $result['company_id'] = $createdCompanyId;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $rawRow
     * @return array{0: ?int, 1: ?int}
     */
    private function resolveOrCreateCompany(array $rawRow, string $entity, PermissionContext $context): array
    {
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if (
            !in_array($entity, ['contacts', 'opportunities'], true)
            || $actorTier === null
            || !$actorTier->hasCapability('workspace')
        ) {
            return [null, null];
        }
        $orgRel = trim((string) ($rawRow['organizations'] ?? ''));
        if (preg_match('/^companies:([1-9]\d*)$/', $orgRel, $m) === 1 && $this->canLinkCompany((int) $m[1], $context)) {
            return [(int) $m[1], null];
        }
        $shouldCreate = !empty($rawRow['create_company_if_missing'])
            && trim((string) ($rawRow['c_o'] ?? $rawRow['company_name'] ?? '')) !== ''
            && $this->permissionGuard->canAction($context, 'create', 'companies');
        $newId = $shouldCreate
            ? $this->crudService->create('companies', $this->payloadBuilder->buildCompanyPayload($rawRow), $context)
            : 0;

        return $newId > 0 ? [$newId, $newId] : [null, null];
    }

    private function canLinkCompany(int $companyId, PermissionContext $context): bool
    {
        if (!$this->permissionGuard->canView($context, 'companies', 'companies')) {
            return false;
        }
        try {
            $row = $this->crudService->read('companies', $companyId, $context);

            return $row !== [];
        } catch (\Exception $e) {
            error_log('[BrowserExtensionImport] Company read check denied/failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param list<array<string, mixed>> $candidates
     * @return array{0: list<string>, 1: list<string>, 2: list<string>, 3: list<string>, 4: list<string>}
     */
    private function collectLookupKeys(array $candidates): array
    {
        $emails = [];
        $phones = [];
        $taxIds = [];
        $domains = [];
        $names = [];

        foreach (array_slice($candidates, 0, 50) as $c) {
            if (!is_array($c)) {
                continue;
            }
            $em = strtolower(trim((string) ($c['email'] ?? '')));
            if ($em !== '') {
                $emails[] = $em;
                $dom = substr((string) strrchr($em, '@'), 1);
                if ($dom !== '' && !in_array($dom, self::FREE_EMAIL_DOMAINS, true)) {
                    $domains[] = $dom;
                }
            }
            $ph = trim((string) ($c['phone'] ?? ''));
            if ($ph !== '') {
                $phones[] = $ph;
            }
            $nip = preg_replace(self::NON_DIGIT_PATTERN, '', (string) ($c['detected_nip'] ?? '')) ?? '';
            if (strlen($nip) === 10) {
                $taxIds[] = $nip;
            }
            $co = trim((string) ($c['c_o'] ?? ''));
            if ($co !== '') {
                $names[] = $co;
            }
        }

        return [$emails, $phones, $taxIds, $domains, $names];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function filterAccessible(array $rows, PermissionContext $context, string $module): array
    {
        $out = [];
        foreach ($rows as $row) {
            $enriched = $row + ['module_name' => $module];
            if ($this->permissionGuard->canRecord($context, $enriched, 'read')) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed>       $cand
     * @param list<array<string, mixed>> $contacts
     * @return array{id: int, name: string, match_on: string}|null
     */
    private function matchDuplicateContact(array $cand, array $contacts): ?array
    {
        $em = strtolower(trim((string) ($cand['email'] ?? '')));
        $ph = trim((string) ($cand['phone'] ?? ''));
        foreach ($contacts as $row) {
            $rowEm = strtolower(trim((string) ($row['email'] ?? '')));
            $rowPh = trim((string) ($row['phone'] ?? ''));
            $matchedBy = $this->resolveDuplicateMatchField($em, $ph, $rowEm, $rowPh);
            if ($matchedBy !== '') {
                $label = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));

                return ['id' => (int) ($row['id'] ?? 0), 'name' => $label ?: $rowEm, 'match_on' => $matchedBy];
            }
        }

        return null;
    }

    private function resolveDuplicateMatchField(string $em, string $ph, string $rowEm, string $rowPh): string
    {
        if ($em !== '' && $em === $rowEm) {
            return 'email';
        }
        if ($ph !== '' && $ph === $rowPh) {
            return 'phone';
        }

        return '';
    }

    /**
     * @param array<string, mixed>       $cand
     * @param list<array<string, mixed>> $companies
     * @return array{id: int, name: string, tax_identifier: string, relation: string}|null
     */
    private function matchCompany(array $cand, array $companies): ?array
    {
        $nip = preg_replace(self::NON_DIGIT_PATTERN, '', (string) ($cand['detected_nip'] ?? '')) ?? '';
        $co = strtolower(trim((string) ($cand['c_o'] ?? '')));
        $em = strtolower(trim((string) ($cand['email'] ?? '')));
        $dom = $em !== '' ? substr((string) strrchr($em, '@'), 1) : '';
        $corpDom = ($dom !== '' && !in_array($dom, self::FREE_EMAIL_DOMAINS, true)) ? $dom : '';

        foreach ($companies as $row) {
            $rowNip = preg_replace(self::NON_DIGIT_PATTERN, '', (string) ($row['tax_identifier'] ?? '')) ?? '';
            $rowName = strtolower(trim((string) ($row['name'] ?? '')));
            $rowEmail = strtolower(trim((string) ($row['email'] ?? '')));
            $rowWeb = strtolower(trim((string) ($row['website'] ?? '')));
            $isMatch = ($nip !== '' && $nip === $rowNip)
                || ($co !== '' && $co === $rowName)
                || ($corpDom !== '' && (str_ends_with($rowEmail, '@' . $corpDom) || str_contains($rowWeb, $corpDom)));
            if ($isMatch) {
                $id = (int) ($row['id'] ?? 0);

                return [
                    'id'             => $id,
                    'name'           => (string) ($row['name'] ?? ''),
                    'tax_identifier' => (string) ($row['tax_identifier'] ?? ''),
                    'relation'       => 'companies:' . $id,
                ];
            }
        }

        return null;
    }
}
