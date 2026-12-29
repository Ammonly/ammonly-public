<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Structure\Application\Service\OrganizationDomainService;
use PDO;

/**
 * Classifies email sender security context and relation to CRM entities.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Association
 */
final readonly class EmailSenderClassifier
{
    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
        private EmailContextPartyResolver $partyResolver,
    ) {
    }

    /**
     * Classifies email sender security context for inbound warning strips.
     *
     * @return array{is_internal: bool, is_known: bool, type: string, type_label: string, name: ?string}
     */
    public function classifySender(string $fromEmail, ?OrganizationDomainService $domainService = null): array
    {
        $fromEmail = trim(strtolower($fromEmail));
        if ($fromEmail === '') {
            return [
                'is_internal' => false,
                'is_known'    => false,
                'type'        => 'unknown',
                'type_label'  => 'Unknown',
                'name'        => null,
            ];
        }

        $domainService ??= new OrganizationDomainService($this->pdo, $this->tablePrefix);
        if ($domainService->isInternalEmail($fromEmail)) {
            return [
                'is_internal' => true,
                'is_known'    => true,
                'type'        => 'internal',
                'type_label'  => 'Internal',
                'name'        => 'Organization',
            ];
        }

        return $this->classifyExternalSender($fromEmail);
    }

    /**
     * @return array{type: string, label: string, name: string}|null
     */
    private function findKnownSenderEntity(string $fromEmail): ?array
    {
        $contact = $this->partyResolver->resolveContact([$fromEmail]);
        if ($contact !== null) {
            return ['type' => 'contact', 'label' => 'Contact', 'name' => $contact['name']];
        }

        $company = $this->partyResolver->resolveCompany(null, [$fromEmail]);
        if ($company !== null) {
            return ['type' => 'company', 'label' => 'Company', 'name' => $company['name']];
        }

        $partner = $this->partyResolver->resolvePartner([$fromEmail]);
        return $partner !== null
            ? ['type' => 'partner', 'label' => 'Partner', 'name' => $partner['name']]
            : null;
    }

    /**
     * @return array{is_internal: bool, is_known: bool, type: string, type_label: string, name: ?string}
     */
    private function classifyExternalSender(string $fromEmail): array
    {
        $known = $this->findKnownSenderEntity($fromEmail);
        if ($known !== null) {
            return [
                'is_internal' => false,
                'is_known'    => true,
                'type'        => $known['type'],
                'type_label'  => $known['label'],
                'name'        => $known['name'],
            ];
        }

        return [
            'is_internal' => false,
            'is_known'    => false,
            'type'        => 'unknown',
            'type_label'  => 'Unknown',
            'name'        => null,
        ];
    }
}
