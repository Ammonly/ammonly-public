<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ServerRequestInterface;

/**
 * Classifies every state-changing REST API v1 and HTMX Engine route for Profile MFA Step-Up (`#136`).
 *
 * @package App\Core\Security\StepUp\Policy
 */
final readonly class StateChangingRouteStepUpClassifier
{
    public const string EXEMPT_PUBLIC_OR_AUTH = 'public_or_auth_bootstrap';
    public const string EXEMPT_SELF_SERVICE = 'self_service_actor_state';
    public const string EXEMPT_READ_ONLY_POST = 'read_only_post_or_preview';
    public const string EXEMPT_SIGNED_SYSTEM_SYNC = 'signed_system_plane_sync';

    /**
     * @return array{
     *     category: 'step_up_target',
     *     target: array{kind: 'crud', module: string, op: string}
     *         |array{kind: 'action', module: ?string, action: string}
     * }|array{category: 'exempt', reason: string}|null
     */
    public static function classify(
        string $path,
        string $method,
        ?ServerRequestInterface $request = null,
    ): ?array {
        $upperMethod = strtoupper(trim($method));
        if (in_array($upperMethod, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return ['category' => 'exempt', 'reason' => self::EXEMPT_READ_ONLY_POST];
        }

        $normalizedPath = self::normalizePath($path);
        $target = self::resolveOperationTarget($normalizedPath, $upperMethod, $request);
        if ($target !== null) {
            return ['category' => 'step_up_target', 'target' => $target];
        }

        $exemption = DedicatedRouteStepUpMap::resolveExemptionReason($normalizedPath);

        return $exemption !== null ? ['category' => 'exempt', 'reason' => $exemption] : null;
    }

    /**
     * @return array{kind: 'crud', module: string, op: string}
     *     |array{kind: 'action', module: ?string, action: string}
     *     |null
     */
    public static function resolveOperationTarget(
        string $path,
        string $method,
        ?ServerRequestInterface $request = null,
    ): ?array {
        $normalizedPath = self::normalizePath($path);
        $upperMethod = strtoupper(trim($method));
        if (in_array($upperMethod, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }

        return self::resolveEngineCatalogSubTarget($normalizedPath, $upperMethod)
            ?? self::resolveCentralEngineTarget($normalizedPath, $upperMethod, $request)
            ?? DedicatedRouteStepUpMap::resolveDedicatedTarget($normalizedPath, $upperMethod);
    }

    public static function normalizePath(string $path): string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || $trimmed === '/') {
            return $trimmed;
        }

        return rtrim($trimmed, '/');
    }

    public static function crudOpForChildResource(string $method, bool $isCreate): string
    {
        if ($method === 'DELETE') {
            return 'delete';
        }

        return $isCreate ? 'create' : 'edit';
    }

    /**
     * @return array{kind: 'crud', module: string, op: string}|null
     */
    private static function resolveEngineCatalogSubTarget(string $path, string $method): ?array
    {
        $picklistPattern = '#^/(?:api/v1|htmx)/engine/system_picklists/\d+/values(?:/(reorder|\d+))?$#i';
        if (preg_match($picklistPattern, $path, $m) === 1) {
            $op = self::crudOpForChildResource($method, ($m[1] ?? '') === '' && $method === 'POST');

            return ['kind' => 'crud', 'module' => 'system_picklists', 'op' => $op];
        }
        $langPattern = '#^/(?:api/v1/engine/system_languages|htmx/engine/system_languages|api/v1/system/languages)'
            . '/\d+/translations(?:/\d+)?$#i';
        if (preg_match($langPattern, $path) === 1) {
            $hasChildId = preg_match('#/translations/\d+$#', $path) === 1;
            $op = self::crudOpForChildResource($method, !$hasChildId && $method === 'POST');

            return ['kind' => 'crud', 'module' => 'system_languages', 'op' => $op];
        }

        return self::resolveTagOrMetadataCatalogTarget($path, $method);
    }

    /**
     * @return array{kind: 'crud', module: string, op: string}|null
     */
    private static function resolveTagOrMetadataCatalogTarget(string $path, string $method): ?array
    {
        $resolved = null;
        if (preg_match('#^/(?:api/v1|htmx)/engine/(?:system_tags|tags)/#i', $path) === 1) {
            $isInline = preg_match('#/module/\d+/inline$#i', $path) === 1 && $method === 'POST';
            $isVal = preg_match('#/\d+/values(?:/\d+(?:/toggle-block)?)?$#i', $path) === 1;
            if ($isInline || $isVal) {
                $isCreate = $isInline || (preg_match('#/\d+/values$#i', $path) === 1 && $method === 'POST');
                $resolved = [
                    'kind'   => 'crud',
                    'module' => 'system_tags',
                    'op'     => self::crudOpForChildResource($method, $isCreate),
                ];
            }
        } elseif (
            str_starts_with($path, '/htmx/engine/system_modules/')
            || preg_match('#^/htmx/engine/system_relations_grid/\d+$#i', $path) === 1
        ) {
            $isCreate = preg_match('#^/htmx/engine/system_modules/\d+/fields$#i', $path) === 1 && $method === 'POST';
            $resolved = [
                'kind'   => 'crud',
                'module' => 'system_modules',
                'op'     => self::crudOpForChildResource($method, $isCreate),
            ];
        } elseif ($path === '/api/v1/engine/checklist/quick-create' || $path === '/api/v1/engine/checklist/reorder') {
            $resolved = [
                'kind'   => 'crud',
                'module' => 'checklists',
                'op'     => str_ends_with($path, '/quick-create') ? 'create' : 'edit',
            ];
        }

        return $resolved;
    }

    /**
     * @return array{kind: 'crud', module: string, op: string}
     *     |array{kind: 'action', module: ?string, action: string}
     *     |null
     */
    private static function resolveCentralEngineTarget(
        string $path,
        string $method,
        ?ServerRequestInterface $request,
    ): ?array {
        if (
            preg_match('#^/(?:api/v1|htmx)/engine/([a-z0-9_]+)/(\d+)/actions/([a-z0-9_-]+)$#i', $path, $m) === 1
            || preg_match('#^/(?:api/v1|htmx)/engine/([a-z0-9_]+)/bulk-actions/([a-z0-9_-]+)$#i', $path, $m) === 1
        ) {
            return ['kind' => 'action', 'module' => strtolower($m[1]), 'action' => strtolower($m[count($m) - 1])];
        }
        if (DedicatedRouteStepUpMap::isEngineSelfServiceOrPreviewPath($path)) {
            return null;
        }

        return preg_match('#^/api/v1/records/([a-z0-9_]+)(?:/(\d+))?$#i', $path, $rm) === 1
            ? [
                'kind'   => 'crud',
                'module' => strtolower($rm[1]),
                'op'     => self::crudOpForChildResource($method, ($rm[2] ?? '') === ''),
            ]
            : self::resolveEngineModuleOrRecordOp($path, $method, $request);
    }

    /**
     * @return array{kind: 'crud', module: string, op: string}|null
     */
    private static function resolveEngineModuleOrRecordOp(
        string $path,
        string $method,
        ?ServerRequestInterface $request,
    ): ?array {
        if (preg_match('#^/(?:api/v1/|htmx/)?engine/([a-z0-9_]+)(?:/(.+))?$#i', $path, $m) !== 1) {
            return null;
        }
        $module = strtolower($m[1]);
        $rest = strtolower($m[2] ?? '');

        return match (true) {
            $rest === '' && $method === 'POST'
                => ['kind' => 'crud', 'module' => $module, 'op' => 'create'],
            ($rest === 'bulk-action' || $rest === 'bulk') && $method === 'POST'
                => ['kind' => 'crud', 'module' => $module, 'op' => self::extractBulkCrudOp($request)],
            ($rest === 'import/execute' || $rest === 'import-start') && $method === 'POST'
                => ['kind' => 'crud', 'module' => $module, 'op' => 'create'],
            $rest === 'merge' && $method === 'POST'
                => ['kind' => 'crud', 'module' => $module, 'op' => 'delete'],
            default => self::resolveEngineRecordTailOp($module, $rest, $method, $request),
        };
    }

    /**
     * @return array{kind: 'crud', module: string, op: string}|null
     */
    private static function resolveEngineRecordTailOp(
        string $module,
        string $rest,
        string $method,
        ?ServerRequestInterface $request,
    ): ?array {
        if (preg_match('#^(\d+)(?:/(.+))?$#', $rest, $rm) !== 1) {
            return null;
        }
        $tail = $rm[2] ?? '';
        $sm = [];

        return match (true) {
            $tail === ''
                => ['kind' => 'crud', 'module' => $module, 'op' => $method === 'DELETE' ? 'delete' : 'edit'],
            $tail === 'merge'
                => ['kind' => 'crud', 'module' => $module, 'op' => 'delete'],
            $tail === 'status' || $tail === 'state' || preg_match('#^status/(\d+)$#', $tail, $sm) === 1
                => [
                    'kind'   => 'crud',
                    'module' => $module,
                    'op'     => (isset($sm[1]) ? (int) $sm[1] : self::extractBodyStatus($request)) === 3
                        ? 'delete'
                        : 'edit',
                ],
            default => DedicatedRouteStepUpMap::resolveEngineRecordSubTail($module, $tail),
        };
    }

    private static function extractBulkCrudOp(?ServerRequestInterface $request): string
    {
        $body = $request?->getParsedBody();
        $act = is_array($body) ? strtolower(trim((string) ($body['action'] ?? ''))) : '';

        return in_array($act, ['delete', 'bulk_delete'], true) ? 'delete' : 'edit';
    }

    private static function extractBodyStatus(?ServerRequestInterface $request): ?int
    {
        $body = $request?->getParsedBody();
        $raw = is_array($body) ? ($body['status'] ?? ($body['special_access'] ?? null)) : null;

        return is_numeric($raw) ? (int) $raw : null;
    }
}
