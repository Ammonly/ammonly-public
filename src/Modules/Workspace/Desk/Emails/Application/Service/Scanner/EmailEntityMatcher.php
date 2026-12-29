<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Scanner;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\EmailScannerEntityLookupRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlEmailScannerEntityLookupRepository;
use PDO;

/**
 * Matches incoming email metadata against CRM tickets, contacts, companies, and sender binding policies.
 */
final readonly class EmailEntityMatcher
{
    private string $tablePrefix;
    private EmailScannerEntityLookupRepositoryInterface $lookupRepo;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?EmailScannerEntityLookupRepositoryInterface $lookupRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->lookupRepo = $lookupRepo ?? new SqlEmailScannerEntityLookupRepository($this->pdo, $this->tablePrefix);
    }

    /**
     * @param array<string> $toEmails
     * @return array{ticket_id: ?int, contact_id: ?int, company_id: ?int, module_prefix: ?string}
     */
    public function resolveEntities(string $subject, string $bodyText, string $fromEmail, array $toEmails): array
    {
        unset($toEmails);
        $ticketId = $this->lookupTicketByPrefix($subject, $bodyText);
        $companyId = null;
        $contactId = null;
        $modulePrefix = null;

        if ($ticketId !== null) {
            $modulePrefix = 'TICK';
            $companyId = $this->lookupTicketCompanyId($ticketId);
            $contactId = $this->lookupTicketContactId($ticketId);
        }

        if ($contactId === null) {
            $contactInfo = $this->lookupContactByEmailAddresses([$fromEmail]);
            if ($contactInfo !== null) {
                $contactId = $contactInfo['id'];
                $companyId ??= $contactInfo['company_id'];
            }
        }

        $companyId ??= $this->lookupCompanyByEmailAddresses([$fromEmail]);

        return [
            'ticket_id'     => $ticketId,
            'contact_id'    => $contactId,
            'company_id'    => $companyId,
            'module_prefix' => $modulePrefix,
        ];
    }

    /**
     * Looks up ticket ID using configured prefix pattern in subject or body text.
     */
    public function lookupTicketByPrefix(string $subject, string $bodyText): ?int
    {
        $prefix = $this->loadConfiguredTicketPrefix();
        $pattern = '/(?:\[#|\b)(' . preg_quote($prefix, '/') . '-\d{4}-\d+)(?:\]|\b)/i';

        if (!preg_match($pattern, $subject, $m) && !preg_match($pattern, $bodyText, $m)) {
            return null;
        }

        return $this->lookupRepo->findTicketIdByNumber(strtoupper($m[1]));
    }

    /**
     * Retrieves configured ticket prefix from `core_prefix_records`.
     */
    public function loadConfiguredTicketPrefix(): string
    {
        return $this->lookupRepo->loadConfiguredTicketPrefix();
    }

    /**
     * Looks up `company_id` linked to ticket.
     */
    public function lookupTicketCompanyId(int $ticketId): ?int
    {
        return $this->lookupRepo->findTicketCompanyId($ticketId);
    }

    /**
     * Looks up `contact_id` associated with ticket via intermediate relation table.
     */
    public function lookupTicketContactId(int $ticketId): ?int
    {
        return $this->lookupRepo->findTicketContactId($ticketId);
    }

    /**
     * @param array<string> $addresses
     * @return array{id: int, company_id: ?int}|null
     */
    public function lookupContactByEmailAddresses(array $addresses): ?array
    {
        $cleanList = array_values(array_filter(array_map($this->cleanEmail(...), $addresses)));

        return $cleanList !== [] ? $this->lookupRepo->findContactWithCompanyByEmails($cleanList) : null;
    }

    /**
     * Finds linked company via M:N relation table if contact `parent_id` was null.
     */
    public function lookupCompanyForContact(int $contactId): ?int
    {
        return $this->lookupRepo->findCompanyIdForContact($contactId);
    }

    /**
     * @param array<string> $addresses
     */
    public function lookupCompanyByEmailAddresses(array $addresses): ?int
    {
        $cleanList = array_values(array_filter(array_map($this->cleanEmail(...), $addresses)));

        return $cleanList !== [] ? $this->lookupRepo->findCompanyIdByEmails($cleanList) : null;
    }

    /**
     * Evaluates configurable inbound ticket linking trust policy (`#166`) for a candidate `TICK-*` match.
     *
     * @return array{allowed: bool, sender_matches_party: bool, auth_ok: bool, policy: string}
     */
    public function evaluateInboundTicketBinding(
        int $ticketId,
        string $fromEmail,
        string $spfStatus = 'none',
        string $dkimStatus = 'none',
        string $dmarcStatus = 'none',
        ?string $policyOverride = null,
    ): array {
        $rawPolicy = $policyOverride !== null && trim($policyOverride) !== ''
            ? $policyOverride
            : RuntimeSettingResolver::getString(
                'mail.inbound_ticket_link_policy',
                $this->pdo,
                $this->tablePrefix,
                'verified_party_or_internal'
            );
        $policy = strtolower(trim($rawPolicy));
        $authFailed = in_array(strtolower(trim($spfStatus)), ['fail', 'softfail'], true)
            || strtolower(trim($dkimStatus)) === 'fail'
            || strtolower(trim($dmarcStatus)) === 'fail';
        $authOk = !$authFailed;
        $cleanFrom = $this->cleanEmail($fromEmail);
        $matchesParty = $ticketId > 0 && $cleanFrom !== '' && $this->isSenderAuthorizedForTicket($ticketId, $cleanFrom);

        $allowed = match ($policy) {
            'disabled', 'off', 'workflow_only' => false,
            'allow_all'                        => true,
            'any_non_failing_sender'           => $authOk,
            default                            => $authOk && $matchesParty,
        };

        return [
            'allowed'              => $allowed,
            'sender_matches_party' => $matchesParty,
            'auth_ok'              => $authOk,
            'policy'               => $policy,
        ];
    }

    public function isSenderAuthorizedForTicket(int $ticketId, string $rawEmail): bool
    {
        $email = $this->cleanEmail($rawEmail);

        return $ticketId > 0 && $email !== '' && $this->lookupRepo->isSenderAuthorizedForTicket($ticketId, $email);
    }

    /**
     * Resolves authorized workflow target ticket ID according to node parameters and system settings (`#166`).
     *
     * @param array<string, mixed> $currentData
     * @param array<string, mixed> $params
     */
    public function resolveAuthorizedWorkflowTicketId(
        int $currentTicketId,
        int $candidateTicketId,
        array $currentData,
        array $params,
    ): int {
        $ticketId = $currentTicketId > 0 ? $currentTicketId : $candidateTicketId;
        if ($ticketId <= 0) {
            return 0;
        }
        $fromEmail = trim((string) ($currentData['from_email'] ?? ''));
        $mode = strtolower(trim((string) ($params['sender_match_mode'] ?? 'inherit_settings')));
        if ($fromEmail === '' && $mode === 'inherit_settings') {
            return $ticketId;
        }
        $requireAuth = !array_key_exists('require_sender_auth', $params) || !empty($params['require_sender_auth']);
        $policyOverride = match ($mode) {
            'verified_party_or_internal', 'ticket_party_or_internal' => 'verified_party_or_internal',
            'any_non_failing_sender', 'any_non_failing'              => 'any_non_failing_sender',
            'allow_all' => $requireAuth ? 'any_non_failing_sender' : 'allow_all',
            default     => null,
        };
        $spf = $requireAuth ? (string) ($currentData['spf_status'] ?? 'none') : 'pass';
        $dkim = $requireAuth ? (string) ($currentData['dkim_status'] ?? 'none') : 'pass';
        $dmarc = $requireAuth ? (string) ($currentData['dmarc_status'] ?? 'none') : 'pass';
        $verdict = $this->evaluateInboundTicketBinding($ticketId, $fromEmail, $spf, $dkim, $dmarc, $policyOverride);
        $allowed = ($mode === 'inherit_settings' && $verdict['policy'] === 'workflow_only')
            ? ($verdict['auth_ok'] && $verdict['sender_matches_party'])
            : $verdict['allowed'];

        return $allowed ? $ticketId : 0;
    }

    private function cleanEmail(string $value): string
    {
        if (preg_match('/<([^>]+)>/', $value, $m) === 1) {
            $value = $m[1];
        }

        return strtolower(trim($value));
    }
}
