<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Value Object representing a single compiled REST API method definition.
 *
 * Encapsulates route pattern, HTTP verb, API plane (System / User / Guest),
 * 4-pillar CBAC capability metadata, field projections, and ASVS 5.0 protocol flags.
 *
 * @package App\Core\Api\Domain\Model
 */
final readonly class ApiMethodDefinition
{
    /** @var list<AppTier> */
    public array $allowedTiers;

    /**
     * @param list<AppTier>|null $allowedTiers
     * @param list<string>|null  $fieldsRead
     * @param list<string>|null  $fieldsWrite
     */
    public function __construct(
        public string $methodCode,
        public string $httpMethod,
        public string $routePattern,
        public string $moduleName,
        public string $requiredScope = '',
        public ApiAccessLevel $accessLevel = ApiAccessLevel::Authenticated,
        ?array $allowedTiers = null,
        public bool $isModuleScoped = false,
        public bool $isPanelOnly = false,
        public string $description = '',
        public string $category = 'Core',
        public ApiPlane $apiPlane = ApiPlane::User,
        public string $capabilityType = 'view',
        public string $capabilityKey = '',
        public ?array $fieldsRead = null,
        public ?array $fieldsWrite = null,
        public bool $requiresIdempotency = false,
        public bool $requiresStepUpSudo = false,
        public bool $includeInOpenApi = true,
        public ?bool $paginated = null,
    ) {
        $this->allowedTiers = $allowedTiers ?? [AppTier::from('panel')];
    }

    /**
     * Checks if this method is allowed for the given tier.
     */
    public function isAllowedForTier(AppTier $tier): bool
    {
        if ($this->isPanelOnly && !$tier->isControlPlane()) {
            return false;
        }

        return in_array($tier, $this->allowedTiers, true);
    }

    /**
     * Resolves the effective required capability scope for this API method.
     */
    public function effectiveRequiredScope(): string
    {
        return $this->requiredScope !== '' ? $this->requiredScope : $this->derivedDomainScope();
    }

    /**
     * Returns all scope strings that satisfy authorization for this method.
     *
     * @return list<string>
     */
    public function acceptedScopes(): array
    {
        $scopes = [
            '*',
            'system',
            $this->effectiveRequiredScope(),
            $this->derivedDomainScope(),
            $this->methodCode,
        ];

        return array_values(array_unique(array_filter($scopes, static fn(string $s): bool => $s !== '')));
    }

    /**
     * Formats canonical 3-plane route pattern (`/api/v1/{tier}/{plane}/...` or `/api/v1/{plane}/...`).
     */
    public function canonicalPlaneRoutePattern(?AppTier $tier = null): string
    {
        $clean = trim($this->routePattern, '/');
        if (str_starts_with($clean, 'api/v1/')) {
            $clean = substr($clean, strlen('api/v1/'));
        }
        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        if ($tierAlt !== '') {
            $clean = (string) preg_replace('#^(?:' . $tierAlt . ')(?:/|$)#', '', $clean);
        }
        $clean = (string) preg_replace('#^(?:system|user|guest)(?:/|$)#', '', $clean);

        $tierSegment = $tier !== null ? $tier->folderName() . '/' : '';
        $suffix = $clean !== '' ? '/' . $clean : '';

        return '/api/v1/' . $tierSegment . $this->apiPlane->value . $suffix;
    }

    /**
     * Serializes definition into an OPcache-friendly associative array.
     *
     * @return array<string, mixed>
     */
    public function toCompiledArray(): array
    {
        return [
            'method_code'           => $this->methodCode,
            'http_method'           => $this->httpMethod,
            'route_pattern'         => $this->routePattern,
            'module_name'           => $this->moduleName,
            'required_scope'        => $this->requiredScope,
            'access_level'          => $this->accessLevel->value,
            'allowed_tiers'         => array_values(
                array_map(static fn(AppTier $t): string => $t->value, $this->allowedTiers)
            ),
            'is_module_scoped'      => $this->isModuleScoped,
            'is_panel_only'         => $this->isPanelOnly,
            'description'           => $this->description,
            'category'              => $this->category,
            'api_plane'             => $this->apiPlane->value,
            'capability_type'       => $this->capabilityType,
            'capability_key'        => $this->capabilityKey,
            'fields_read'           => $this->fieldsRead,
            'fields_write'          => $this->fieldsWrite,
            'requires_idempotency'  => $this->requiresIdempotency,
            'requires_step_up_sudo' => $this->requiresStepUpSudo,
            'paginated'             => $this->paginated,
        ];
    }

    /**
     * Rehydrates an ApiMethodDefinition from a compiled array entry.
     *
     * @param array<string, mixed> $data
     */
    public static function fromCompiledArray(array $data): self
    {
        $rawTiers = is_array($data['allowed_tiers'] ?? null) ? $data['allowed_tiers'] : ['panel'];
        $tiers = [];
        foreach ($rawTiers as $tierVal) {
            $tier = is_string($tierVal) ? AppTier::tryFromProfile($tierVal) : null;
            if ($tier !== null) {
                $tiers[] = $tier;
            }
        }

        return new self(
            methodCode:          (string) ($data['method_code'] ?? ''),
            httpMethod:          (string) ($data['http_method'] ?? 'GET'),
            routePattern:        (string) ($data['route_pattern'] ?? '/api/v1/health'),
            moduleName:          (string) ($data['module_name'] ?? 'core'),
            requiredScope:       (string) ($data['required_scope'] ?? ''),
            accessLevel:         ApiAccessLevel::tryFrom((string) ($data['access_level'] ?? ''))
                                     ?? ApiAccessLevel::Authenticated,
            allowedTiers:        $tiers !== [] ? $tiers : [AppTier::from('panel')],
            isModuleScoped:      (bool) ($data['is_module_scoped'] ?? false),
            isPanelOnly:         (bool) ($data['is_panel_only'] ?? false),
            description:         (string) ($data['description'] ?? ''),
            category:            (string) ($data['category'] ?? 'Core'),
            apiPlane:            ApiPlane::tryFromSegment((string) ($data['api_plane'] ?? 'user')) ?? ApiPlane::User,
            capabilityType:      (string) ($data['capability_type'] ?? 'view'),
            capabilityKey:       (string) ($data['capability_key'] ?? ''),
            fieldsRead:          self::normalizeNullableStringList($data['fields_read'] ?? null),
            fieldsWrite:         self::normalizeNullableStringList($data['fields_write'] ?? null),
            requiresIdempotency: (bool) ($data['requires_idempotency'] ?? false),
            requiresStepUpSudo:  (bool) ($data['requires_step_up_sudo'] ?? false),
            paginated:           is_bool($data['paginated'] ?? null) ? $data['paginated'] : null,
        );
    }

    /** @return list<string>|null */
    private static function normalizeNullableStringList(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $list = [];
        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $list[] = $item;
            }
        }

        return array_values(array_unique($list));
    }

    private function derivedDomainScope(): string
    {
        $domain = strtolower(trim($this->moduleName)) ?: 'core';
        $verb = strtoupper(trim($this->httpMethod));
        $accessType = in_array($verb, ['GET', 'HEAD', 'OPTIONS'], true) ? 'read' : 'write';

        return "{$domain}:{$accessType}";
    }
}
