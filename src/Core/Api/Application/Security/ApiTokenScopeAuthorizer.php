<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Deterministic scope matcher for Bearer API keys (`*`, `system`, `read`, `write`, `<resource>:read|write`).
 */
final readonly class ApiTokenScopeAuthorizer
{
    public static function isPermitted(ServerRequestInterface $request, string $effectivePath): bool
    {
        if ($request->getAttribute('auth_type') !== 'token') {
            return true;
        }
        $scopes = $request->getAttribute('scopes');
        $rawList = is_array($scopes) ? $scopes : [];
        $normalized = array_values(array_filter(
            array_map(static fn(mixed $s): string => is_string($s) ? strtolower(trim($s)) : '', $rawList),
            static fn(string $s): bool => $s !== ''
        ));
        if ($normalized === []) {
            return false;
        }

        return self::hasMatchingScope($normalized, $request, $effectivePath);
    }

    /** @param list<string> $normalized */
    private static function hasMatchingScope(
        array $normalized,
        ServerRequestInterface $request,
        string $effectivePath,
    ): bool {
        if (in_array('*', $normalized, true) || in_array('system', $normalized, true)) {
            return true;
        }

        $isReadMethod = in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS'], true);
        if (self::isVerifiedPanelClusterBridgePermitted($normalized, $request, $isReadMethod)) {
            return true;
        }
        $targets = self::extractPathResourceTargets($effectivePath);

        return array_any(
            $normalized,
            static fn(string $s): bool => self::matchesSingleScope($s, $targets, $isReadMethod)
        );
    }

    /** @param list<string> $normalized */
    private static function isVerifiedPanelClusterBridgePermitted(
        array $normalized,
        ServerRequestInterface $request,
        bool $isReadMethod,
    ): bool {
        $issuer = $request->getAttribute('issuer_tier');
        $isPanelSigned = ($issuer === AppTier::panel() || $issuer === AppTier::panel()->value)
            && $request->getAttribute('tier_signature_verified') === true;
        if (!$isPanelSigned) {
            return false;
        }

        return in_array('cluster:write', $normalized, true)
            || ($isReadMethod && in_array('cluster:read', $normalized, true));
    }

    /**
     * @param list<string> $targets
     */
    private static function matchesSingleScope(
        string $scope,
        array $targets,
        bool $isReadMethod
    ): bool {
        if (!str_contains($scope, ':')) {
            return match ($scope) {
                'read'  => $isReadMethod,
                'write' => true,
                default => in_array($scope, $targets, true),
            };
        }
        if ($scope === 'cluster:sync' || $scope === 'cluster:heartbeat') {
            return in_array('cluster', $targets, true)
                || ($scope === 'cluster:sync' && in_array('sync', $targets, true));
        }

        [$resource, $verb] = explode(':', $scope, 2);
        $resourceMatches = $resource === '*' || in_array($resource, $targets, true);

        return $resourceMatches && match ($verb) {
            'read'       => $isReadMethod,
            'write', '*' => true,
            default      => false,
        };
    }

    /**
     * @return list<string>
     */
    private static function extractPathResourceTargets(string $effectivePath): array
    {
        $clean = '/' . ltrim($effectivePath, '/');
        $tierAlt = implode('|', array_map(static fn(string $n): string => preg_quote($n, '#'), TierRegistry::names()));
        $withoutPrefix = (string) preg_replace(
            '#^/api/v1/(?:(?:' . $tierAlt . ')/)?(?:(?:system|user|guest)/)?#i',
            '',
            $clean
        );
        $segments = array_values(array_filter(explode('/', strtolower($withoutPrefix))));
        $targets = [];
        if (isset($segments[0])) {
            $targets[] = $segments[0];
        }
        $subModuleContainers = ['engine', 'records', 'modules', 'line-items', 'line_items', 'comments'];
        if (isset($segments[1]) && in_array($segments[0] ?? '', $subModuleContainers, true)) {
            $targets[] = $segments[1];
        }

        return array_values(array_unique($targets));
    }
}
