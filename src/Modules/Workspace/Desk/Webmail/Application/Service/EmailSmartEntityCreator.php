<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Webmail\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Engine\Infrastructure\Repository\SqlConversionMappingRepository;
use App\Modules\Workspace\Desk\Webmail\Infrastructure\Repository\SqlEmailSmartRecordRepository;
use InvalidArgumentException;
use PDO;

/**
 * Builds and persists target CRM/Helpdesk records extracted from Webmail messages
 * using declarative `#1019 data_mapping` rules and `#34 system_prefixes`, delegating SQL
 * operations to `SqlEmailSmartRecordRepository`.
 */
final readonly class EmailSmartEntityCreator
{
    private SqlEmailSmartRecordRepository $repository;

    public function __construct(
        private PDO $pdo,
        private string $tierPrefix,
        ?SqlEmailSmartRecordRepository $repository = null,
    ) {
        $this->repository = $repository ?? new SqlEmailSmartRecordRepository($this->pdo, $this->tierPrefix);
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $spec
     */
    public function createEntity(
        string $targetModule,
        array $data,
        ?string $recordNo,
        int $actorId,
        ?array $spec = null
    ): int {
        $resolvedSpec = $spec
            ?? SqlConversionMappingRepository::findTransition('emails', $targetModule, $this->pdo, $this->tierPrefix);
        if ($resolvedSpec === null) {
            throw new InvalidArgumentException("Unsupported target module: {$targetModule}");
        }

        $effectiveNo = ($recordNo !== null && $recordNo !== '')
            ? $recordNo
            : SqlNumberingPrefixRepository::allocateNextNumberForModule(
                $targetModule,
                $this->pdo,
                $this->tierPrefix,
                $this->repository->moduleTable($targetModule)
            );
        $values = $this->buildDeclarativeValues($targetModule, $data, $effectiveNo, $actorId, $resolvedSpec);
        $recordId = $this->repository->insertEntityRow($targetModule, $values);

        if ($targetModule === 'tickets' && !empty($data['contact_id'])) {
            $this->repository->attachTicketRequesterContact($recordId, (int) $data['contact_id']);
        }
        if ($targetModule === 'contacts' && !empty($values['company_id'])) {
            $this->repository->attachCompanyContactRelation((int) $values['company_id'], $recordId);
        }

        return $recordId;
    }

    /**
     * @param array<string, mixed>      $extracted
     * @param array<string, mixed>|null $spec
     */
    public function linkEmailToCreatedEntity(
        int $emailId,
        string $targetModule,
        int $recordId,
        array $extracted,
        ?array $spec = null
    ): void {
        $resolvedSpec = $spec
            ?? SqlConversionMappingRepository::findTransition('emails', $targetModule, $this->pdo, $this->tierPrefix);
        $linkColumn = (string) (
            $resolvedSpec['sourcePostUpdate']['link_field']
            ?? $resolvedSpec['mappingRules']['email_link_field']
            ?? ''
        );
        $companyId = ($targetModule === 'tickets' && !empty($extracted['company_id']))
            ? (int) $extracted['company_id']
            : null;
        $this->repository->linkEmailToCreatedEntity($emailId, $linkColumn, $recordId, $companyId);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private function buildDeclarativeValues(
        string $targetModule,
        array $data,
        string $recordNo,
        int $actorId,
        array $spec
    ): array {
        $values = is_array($spec['defaultTargetValues'] ?? null) ? $spec['defaultTargetValues'] : [];
        $rules = is_array($spec['mappingRules']['fields'] ?? null) ? $spec['mappingRules']['fields'] : [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $srcKey = (string) ($rule['source_field'] ?? '');
            $dstKey = (string) ($rule['target_field'] ?? '');
            if ($dstKey !== '' && $srcKey !== '' && array_key_exists($srcKey, $data) && $data[$srcKey] !== null) {
                $values[$dstKey] = $data[$srcKey];
            }
        }

        $prefixField = (string) ($spec['mappingRules']['prefix_field'] ?? '');
        if ($prefixField !== '') {
            $values[$prefixField] = $recordNo;
        }
        $values['created_by'] = $actorId;
        $values['owner'] = $actorId;
        $values['special_access'] = 1;

        return $this->enrichModuleSpecificFields($targetModule, $values, $data, $recordNo);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function enrichModuleSpecificFields(
        string $targetModule,
        array $values,
        array $data,
        string $recordNo
    ): array {
        $fallbackCompanyId = $this->repository->resolveFirstAvailableRecordId('companies', 1);

        return match ($targetModule) {
            'tickets'       => $this->enrichTicketValues($values, $data, $fallbackCompanyId),
            'contacts'      => $this->enrichContactValues($values, $data, $fallbackCompanyId),
            'companies'     => $this->enrichCompanyValues($values, $data),
            'opportunities' => $this->enrichOpportunityValues($values, $data, $recordNo, $fallbackCompanyId),
            'project_tasks' => $this->enrichProjectTaskValues($values, $data, $recordNo),
            default         => $values,
        };
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function enrichTicketValues(array $values, array $data, int $fallbackCompanyId): array
    {
        $values['subject'] = mb_substr((string) ($values['subject'] ?? $data['subject'] ?? 'Email Ticket'), 0, 255);
        $values['company_id'] = max(1, (int) ($values['company_id'] ?? $fallbackCompanyId));
        $values['contract_id'] = !empty($values['contract_id']) ? (int) $values['contract_id'] : null;
        $values['description'] = (string) ($values['description'] ?? '');
        $values['is_sync_enabled'] = isset($data['is_sync_enabled']) ? (int) (bool) $data['is_sync_enabled'] : 0;

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function enrichContactValues(array $values, array $data, int $fallbackCompanyId): array
    {
        $fn = (string) ($values['first_name'] ?? $data['first_name'] ?? 'Contact');
        $ln = (string) ($values['last_name'] ?? $data['last_name'] ?? 'Email');
        $cid = max(1, (int) ($values['company_id'] ?? $fallbackCompanyId));
        $values['first_name'] = $fn;
        $values['last_name'] = $ln;
        $values['formatted_name'] = trim("{$fn} {$ln}");
        $values['company_id'] = $cid;
        $values['organizations'] = "companies:{$cid}";
        $values['email'] = (string) ($values['email'] ?? '');
        $values['phone'] = (string) ($values['phone'] ?? '');

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function enrichCompanyValues(array $values, array $data): array
    {
        $values['name'] = (string) ($values['name'] ?? $data['subject'] ?? 'New Company');
        $values['email'] = (string) ($values['email'] ?? '');
        $values['phone'] = (string) ($values['phone'] ?? '');

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function enrichOpportunityValues(
        array $values,
        array $data,
        string $recordNo,
        int $fallbackCompanyId
    ): array {
        $subj = mb_substr((string) ($values['subject'] ?? $data['subject'] ?? 'New Opportunity'), 0, 255);
        $values['opportunity_number'] = $recordNo;
        $values['opportunity_no'] = $recordNo;
        $values['subject'] = $subj;
        $values['name'] = $subj;
        $values['company_id'] = max(1, (int) ($values['company_id'] ?? $fallbackCompanyId));
        $values['contact_id'] = !empty($values['contact_id']) ? (int) $values['contact_id'] : null;
        $values['description'] = (string) ($values['description'] ?? '');

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function enrichProjectTaskValues(array $values, array $data, string $recordNo): array
    {
        $name = mb_substr((string) ($values['task_name'] ?? $data['subject'] ?? 'New Task'), 0, 255);
        $today = date('Y-m-d');
        $fallbackProjectId = $this->repository->resolveFirstAvailableRecordId('projects', 1);
        $values['internal_number'] = $recordNo;
        $values['task_no'] = $recordNo;
        $values['task_name'] = $name;
        $values['name'] = $name;
        $values['project_id'] = max(1, (int) ($values['project_id'] ?? $fallbackProjectId));
        $values['stage_id'] = (int) (
            $values['stage_id'] ?? $this->repository->resolveDefaultStageId('project_tasks', 1)
        );
        $values['start_date'] = $today;
        $values['end_date'] = $today;
        $values['description'] = (string) ($values['description'] ?? '');

        return $values;
    }
}
