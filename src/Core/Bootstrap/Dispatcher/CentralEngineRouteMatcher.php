<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;

/**
 * Route pattern matcher and remote context redirect resolver for CentralEngine modules.
 */
final readonly class CentralEngineRouteMatcher
{
    /**
     * Matches request URI path against active module route patterns.
     *
     * @param array<ModuleMetadata> $activeModules
     * @return array{0: ?ModuleMetadata, 1: string, 2: ?int}
     */
    public function matchModuleRoute(string $trimPath, array $activeModules): array
    {
        foreach ($activeModules as $meta) {
            $matched = $this->matchSingleModuleRoute($trimPath, $meta);
            if ($matched !== null) {
                return [$meta, $matched[0], $matched[1]];
            }
        }

        return [null, 'index', null];
    }

    /**
     * Matches path against candidate prefixes for a single module.
     *
     * @return array{0: string, 1: ?int}|null
     */
    public function matchSingleModuleRoute(string $trimPath, ModuleMetadata $meta): ?array
    {
        $candidates = $this->buildCandidatePrefixes($meta);
        $normalizedPath = $this->normalizeSpacedRecordId($trimPath);

        foreach ($candidates as $prefix) {
            $match = match (true) {
                $normalizedPath === $prefix => ['index', null],
                $normalizedPath === $prefix . '/grid' => ['index', null],
                $normalizedPath === $prefix . '/create' => ['create', null],
                (bool) preg_match('#^' . preg_quote($prefix, '#') . '/(?:detail/)?(\d+)$#', $normalizedPath, $m)
                    => ['detail', (int) $m[1]],
                (bool) preg_match('#^' . preg_quote($prefix, '#') . '/(\d+)/edit$#', $normalizedPath, $m)
                    => ['edit', (int) $m[1]],
                (bool) preg_match('#^' . preg_quote($prefix, '#') . '/edit/(\d+)$#', $normalizedPath, $m)
                    => ['edit', (int) $m[1]],
                default => null,
            };
            if ($match !== null) {
                return $match;
            }
        }

        return null;
    }

    /**
     * Resolves redirect response if current module is not available in remote host context.
     *
     * @param array<ModuleMetadata> $activeModules
     */
    public function resolveRemoteRedirect(
        ModuleMetadata $matchedModule,
        array $activeModules,
        ?InstanceContextManagerInterface $instanceContextManager,
        Psr17Factory $psr17Factory
    ): ?ResponseInterface {
        $isRemote = $instanceContextManager !== null && $instanceContextManager->isRemote();
        $activeHostId = $isRemote ? max(2, $instanceContextManager->getActiveInstanceId()) : 1;
        if (!$isRemote || $matchedModule->isAvailableForHost($activeHostId)) {
            return null;
        }

        foreach ($activeModules as $meta) {
            if ($meta->isAvailableForHost($activeHostId)) {
                $targetUrl = '/' . trim($meta->routeUrl, '/');

                return $psr17Factory->createResponse(302)->withHeader('Location', $targetUrl);
            }
        }

        return null;
    }

    /** @return list<string> */
    private function buildCandidatePrefixes(ModuleMetadata $meta): array
    {
        $basePath = '/' . trim($meta->routeUrl, '/');
        $altPath = '/' . trim($meta->name, '/');
        $dashPath = '/' . str_replace('_', '-', trim($meta->name, '/'));
        $slashPath = '/' . str_replace('_', '/', trim($meta->name, '/'));
        $aliases = $meta->routeAliases !== []
            ? $meta->routeAliases
            : SqlModuleCatalogReader::getBootstrapRouteAliases($meta->name);

        $tierScoped = [];
        foreach (AppTier::cases() as $tier) {
            $tp = '/' . $tier->value;
            $tierScoped[] = $tp . $basePath;
            $tierScoped[] = $tp . $altPath;
            $tierScoped[] = $tp . $slashPath;
            $tierScoped[] = $tp . $dashPath;
            foreach ($aliases as $alias) {
                $tierScoped[] = $tp . '/' . ltrim($alias, '/');
            }
        }

        return array_values(array_unique([
            $basePath,
            $altPath,
            $dashPath,
            $slashPath,
            ...$aliases,
            ...$tierScoped,
            '/system' . $basePath,
            '/engine' . $basePath,
            '/engine' . $altPath,
            '/records' . $basePath,
            '/records' . $altPath,
            '/app' . $basePath,
            '/app' . $altPath,
        ]));
    }

    private function normalizeSpacedRecordId(string $trimPath): string
    {
        if (!str_contains($trimPath, '%20') && !str_contains($trimPath, ' ')) {
            return $trimPath;
        }

        return (string) preg_replace_callback(
            '#/(detail/|edit/)?([0-9\s%]+?)(/edit)?$#',
            static function (array $m): string {
                $prefixPart = $m[1];
                $cleanDigits = str_replace(['%20', ' '], '', $m[2]);
                $suffixPart = $m[3] ?? '';

                return ctype_digit($cleanDigits) ? '/' . $prefixPart . $cleanDigits . $suffixPart : $m[0];
            },
            $trimPath
        );
    }
}
