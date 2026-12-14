<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Security\Http\SafeReturnUrlResolver;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig helpers `amm_nav()` and `amm_url()` emitting progressive-enhancement navigation attributes
 * for `AmmonlySurfaceNavigator` (`workspace` View Transitions swap & `drawer` Peek/Form Offcanvas).
 */
final class TwigSurfaceNavigationExtension extends AbstractExtension
{
    private const array ALLOWED_SURFACES = ['workspace', 'drawer', 'modal', 'page'];
    private const array ALLOWED_ACTIONS = ['index', 'list', 'detail', 'peek', 'edit', 'create', 'workspace'];

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction(
                'amm_nav',
                $this->renderNavAttributes(...),
                ['needs_context' => true, 'is_safe' => ['html']]
            ),
            new TwigFunction(
                'amm_url',
                $this->buildSurfaceUrl(...),
                ['needs_context' => true]
            ),
        ];
    }

    /**
     * @param array<string, mixed> $twigContext
     * @param array<string, mixed> $options
     */
    public function renderNavAttributes(
        array $twigContext,
        ModuleMetadata|string $module,
        string $action = 'detail',
        int|string|null $recordId = null,
        array $options = [],
    ): string {
        $merged = self::withContextDefaults($twigContext, $module, $options);

        return self::renderNavAttributesStatic(
            $module instanceof ModuleMetadata ? $module->name : $module,
            $action,
            $recordId,
            $merged
        );
    }

    /**
     * @param array<string, mixed> $twigContext
     * @param array<string, mixed> $options
     */
    public function buildSurfaceUrl(
        array $twigContext,
        ModuleMetadata|string $module,
        string $action = 'index',
        int|string|null $recordId = null,
        array $options = [],
    ): string {
        $merged = self::withContextDefaults($twigContext, $module, $options);

        return self::buildSurfaceUrlStatic(
            $module instanceof ModuleMetadata ? $module->name : $module,
            $action,
            $recordId,
            $merged
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function renderNavAttributesStatic(
        string $moduleName,
        string $action = 'detail',
        int|string|null $recordId = null,
        array $options = [],
    ): string {
        $cleanModule = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($moduleName)) ?? '';
        $normalizedAction = self::normalizeAction($action);
        $surface = self::resolveSurfaceMode($normalizedAction, $options);
        $href = self::buildSurfaceUrlStatic($cleanModule, $normalizedAction, $recordId, $options);
        $linkAttrName = (($options['tag'] ?? 'a') === 'button') ? 'data-amm-href' : 'href';

        $attrs = [
            $linkAttrName     => $href,
            'data-amm-nav'    => $surface,
            'data-amm-module' => $cleanModule,
            'data-amm-action' => $normalizedAction === 'peek' ? 'detail' : $normalizedAction,
        ];
        if ($recordId !== null && (string) $recordId !== '' && (int) $recordId > 0) {
            $attrs['data-amm-record-id'] = (string) (int) $recordId;
        }
        $tab = isset($options['tab']) && is_string($options['tab']) ? trim($options['tab']) : '';
        if ($tab !== '' && preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $tab) === 1) {
            $attrs['data-amm-tab'] = $tab;
        }
        $returnUrl = isset($options['return_url']) && is_string($options['return_url'])
            ? SafeReturnUrlResolver::sanitize($options['return_url'])
            : null;
        if ($returnUrl !== null) {
            $attrs['data-amm-return-url'] = $returnUrl;
        }

        $chunks = [];
        foreach ($attrs as $name => $value) {
            $chunks[] = $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }

        return implode(' ', $chunks);
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function buildSurfaceUrlStatic(
        string $moduleName,
        string $action = 'index',
        int|string|null $recordId = null,
        array $options = [],
    ): string {
        if (isset($options['href']) && is_string($options['href']) && trim($options['href']) !== '') {
            return SafeReturnUrlResolver::sanitize($options['href']) ?? '/';
        }

        $moduleBase = self::resolveModuleBasePath($moduleName, $options);
        $normalizedAction = self::normalizeAction($action);
        $cleanId = self::resolvePositiveRecordId($recordId);
        $path = self::appendActionPath($moduleBase, $normalizedAction, $cleanId);
        $query = self::buildSurfaceQuery($options);

        if ($query === []) {
            return $path;
        }

        return $path . '?' . http_build_query($query);
    }

    private static function resolvePositiveRecordId(int|string|null $recordId): ?int
    {
        if ($recordId === null || (int) $recordId <= 0) {
            return null;
        }

        return (int) $recordId;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function resolveModuleBasePath(string $moduleName, array $options): string
    {
        $cleanModule = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($moduleName)) ?? '';
        $basePath = '';
        if (isset($options['base_path']) && is_string($options['base_path'])) {
            $basePath = rtrim(trim($options['base_path']), '/');
        }
        $rawRoute = '/' . $cleanModule;
        if (isset($options['route_url']) && is_string($options['route_url']) && trim($options['route_url']) !== '') {
            $rawRoute = '/' . trim($options['route_url'], '/');
        }
        $needsPrefix = $basePath !== '' && !str_starts_with($rawRoute, $basePath . '/') && $rawRoute !== $basePath;

        return $needsPrefix ? $basePath . $rawRoute : $rawRoute;
    }

    private static function appendActionPath(string $moduleBase, string $normalizedAction, ?int $cleanId): string
    {
        return match (true) {
            $normalizedAction === 'create' => $moduleBase . '/create',
            $normalizedAction === 'edit' && $cleanId !== null => $moduleBase . '/' . $cleanId . '/edit',
            in_array($normalizedAction, ['detail', 'peek'], true) && $cleanId !== null
                => $moduleBase . '/' . $cleanId,
            default => $moduleBase,
        };
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function buildSurfaceQuery(array $options): array
    {
        $query = is_array($options['query'] ?? null) ? $options['query'] : [];
        if (isset($options['tab']) && is_string($options['tab']) && trim($options['tab']) !== '') {
            $query['tab'] = trim($options['tab']);
        }
        if (isset($options['return_url']) && is_string($options['return_url'])) {
            $safeRet = SafeReturnUrlResolver::sanitize($options['return_url']);
            if ($safeRet !== null) {
                $query['return_url'] = $safeRet;
            }
        }

        return $query;
    }

    /**
     * @param array<string, mixed> $twigContext
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function withContextDefaults(
        array $twigContext,
        ModuleMetadata|string $module,
        array $options,
    ): array {
        if (!isset($options['base_path']) && isset($twigContext['base_path']) && is_string($twigContext['base_path'])) {
            $options['base_path'] = $twigContext['base_path'];
        }
        $ctxModule = self::resolveMatchingContextModule($twigContext, $module);
        if ($ctxModule !== null) {
            $options['route_url'] ??= $ctxModule->routeUrl;
            $options['default_create_surface'] ??= $ctxModule->createPresentationMode;
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $twigContext
     */
    private static function resolveMatchingContextModule(
        array $twigContext,
        ModuleMetadata|string $module,
    ): ?ModuleMetadata {
        if ($module instanceof ModuleMetadata) {
            return $module;
        }
        $candidate = $twigContext['module'] ?? null;
        if ($candidate instanceof ModuleMetadata && $candidate->name === $module) {
            return $candidate;
        }

        return null;
    }

    private static function normalizeAction(string $action): string
    {
        $lower = strtolower(trim($action));

        return in_array($lower, self::ALLOWED_ACTIONS, true) ? $lower : 'detail';
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function resolveSurfaceMode(string $normalizedAction, array $options): string
    {
        $explicit = isset($options['surface']) && is_string($options['surface'])
            ? strtolower(trim($options['surface']))
            : '';
        if ($explicit === 'peek') {
            $explicit = 'drawer';
        }
        if (in_array($explicit, self::ALLOWED_SURFACES, true)) {
            return $explicit;
        }

        $modDefault = isset($options['default_create_surface']) && is_string($options['default_create_surface'])
            ? strtolower(trim($options['default_create_surface']))
            : '';

        return match (true) {
            $normalizedAction === 'peek' => 'drawer',
            $normalizedAction === 'create' && in_array($modDefault, ['drawer', 'modal'], true) => $modDefault,
            default => 'workspace',
        };
    }
}
