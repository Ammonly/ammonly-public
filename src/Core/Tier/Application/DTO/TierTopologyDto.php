<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Data Transfer Object representing an architectural tier topology and cluster pairing entry.
 *
 * @package App\Core\Tier\Application\DTO
 */
final readonly class TierTopologyDto
{
    public function __construct(
        public int $id,
        public int $tierId,
        public string $name,
        public string $code,
        public string $environment,
        public string $webUrl,
        public string $apiBaseUrl,
        public ?string $apiDocUrl,
        public bool $isActive = true,
        public string $status = 'active',
        public bool $isSuspended = false,
        public ?string $description = null,
        public string $topologyMode = 'local',
        public string $pairingStatus = 'local_active',
        public ?string $nodeUuid = null,
        public ?string $nodeFingerprint = null,
        public ?string $tlsCertFingerprint = null,
        public ?string $pairedAt = null,
        public ?string $lastHeartbeatAt = null,
        public int $specialAccess = 1,
        public bool $isSearchIndexable = false,
        public string $residencyMode = 'persistent',
    ) {
    }

    public static function fromTier(AppTier $tier): self
    {
        $tierDesc = \App\Core\Tier\Domain\Service\TierRegistry::descriptor($tier->value);
        $desc = match ($tier->value) {
            'panel'    => 'Global Panel Management Console: administration, identity, and topology',
            'helpdesk' => 'Customer Service & Helpdesk Portal: ticketing, communication, and support',
            'crm'      => 'End-User SaaS CRM Business Application: sales, operations, and inventory',
            'shop'     => 'Online E-commerce Storefront: catalog, cart, checkout, B2B/B2C purchasing',
            default    => $tierDesc !== null ? $tierDesc->description : '',
        };

        $base = AppUrlResolver::resolveBaseUrl(null, false);
        $prefix = $base !== '' ? rtrim($base, '/') : '';

        return new self(
            id: $tier->tierId(),
            tierId: $tier->tierId(),
            name: $tier->displayName(),
            code: $tier->value,
            environment: 'production',
            webUrl: $prefix . '/' . $tier->folderName(),
            apiBaseUrl: $prefix . '/api/v1/' . $tier->folderName(),
            apiDocUrl: $prefix . '/' . $tier->folderName() . '/api',
            isActive: true,
            status: 'active',
            isSuspended: false,
            description: $desc,
            residencyMode: $tier->defaultResidencyMode()->value,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $id = (int) ($row['id'] ?? $row['tier_id'] ?? 1);
        $def = self::fromTier(AppTier::fromTierId($id));
        $isActive = (bool) ($row['is_active'] ?? true);
        $specialAccess = self::resolveSpecialAccess($row, $isActive);
        $effectiveActive = $isActive && $specialAccess === 1;

        return new self(
            id: $id,
            tierId: (int) ($row['tier_id'] ?? $id),
            name: (string) ($row['name'] ?? $def->name),
            code: (string) ($row['code'] ?? $def->code),
            environment: (string) ($row['environment'] ?? 'production'),
            webUrl: (string) ($row['web_url'] ?? $def->webUrl),
            apiBaseUrl: (string) ($row['api_base_url'] ?? $def->apiBaseUrl),
            apiDocUrl: self::nonEmptyString($row, 'api_doc_url') ?? $def->apiDocUrl,
            isActive: $effectiveActive,
            status: self::nonEmptyString($row, 'status') ?? ($effectiveActive ? 'active' : 'inactive'),
            isSuspended: (bool) ($row['is_suspended'] ?? false),
            description: isset($row['description']) ? (string) $row['description'] : $def->description,
            topologyMode: (string) ($row['topology_mode'] ?? 'local'),
            pairingStatus: self::nonEmptyString($row, 'pairing_status')
                ?? ($effectiveActive ? 'local_active' : 'uninstalled'),
            nodeUuid: self::nonEmptyString($row, 'node_uuid'),
            nodeFingerprint: self::nonEmptyString($row, 'node_fingerprint'),
            tlsCertFingerprint: self::nonEmptyString($row, 'tls_cert_fingerprint'),
            pairedAt: self::nonEmptyString($row, 'paired_at'),
            lastHeartbeatAt: self::nonEmptyString($row, 'last_heartbeat_at'),
            specialAccess: $specialAccess,
            isSearchIndexable: !empty($row['is_search_indexable']),
            residencyMode: self::nonEmptyString($row, 'residency_mode') ?? $def->residencyMode,
        );
    }

    /** @param array<string, mixed> $row */
    private static function resolveSpecialAccess(array $row, bool $isActive): int
    {
        if (isset($row['special_access'])) {
            return (int) $row['special_access'];
        }

        return $isActive ? 1 : 0;
    }

    /** @param array<string, mixed> $row */
    private static function nonEmptyString(array $row, string $key): ?string
    {
        $val = $row[$key] ?? null;
        if (!isset($val) || $val === '') {
            return null;
        }

        return (string) $val;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'                   => $this->id,
            'tierId'               => $this->tierId,
            'tier_id'              => $this->tierId,
            'name'                 => $this->name,
            'code'                 => $this->code,
            'environment'          => $this->environment,
            'topologyMode'         => $this->topologyMode,
            'topology_mode'        => $this->topologyMode,
            'pairingStatus'        => $this->pairingStatus,
            'pairing_status'       => $this->pairingStatus,
            'webUrl'               => $this->webUrl,
            'web_url'              => $this->webUrl,
            'apiBaseUrl'           => $this->apiBaseUrl,
            'api_base_url'         => $this->apiBaseUrl,
            'apiDocUrl'            => $this->apiDocUrl,
            'api_doc_url'          => $this->apiDocUrl,
            'nodeUuid'             => $this->nodeUuid,
            'node_uuid'            => $this->nodeUuid,
            'nodeFingerprint'      => $this->nodeFingerprint,
            'node_fingerprint'     => $this->nodeFingerprint,
            'tlsCertFingerprint'   => $this->tlsCertFingerprint,
            'tls_cert_fingerprint' => $this->tlsCertFingerprint,
            'pairedAt'             => $this->pairedAt,
            'paired_at'            => $this->pairedAt,
            'lastHeartbeatAt'      => $this->lastHeartbeatAt,
            'last_heartbeat_at'    => $this->lastHeartbeatAt,
            'isActive'             => $this->isActive,
            'is_active'            => $this->isActive,
            'isSearchIndexable'    => $this->isSearchIndexable,
            'is_search_indexable'  => $this->isSearchIndexable,
            'residencyMode'        => $this->residencyMode,
            'residency_mode'       => $this->residencyMode,
            'specialAccess'        => $this->specialAccess,
            'special_access'       => $this->specialAccess,
            'status'               => $this->status,
            'isSuspended'          => $this->isSuspended,
            'description'          => $this->description,
        ];
    }
}
