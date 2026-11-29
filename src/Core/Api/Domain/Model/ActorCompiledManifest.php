<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Immutable Level-2 Compiled API Manifest tailored to a specific Actor / PermissionVectorHash.
 *
 * Contains the exact intersection `TierManifest ∩ Access ∩ Profile ∩ ApiScopes`,
 * pre-computed `fields_read` / `fields_write` allowlists, and `ephemeral_token` flags.
 *
 * @package App\Core\Api\Domain\Model
 */
final readonly class ActorCompiledManifest
{
    /** @var array<string, list<ApiMethodDefinition>> */
    private array $methodsByVerb;

    /**
     * @param array<string, ApiMethodDefinition> $methodsByCode
     * @param array<string, list<string>>        $fieldsReadByModule
     * @param array<string, list<string>>        $fieldsWriteByModule
     * @param list<string>                       $ephemeralTokenMethodCodes
     */
    public function __construct(
        public string $permissionVectorHash,
        public AppTier $tier,
        public ApiPlane $plane,
        public int $tierEpoch,
        public int $actorPermEpoch,
        public int $compiledAt,
        public int $expiresAt,
        public array $methodsByCode,
        public array $fieldsReadByModule = [],
        public array $fieldsWriteByModule = [],
        public array $ephemeralTokenMethodCodes = [],
        public string $signature = '',
    ) {
        $indexed = [];
        foreach ($this->methodsByCode as $method) {
            $verb = strtoupper($method->httpMethod);
            $indexed[$verb][] = $method;
        }
        $this->methodsByVerb = $indexed;
    }

    /**
     * Checks whether this actor manifest matches current epochs and TUF expiration window.
     */
    public function isFresh(int $expectedTierEpoch, int $expectedActorEpoch, ?int $now = null): bool
    {
        $ts = $now ?? time();

        return $this->tierEpoch === $expectedTierEpoch
            && $this->actorPermEpoch === $expectedActorEpoch
            && $this->expiresAt > $ts;
    }

    /**
     * Matches an authorized endpoint for this actor by HTTP verb and path.
     */
    public function matchEndpoint(string $httpMethod, string $path): ?ApiMethodDefinition
    {
        $verb = strtoupper($httpMethod);
        $candidates = array_merge(
            $this->methodsByVerb[$verb] ?? [],
            $verb !== '*' ? ($this->methodsByVerb['*'] ?? []) : []
        );
        $target = $this->normalizePlanePath($path);

        foreach ($candidates as $candidate) {
            if ($this->normalizePlanePath($candidate->routePattern) === $target) {
                return $candidate;
            }
        }

        foreach ($candidates as $candidate) {
            $pattern = $this->normalizePlanePath($candidate->routePattern);
            if ($this->matchesParameterizedPattern($target, $pattern)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Checks whether the given method requires an ephemeral resource token (e.g. guest order token).
     */
    public function requiresEphemeralToken(string $methodCode): bool
    {
        return in_array($methodCode, $this->ephemeralTokenMethodCodes, true);
    }

    /**
     * Returns readable field keys for a module (`null` when unrestricted system module without field metadata).
     *
     * @return list<string>|null
     */
    public function getReadableFields(string $moduleName): ?array
    {
        return $this->fieldsReadByModule[$moduleName] ?? null;
    }

    /**
     * Returns writable field keys for a module (`null` when unrestricted system module without field metadata).
     *
     * @return list<string>|null
     */
    public function getWritableFields(string $moduleName): ?array
    {
        return $this->fieldsWriteByModule[$moduleName] ?? null;
    }

    /**
     * Serializes unsigned payload for TUF signing and OPcache storage.
     *
     * @return array<string, mixed>
     */
    public function toUnsignedPayloadArray(): array
    {
        $methods = [];
        foreach ($this->methodsByCode as $code => $def) {
            $methods[$code] = $def->toCompiledArray();
        }
        ksort($methods);

        $readMap = $this->fieldsReadByModule;
        ksort($readMap);
        $writeMap = $this->fieldsWriteByModule;
        ksort($writeMap);
        $ephemeral = array_values(array_unique($this->ephemeralTokenMethodCodes));
        sort($ephemeral);

        return [
            'vector_hash'           => $this->permissionVectorHash,
            'tier'                  => $this->tier->value,
            'plane'                 => $this->plane->value,
            'tier_epoch'            => $this->tierEpoch,
            'actor_perm_epoch'      => $this->actorPermEpoch,
            'compiled_at'           => $this->compiledAt,
            'expires_at'            => $this->expiresAt,
            'fields_read'           => $readMap,
            'fields_write'          => $writeMap,
            'ephemeral_token_codes' => $ephemeral,
            'methods'               => $methods,
        ];
    }

    /**
     * Rehydrates ActorCompiledManifest from OPcache array.
     *
     * @param array<string, mixed> $raw
     */
    public static function fromCompiledArray(array $raw): self
    {
        $tier = AppTier::tryFromProfile((string) ($raw['tier'] ?? 'panel')) ?? AppTier::from('panel');
        $plane = ApiPlane::tryFromSegment((string) ($raw['plane'] ?? 'user')) ?? ApiPlane::User;

        $methods = [];
        $rawMethods = is_array($raw['methods'] ?? null) ? $raw['methods'] : [];
        foreach ($rawMethods as $code => $entry) {
            if (is_array($entry)) {
                $def = ApiMethodDefinition::fromCompiledArray($entry);
                $methods[is_string($code) && $code !== '' ? $code : $def->methodCode] = $def;
            }
        }

        return new self(
            permissionVectorHash:      (string) ($raw['vector_hash'] ?? ''),
            tier:                      $tier,
            plane:                     $plane,
            tierEpoch:                 (int) ($raw['tier_epoch'] ?? 1),
            actorPermEpoch:            (int) ($raw['actor_perm_epoch'] ?? 1),
            compiledAt:                (int) ($raw['compiled_at'] ?? 0),
            expiresAt:                 (int) ($raw['expires_at'] ?? 0),
            methodsByCode:             $methods,
            fieldsReadByModule:        self::normalizeFieldMap($raw['fields_read'] ?? null),
            fieldsWriteByModule:       self::normalizeFieldMap($raw['fields_write'] ?? null),
            ephemeralTokenMethodCodes: is_array($raw['ephemeral_token_codes'] ?? null)
                ? array_values(array_filter($raw['ephemeral_token_codes'], 'is_string'))
                : [],
            signature:                 (string) ($raw['signature'] ?? ''),
        );
    }

    /** @return array<string, list<string>> */
    private static function normalizeFieldMap(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $map = [];
        foreach ($raw as $mod => $fields) {
            if (is_string($mod) && is_array($fields)) {
                $map[$mod] = array_values(array_filter($fields, 'is_string'));
            }
        }

        return $map;
    }

    private function normalizePlanePath(string $path): string
    {
        $clean = trim($path, '/');
        if (str_starts_with($clean, 'api/v1/')) {
            $clean = substr($clean, strlen('api/v1/'));
        }
        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        if ($tierAlt !== '') {
            $clean = (string) preg_replace('#^(?:' . $tierAlt . ')(?:/|$)#', '', $clean);
        }
        if (str_starts_with($clean, $this->plane->value . '/')) {
            $clean = substr($clean, strlen($this->plane->value) + 1);
        } elseif ($clean === $this->plane->value) {
            $clean = '';
        }

        return '/api/v1/' . $this->plane->value . ($clean !== '' ? '/' . $clean : '');
    }

    private function matchesParameterizedPattern(string $path, string $pattern): bool
    {
        if (!str_contains($pattern, '{')) {
            return false;
        }
        $escaped = preg_quote($pattern, '#');
        $regex = '#^' . preg_replace('#\\\\\{\w+\\\\\}#', '([^/]+)', $escaped) . '$#';

        return (bool) preg_match($regex, $path);
    }
}
