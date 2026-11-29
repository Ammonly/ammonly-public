<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Immutable Level-1 Compiled API Manifest for a single architectural tier.
 *
 * Represents the upper capability ceiling of installed active modules, actions,
 * and 3-plane endpoints (`system`, `user`, `guest`) on a given tier, protected
 * by TUF-style epoch and expiration metadata.
 *
 * @package App\Core\Api\Domain\Model
 */
final readonly class TierCompiledManifest
{
    /** @var array<string, array<string, list<ApiMethodDefinition>>> */
    private array $methodsByPlaneAndVerb;

    /**
     * @param array<string, ApiMethodDefinition> $methodsByCode
     * @param array<string, list<string>>        $moduleFieldsByModule
     * @param list<string>                       $activeModules
     * @param list<string>                       $disabledModules
     */
    public function __construct(
        public AppTier $tier,
        public int $epoch,
        public int $compiledAt,
        public int $expiresAt,
        public array $methodsByCode,
        public array $moduleFieldsByModule = [],
        public array $activeModules = [],
        public string $signature = '',
        public array $disabledModules = [],
    ) {
        $indexed = [];
        foreach ($this->methodsByCode as $method) {
            $plane = $method->apiPlane->value;
            $verb = strtoupper($method->httpMethod);
            $indexed[$plane][$verb][] = $method;
        }
        $this->methodsByPlaneAndVerb = $indexed;
    }

    /**
     * Checks whether the manifest is still within its anti-freeze TUF validity window.
     */
    public function isFresh(int $expectedEpoch, ?int $now = null): bool
    {
        $ts = $now ?? time();

        return $this->epoch === $expectedEpoch && $this->expiresAt > $ts;
    }

    /**
     * Returns all compiled methods belonging to a specific plane.
     *
     * @return list<ApiMethodDefinition>
     */
    public function getMethodsForPlane(ApiPlane $plane): array
    {
        $result = [];
        foreach ($this->methodsByCode as $method) {
            if ($method->apiPlane === $plane) {
                $result[] = $method;
            }
        }

        return $result;
    }

    /**
     * Returns active compiled field keys for a module on this tier.
     *
     * @return list<string>
     */
    public function getModuleFields(string $moduleName): array
    {
        return $this->moduleFieldsByModule[$moduleName] ?? [];
    }

    /**
     * Checks whether a module is active in the compiled tier manifest.
     */
    public function hasActiveModule(string $moduleName): bool
    {
        return in_array($moduleName, $this->activeModules, true);
    }

    /** Checks whether a module is explicitly deactivated/archived on this tier. */
    public function isDisabledModule(string $moduleName): bool
    {
        return in_array($moduleName, $this->disabledModules, true);
    }

    /**
     * Matches an HTTP verb and normalized path within a specific API plane.
     */
    public function matchEndpoint(ApiPlane $plane, string $httpMethod, string $path): ?ApiMethodDefinition
    {
        $verb = strtoupper($httpMethod);
        $candidates = array_merge(
            $this->methodsByPlaneAndVerb[$plane->value][$verb] ?? [],
            $verb !== '*' ? ($this->methodsByPlaneAndVerb[$plane->value]['*'] ?? []) : []
        );
        $normalizedTarget = $this->normalizePlanePath($plane, $path);

        foreach ($candidates as $candidate) {
            $candidateNorm = $this->normalizePlanePath($plane, $candidate->routePattern);
            if ($candidateNorm === $normalizedTarget) {
                return $candidate;
            }
        }

        foreach ($candidates as $candidate) {
            $candidateNorm = $this->normalizePlanePath($plane, $candidate->routePattern);
            if ($this->matchesParameterizedPattern($normalizedTarget, $candidateNorm)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Serializes manifest data (excluding outer signature) for hashing/OPcache export.
     *
     * @return array<string, mixed>
     */
    public function toUnsignedPayloadArray(): array
    {
        $methods = [];
        foreach ($this->methodsByCode as $code => $definition) {
            $methods[$code] = $definition->toCompiledArray();
        }
        ksort($methods);

        $fields = $this->moduleFieldsByModule;
        ksort($fields);

        $modules = array_values(array_unique($this->activeModules));
        sort($modules);
        $disabled = array_values(array_unique($this->disabledModules));
        sort($disabled);

        return [
            'tier'             => $this->tier->value,
            'epoch'            => $this->epoch,
            'compiled_at'      => $this->compiledAt,
            'expires_at'       => $this->expiresAt,
            'active_modules'   => $modules,
            'disabled_modules' => $disabled,
            'module_fields'    => $fields,
            'methods'          => $methods,
        ];
    }

    /**
     * Rehydrates manifest from persisted OPcache array.
     *
     * @param array<string, mixed> $raw
     */
    public static function fromCompiledArray(array $raw): self
    {
        $tier = AppTier::tryFromProfile((string) ($raw['tier'] ?? 'panel')) ?? AppTier::from('panel');

        return new self(
            tier:                 $tier,
            epoch:                (int) ($raw['epoch'] ?? 1),
            compiledAt:           (int) ($raw['compiled_at'] ?? 0),
            expiresAt:            (int) ($raw['expires_at'] ?? 0),
            methodsByCode:        self::hydrateMethods($raw['methods'] ?? null),
            moduleFieldsByModule: self::hydrateModuleFields($raw['module_fields'] ?? null),
            activeModules:        self::hydrateStringList($raw['active_modules'] ?? null),
            signature:            (string) ($raw['signature'] ?? ''),
            disabledModules:      self::hydrateStringList($raw['disabled_modules'] ?? null),
        );
    }

    /** @return array<string, ApiMethodDefinition> */
    private static function hydrateMethods(mixed $rawMethods): array
    {
        if (!is_array($rawMethods)) {
            return [];
        }
        $methods = [];
        foreach ($rawMethods as $code => $entry) {
            if (is_array($entry)) {
                $def = ApiMethodDefinition::fromCompiledArray($entry);
                $methods[is_string($code) && $code !== '' ? $code : $def->methodCode] = $def;
            }
        }

        return $methods;
    }

    /** @return array<string, list<string>> */
    private static function hydrateModuleFields(mixed $rawFields): array
    {
        if (!is_array($rawFields)) {
            return [];
        }
        $moduleFields = [];
        foreach ($rawFields as $mod => $fieldList) {
            if (is_string($mod) && is_array($fieldList)) {
                $moduleFields[$mod] = array_values(array_filter($fieldList, 'is_string'));
            }
        }

        return $moduleFields;
    }

    /** @return list<string> */
    private static function hydrateStringList(mixed $rawList): array
    {
        return is_array($rawList) ? array_values(array_filter($rawList, 'is_string')) : [];
    }

    private function normalizePlanePath(ApiPlane $plane, string $path): string
    {
        $clean = trim($path, '/');
        if (str_starts_with($clean, 'api/v1/')) {
            $clean = substr($clean, strlen('api/v1/'));
        }
        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        if ($tierAlt !== '') {
            $clean = (string) preg_replace('#^(?:' . $tierAlt . ')(?:/|$)#', '', $clean);
        }
        if (str_starts_with($clean, $plane->value . '/')) {
            $clean = substr($clean, strlen($plane->value) + 1);
        } elseif ($clean === $plane->value) {
            $clean = '';
        }

        return '/api/v1/' . $plane->value . ($clean !== '' ? '/' . $clean : '');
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
