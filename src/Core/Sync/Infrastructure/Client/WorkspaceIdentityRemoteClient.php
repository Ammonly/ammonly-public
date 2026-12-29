<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\WorkspaceIdentityResolverService;

/**
 * Exact-match HTTP resolver/creator for CRM companies and contacts across remote cluster peers.
 *
 * Strictly filters returned search rows on normalized exact VAT/name/email before falling back to
 * `POST` creation, preventing fuzzy `?search=` substring collisions.
 *
 * @package App\Core\Sync\Infrastructure\Client
 */
final readonly class WorkspaceIdentityRemoteClient
{
    public function __construct(
        private TierRestApiClientInterface $crmClient
    ) {
    }

    /** @param array<string, mixed> $cleanData */
    public function resolveOrCreateCompany(
        string $name,
        string $rawVat,
        string $normVat,
        int $ownerId,
        array $cleanData
    ): ?int {
        $term = $normVat !== '' ? trim($rawVat) : trim($name);
        $res = $this->crmClient->get('/api/v1/workspace/engine/companies', ['search' => $term]);
        if ($res->isSuccess()) {
            $normTargetName = WorkspaceIdentityResolverService::normalizeCompanyName($name);
            foreach ($this->unwrapRows($res->data) as $row) {
                $rowVat = WorkspaceIdentityResolverService::normalizeVat(
                    (string) ($row['tax_identifier'] ?? $row['vat_id'] ?? '')
                );
                $rowName = WorkspaceIdentityResolverService::normalizeCompanyName((string) ($row['name'] ?? ''));
                $matches = $normVat !== ''
                    ? ($rowVat === $normVat)
                    : ($rowName === $normTargetName && $rowVat === '');
                if ($matches && !empty($row['id'])) {
                    return (int) $row['id'];
                }
            }
        }

        $payload = array_merge($cleanData, [
            'name'           => trim($name),
            'tax_identifier' => trim($rawVat) !== '' ? trim($rawVat) : null,
            'owner'          => $ownerId,
        ]);
        $created = $this->crmClient->post('/api/v1/workspace/engine/companies', $payload);

        return $this->extractRecordId($created->data);
    }

    /** @param array<string, mixed> $cleanData */
    public function resolveOrCreateContact(
        string $firstName,
        string $lastName,
        string $normEmail,
        ?string $phone,
        ?int $crmCompanyId,
        int $ownerId,
        array $cleanData
    ): ?int {
        $res = $this->crmClient->get('/api/v1/workspace/engine/contacts', ['search' => $normEmail]);
        if ($res->isSuccess()) {
            foreach ($this->unwrapRows($res->data) as $row) {
                $rowEmail = WorkspaceIdentityResolverService::normalizeEmail((string) ($row['email'] ?? ''));
                if ($rowEmail === $normEmail && !empty($row['id'])) {
                    return (int) $row['id'];
                }
            }
        }

        $payload = array_merge($cleanData, [
            'first_name' => trim($firstName),
            'last_name'  => trim($lastName),
            'email'      => $normEmail,
            'phone'      => $phone,
            'parent_id'  => $crmCompanyId,
            'owner'      => $ownerId,
        ]);
        $created = $this->crmClient->post('/api/v1/workspace/engine/contacts', $payload);

        return $this->extractRecordId($created->data);
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    private function unwrapRows(array $data): array
    {
        $items = $data['data']['items'] ?? ($data['data'] ?? ($data['items'] ?? []));
        if (!is_array($items)) {
            return [];
        }

        return array_values(array_filter($items, static fn(mixed $item): bool => is_array($item)));
    }

    /** @param array<string, mixed> $data */
    private function extractRecordId(array $data): ?int
    {
        $inner = isset($data['data']) && is_array($data['data']) ? $data['data'] : $data;
        $id = isset($inner['id']) ? (int) $inner['id'] : 0;

        return $id > 0 ? $id : null;
    }
}
