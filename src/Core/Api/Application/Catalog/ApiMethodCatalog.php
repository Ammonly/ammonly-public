<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * High-performance In-Memory Catalog and Pattern Matcher for REST API methods.
 *
 * @package App\Core\Api\Application\Catalog
 */
final class ApiMethodCatalog
{
    /** @var array<string, ApiMethodDefinition> */
    private array $methodsByCode = [];

    /** @var array<string, list<ApiMethodDefinition>> */
    private array $methodsByHttpVerb = [];

    /**
     * ApiMethodCatalog constructor.
     *
     * @param list<ApiMethodDefinition> $initialMethods Optional initial method list.
     */
    public function __construct(array $initialMethods = [])
    {
        if (!empty($initialMethods)) {
            foreach ($initialMethods as $method) {
                $this->register($method);
            }
        } else {
            $this->registerCoreBaseline();
        }
    }

    /**
     * Registers an API method definition, replacing any prior verb-index entry for the same code.
     */
    public function register(ApiMethodDefinition $method): void
    {
        if (isset($this->methodsByCode[$method->methodCode])) {
            $previous = $this->methodsByCode[$method->methodCode];
            $prevVerb = strtoupper($previous->httpMethod);
            $this->removeFromVerbIndex($prevVerb, $previous->methodCode);
            if ($prevVerb !== '*') {
                $this->removeFromVerbIndex('*', $previous->methodCode);
            }
        }
        $this->methodsByCode[$method->methodCode] = $method;
        $verb = strtoupper($method->httpMethod);
        $this->methodsByHttpVerb[$verb][] = $method;
        if ($verb !== '*') {
            $this->methodsByHttpVerb['*'][] = $method;
        }
    }

    private function removeFromVerbIndex(string $verb, string $methodCode): void
    {
        if (!isset($this->methodsByHttpVerb[$verb])) {
            return;
        }
        $this->methodsByHttpVerb[$verb] = array_values(array_filter(
            $this->methodsByHttpVerb[$verb],
            static fn(ApiMethodDefinition $def): bool => $def->methodCode !== $methodCode
        ));
    }

    /**
     * Finds matching method definition by HTTP verb and normalized path.
     *
     * @param string $httpMethod HTTP verb (GET, POST, etc.).
     * @param string $path       Normalized path (e.g. /api/v1/user/profile).
     * @return ApiMethodDefinition|null Matching definition or null.
     */
    public function match(string $httpMethod, string $path): ?ApiMethodDefinition
    {
        $verb = strtoupper($httpMethod);
        $candidates = $this->methodsByHttpVerb[$verb] ?? [];

        foreach ($candidates as $candidate) {
            if ($candidate->routePattern === $path) {
                return $candidate;
            }
        }

        return array_find(
            $candidates,
            fn(ApiMethodDefinition $candidate): bool => $this->pathMatchesPattern($path, $candidate->routePattern)
        );
    }

    /**
     * Checks if given path matches candidate route pattern.
     */
    private function pathMatchesPattern(string $path, string $pattern): bool
    {
        if ($path === $pattern) {
            return true;
        }

        if (!str_contains($pattern, '{')) {
            return false;
        }

        $escaped = preg_quote($pattern, '#');
        $regex = '#^' . preg_replace('#\\\\\{\w+\\\\\}#', '([^/]+)', $escaped) . '$#';

        return (bool) preg_match($regex, $path);
    }

    /**
     * Resolves canonical dot-notation method code from HTTP verb and path.
     */
    public static function canonicalCode(string $httpMethod, string $path): string
    {
        $verb = strtoupper($httpMethod);
        $clean = trim($path, '/');
        if (str_starts_with($clean, 'api/v1/')) {
            $clean = substr($clean, strlen('api/v1/'));
        }

        if (preg_match('#^modules/(\w+)(?:/([^/]+))?$#', $clean, $m)) {
            $mod = $m[1];
            $hasId = isset($m[2]);
            $action = match ($verb) {
                'GET'          => $hasId ? 'read' : 'list',
                'POST'         => 'create',
                'PUT', 'PATCH' => 'update',
                'DELETE'       => 'delete',
                default        => strtolower($verb),
            };
            return "module.{$mod}.{$action}";
        }

        return str_replace('/', '.', $clean);
    }

    /**
     * Returns all registered method definitions.
     *
     * @return list<ApiMethodDefinition>
     */
    public function getAll(): array
    {
        return array_values($this->methodsByCode);
    }

    /**
     * Returns all methods permitted for the given tier.
     *
     * @return list<ApiMethodDefinition>
     */
    public function getForTier(AppTier $tier): array
    {
        return array_values(array_filter(
            $this->methodsByCode,
            static fn (ApiMethodDefinition $m): bool => $m->isAllowedForTier($tier)
        ));
    }

    /**
     * Registers baseline core API methods.
     */
    private function registerCoreBaseline(): void
    {
        BaselineApiMethodRegistrar::registerAll($this);
    }
}
