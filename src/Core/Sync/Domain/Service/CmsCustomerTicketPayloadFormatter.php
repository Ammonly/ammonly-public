<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain payload builder and SLA calculator for CMS -> Workspace customer tickets and product returns.
 *
 * @package App\Core\Sync\Domain\Service
 */
final readonly class CmsCustomerTicketPayloadFormatter
{
    private const string SQL_DATETIME_FMT = 'Y-m-d H:i:s';

    /**
     * @param array<string, mixed> $ticket
     * @return array<string, mixed>
     */
    public function buildTicketPayload(
        array $ticket,
        string $ticketNo,
        int $workspaceCompanyId,
        int $ownerId,
        ?int $nowTimestamp = null
    ): array {
        $now = $nowTimestamp ?? time();
        $priority = (string) ($ticket['priority'] ?? 'p3_medium');
        [$respSec, $resSec] = $this->resolveSlaOffsetsSeconds($priority);
        $wsContractId = !empty($ticket['workspace_contract_id']) ? (int) $ticket['workspace_contract_id'] : null;
        $wsSoldItemId = !empty($ticket['workspace_sold_item_id']) ? (int) $ticket['workspace_sold_item_id'] : null;

        return [
            'ticket_no'          => $ticketNo,
            'subject'            => (string) $ticket['subject'],
            'ticket_type'        => (string) ($ticket['ticket_type'] ?? 'service_request'),
            'ticket_status'      => (string) ($ticket['ticket_status'] ?? 'verification'),
            'category'           => $this->mapCmsToWorkspaceCategory((string) ($ticket['category'] ?? 'other')),
            'priority'           => $priority,
            'company_id'         => $workspaceCompanyId,
            'contract_id'        => $wsContractId,
            'sold_item_id'       => $wsSoldItemId,
            'description'        => $this->formatWorkspaceDescription($ticket),
            'owner'              => $ownerId,
            'first_response_due' => gmdate(self::SQL_DATETIME_FMT, $now + $respSec),
            'resolution_due'     => gmdate(self::SQL_DATETIME_FMT, $now + $resSec),
        ];
    }

    /**
     * @param array<string, mixed> $ret
     * @return array<string, mixed>
     */
    public function buildReturnTicketPayload(
        array $ret,
        string $returnNo,
        string $orderNo,
        int $workspaceCompanyId,
        int $ownerId,
        ?int $nowTimestamp = null
    ): array {
        $now = $nowTimestamp ?? time();
        [$respSec, $resSec] = $this->resolveSlaOffsetsSeconds('p3_medium');

        return [
            'ticket_no'          => $returnNo,
            'subject'            => sprintf('[Return %s] Order %s', $returnNo, $orderNo),
            'ticket_type'        => 'service_request',
            'ticket_status'      => 'verification',
            'category'           => 'return',
            'priority'           => 'p3_medium',
            'company_id'         => $workspaceCompanyId,
            'description'        => $this->formatReturnDescription($ret, $returnNo, $orderNo),
            'owner'              => $ownerId,
            'first_response_due' => gmdate(self::SQL_DATETIME_FMT, $now + $respSec),
            'resolution_due'     => gmdate(self::SQL_DATETIME_FMT, $now + $resSec),
        ];
    }

    /** @param array<string, mixed> $ticket */
    public function formatWorkspaceDescription(array $ticket): string
    {
        $meta = array_values(array_filter([
            !empty($ticket['order_number']) ? 'Order: ' . (string) $ticket['order_number'] : null,
            !empty($ticket['preferred_resolution'])
                ? 'Preferred resolution: ' . (string) $ticket['preferred_resolution']
                : null,
            !empty($ticket['refund_iban']) ? 'Refund IBAN: ' . (string) $ticket['refund_iban'] : null,
        ]));
        $body = trim((string) ($ticket['description'] ?? ''));

        return $meta !== [] ? (implode(' | ', $meta) . "\n\n" . $body) : $body;
    }

    /** @param array<string, mixed> $ret */
    public function formatReturnDescription(array $ret, string $returnNo, string $orderNo): string
    {
        return implode("\n", array_filter([
            'CMS Return: ' . $returnNo,
            'Order: ' . $orderNo,
            'Payout method: ' . (string) ($ret['refund_payout_method'] ?? 'iban'),
            !empty($ret['iban']) ? 'IBAN: ' . (string) $ret['iban'] : null,
            'Estimated refund gross: ' . number_format((float) ($ret['total_refund_gross'] ?? 0), 2, '.', ''),
            !empty($ret['return_reason']) ? 'Reason: ' . (string) $ret['return_reason'] : null,
        ]));
    }

    public function mapCmsToWorkspaceCategory(string $cmsCategory): string
    {
        $clean = strtolower(trim($cmsCategory));

        return match ($clean) {
            'return', 'complaint', 'order_support', 'billing' => $clean,
            'technical' => 'software',
            default     => 'other',
        };
    }

    /** @return array{0: int, 1: int} */
    public function resolveSlaOffsetsSeconds(string $priority): array
    {
        return match ($priority) {
            'p1_critical' => [3600, 14400],
            'p2_high'     => [7200, 28800],
            'p4_low'      => [28800, 172800],
            default       => [14400, 86400],
        };
    }

    /** @return array{0: string, 1: string} */
    public function splitFullName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name), 2) ?: [];
        $first = trim((string) ($parts[0] ?? 'Customer')) ?: 'Customer';
        $last = trim((string) ($parts[1] ?? 'CMS')) ?: 'CMS';

        return [$first, $last];
    }
}
