<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Enricher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Infrastructure\Repository\SqlTicketContractRepository;
use App\Core\Tier\Application\Service\AppUrlResolver;
use PDO;

/**
 * Enriches ticket template context with SLA metrics, active service contract details,
 * CSAT 1-5 star rating links, and portal deep links.
 *
 * @package App\Core\Template\Application\Service\Enricher
 */
final readonly class TemplateTicketSlaEnricher
{
    private SqlTicketContractRepository $contractRepository;

    /**
     * @param PDO|SqlTicketContractRepository|null $repositoryOrPdo Contract repository or PDO connection.
     * @param string|null                          $tablePrefix     Optional tier table prefix.
     */
    public function __construct(
        PDO|SqlTicketContractRepository|null $repositoryOrPdo = null,
        ?string $tablePrefix = null
    ) {
        $this->contractRepository = $repositoryOrPdo instanceof SqlTicketContractRepository
            ? $repositoryOrPdo
            : new SqlTicketContractRepository($repositoryOrPdo, $tablePrefix);
    }

    /**
     * Enriches ticket record data and top-level template context with SLA, contract, and CSAT variables.
     *
     * @param string               $moduleName Target module name.
     * @param int|null             $recordId   Target record ID.
     * @param array<string, mixed> $recordData Record dictionary.
     * @return array<string, mixed> Enriched record dictionary containing nested sla, contract, and csat keys.
     */
    public function enrich(string $moduleName, ?int $recordId, array $recordData): array
    {
        if ($moduleName !== 'tickets' && !isset($recordData['ticket_no'])) {
            return $recordData;
        }

        $ticketId = $recordId ?? (int) ($recordData['id'] ?? ($recordData['ticket_id'] ?? 0));
        $baseUrl = rtrim(AppUrlResolver::resolveBaseUrl(null, false), '/');

        $contract = $this->resolveContractData($recordData);
        $csatToken = (string) ($recordData['csat_token'] ?? '');
        $csatLinks = $this->buildCsatLinks($baseUrl, $csatToken);

        $sla = [
            'first_response_due'   => (string) ($recordData['first_response_due'] ?? ''),
            'resolution_due'       => (string) ($recordData['resolution_due'] ?? ''),
            'sla_status'           => (string) ($recordData['sla_status'] ?? 'on_track'),
            'is_paused'            => (int) ($recordData['sla_is_paused'] ?? 0) === 1,
            'paused_total_minutes' => round(((int) ($recordData['sla_paused_total_seconds'] ?? 0)) / 60, 1),
            'support_hours'        => (string) ($contract['support_hours'] ?? 'business_8_16'),
        ];

        $portalUrl = $ticketId > 0 ? "{$baseUrl}/helpdesk/tickets/{$ticketId}" : "{$baseUrl}/helpdesk/tickets";
        $crmUrl = $ticketId > 0 ? "{$baseUrl}/crm/tickets/{$ticketId}" : "{$baseUrl}/crm/tickets";

        $recordData['sla'] = $sla;
        $recordData['contract'] = $contract;
        $recordData['csat'] = [
            'token'   => $csatToken,
            'rating'  => (int) ($recordData['csat_rating'] ?? 0),
            'comment' => (string) ($recordData['csat_comment'] ?? ''),
            'links'   => $csatLinks,
        ];
        $recordData['portal_ticket_url'] = $portalUrl;
        $recordData['crm_ticket_url'] = $crmUrl;
        $recordData['sla_first_response_due'] = $sla['first_response_due'];
        $recordData['sla_resolution_due'] = $sla['resolution_due'];
        $recordData['csat_url_1'] = $csatLinks[1];
        $recordData['csat_url_2'] = $csatLinks[2];
        $recordData['csat_url_3'] = $csatLinks[3];
        $recordData['csat_url_4'] = $csatLinks[4];
        $recordData['csat_url_5'] = $csatLinks[5];

        return $recordData;
    }

    /**
     * Resolves associated contract details for the ticket or company.
     *
     * @param array<string, mixed> $recordData
     * @return array<string, mixed>
     */
    private function resolveContractData(array $recordData): array
    {
        $default = [
            'contract_no'                   => '',
            'contract_name'                 => '',
            'sla_level'                     => 'standard',
            'support_hours'                 => 'business_8_16',
            'included_hours_per_month'      => 0.0,
            'remaining_hours_current_cycle' => 0.0,
        ];

        $contractId = (int) ($recordData['contract_id'] ?? 0);
        $companyId = (int) ($recordData['company_id'] ?? 0);
        $row = $this->contractRepository->findActiveContractForTicket($contractId, $companyId);
        if ($row === null) {
            return $default;
        }

        $included = (float) ($row['included_hours_per_month'] ?? 0.0);
        $used = (float) ($row['used_hours_current_cycle'] ?? 0.0);

        return [
            'contract_no'                   => (string) ($row['contract_no'] ?? ''),
            'contract_name'                 => (string) ($row['subject'] ?? ($row['name'] ?? '')),
            'sla_level'                     => (string) ($row['sla_level'] ?? 'standard'),
            'support_hours'                 => (string) ($row['support_hours'] ?? 'business_8_16'),
            'included_hours_per_month'      => $included,
            'remaining_hours_current_cycle' => round($included - $used, 2),
        ];
    }

    /**
     * Builds 1..5 star CSAT rating links.
     *
     * @return array<int, string>
     */
    private function buildCsatLinks(string $baseUrl, string $csatToken): array
    {
        $tokenPart = $csatToken !== '' ? rawurlencode($csatToken) : 'preview';
        $links = [];
        for ($star = 1; $star <= 5; $star++) {
            $links[$star] = "{$baseUrl}/helpdesk/csat/{$tokenPart}?rating={$star}";
        }

        return $links;
    }
}
