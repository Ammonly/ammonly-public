<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\ApiFieldProjectionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use Exception;

/**
 * Enforces profile-driven field-level read permissions on audit timeline queries (both at SQL level and in memory).
 *
 * Every visible field on the timeline derives strictly from the actor's Profile and Access (`PermissionGuard::canField`
 * and `canView`). Hidden fields are excluded directly from SQL `WHERE field_key IN (...)` so unauthorized field values
 * and hidden-edit counts never leave MariaDB.
 */
final readonly class TimelineEventFieldFilter
{
    public const string AUDIT_MODULE = 'logs_audit_update';
    private const array FIELD_MAP_KEYS = ['payload', 'snapshot'];
    private const array MODULE_SYNTHETIC_AUDIT_FIELDS = [
        'system_picklists' => ['picklist_value_lock_policy'],
    ];

    public function __construct(private PermissionGuard $guard)
    {
    }

    /**
     * Resolves the exact allowlist of readable field keys for `$moduleName` from the actor's profile and metadata.
     *
     * @return list<string>
     */
    public function resolveReadableFieldKeys(
        MetadataRepositoryInterface $metadataRepository,
        string $moduleName,
        PermissionContext $context,
        ?string $level = null,
    ): array {
        $lookupName = SystemLevelResolver::resolveModuleLookupName($moduleName, $level, $metadataRepository);
        try {
            $module = $metadataRepository->findModule($lookupName);
        } catch (Exception) {
            try {
                $module = $metadataRepository->findModule($moduleName);
            } catch (Exception $e) {
                error_log('[TimelineEventFieldFilter] Unknown module: ' . $e->getMessage());
                return [];
            }
        }
        $keys = [];
        foreach ($metadataRepository->findFields($module->id) as $field) {
            if (
                $field instanceof FieldMetadata
                && $this->guard->canField($context, $moduleName, $field->fieldKey, 'read')
            ) {
                $keys[] = $field->fieldKey;
            }
        }
        $synthetic = self::MODULE_SYNTHETIC_AUDIT_FIELDS[$module->name]
            ?? self::MODULE_SYNTHETIC_AUDIT_FIELDS[$moduleName]
            ?? [];
        foreach ($synthetic as $syntheticKey) {
            if ($this->guard->canField($context, $moduleName, $syntheticKey, 'read')) {
                $keys[] = $syntheticKey;
            }
        }

        return ApiFieldProjectionGuard::sanitizeReadableFieldList($keys);
    }

    /**
     * Determines strictly from the actor's Profile/Access whether audit `ip_address` (`actor_ip`) is readable.
     */
    public function canReadAuditIp(string $moduleName, PermissionContext $context): bool
    {
        if ($this->guard->canField($context, $moduleName, 'ip_address', 'read')) {
            return true;
        }

        return $this->guard->canView($context, 'module', self::AUDIT_MODULE)
            && $this->guard->canField($context, self::AUDIT_MODULE, 'ip_address', 'read');
    }

    /**
     * Fetches a paginated timeline pushing the profile's readable-field allowlist directly into the SQL reader.
     *
     * @param array{module: string, audit_module: string, record_id: int, page: int, limit: int, level?: ?string} $query
     * @return array{events: list<array<string, mixed>>, total_count: int}
     */
    public function fetchAuthorizedPage(
        AuditRepositoryInterface $auditRepo,
        MetadataRepositoryInterface $metadataRepo,
        array $query,
        PermissionContext $context,
    ): array {
        [$moduleName, $auditModule] = [$query['module'], $query['audit_module']];
        [$recordId, $page, $limit] = [$query['record_id'], $query['page'], $query['limit']];
        $readableKeys = $this->resolveReadableFieldKeys($metadataRepo, $moduleName, $context, $query['level'] ?? null);
        $includeIp = $this->canReadAuditIp($moduleName, $context);
        if (method_exists($auditRepo, 'getTimelinePage')) {
            /** @var array{events: list<array<string, mixed>>, total_count: int} $res */
            $res = $auditRepo->getTimelinePage($auditModule, $recordId, $page, $limit, $readableKeys, $includeIp);
            $res['events'] = $this->filter($moduleName, $res['events'], $context);

            return $res;
        }

        $filtered = $this->filter($moduleName, $auditRepo->getTimeline($auditModule, $recordId), $context);

        return [
            'events'      => array_slice($filtered, max(0, ($page - 1) * $limit), $limit),
            'total_count' => count($filtered),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    public function filter(string $moduleName, array $events, PermissionContext $context): array
    {
        $mayViewAuditIp = $this->canReadAuditIp($moduleName, $context);
        $visible = [];
        foreach ($events as $event) {
            if (!$mayViewAuditIp) {
                unset($event['actor_ip']);
            }
            foreach (self::FIELD_MAP_KEYS as $mapKey) {
                if (is_array($event[$mapKey] ?? null)) {
                    $event[$mapKey] = $this->filterReadableKeys($moduleName, $event[$mapKey], $context);
                }
            }
            $changes = is_array($event['changes'] ?? null) ? $event['changes'] : [];
            $event['changes'] = array_values(array_filter(
                $changes,
                fn(mixed $change): bool => is_array($change)
                    && !in_array(
                        strtolower((string) ($change['field_key'] ?? '')),
                        ApiFieldProjectionGuard::PERMANENT_SECRET_DENYLIST,
                        true
                    )
                    && $this->guard->canField($context, $moduleName, (string) ($change['field_key'] ?? ''), 'read')
            ));
            if ($changes === [] || $event['changes'] !== []) {
                $visible[] = $event;
            }
        }

        return $visible;
    }

    /**
     * @param array<string, string> $fieldLabels Labels keyed by field key.
     * @return array<string, string>
     */
    public function filterFieldLabels(string $moduleName, array $fieldLabels, PermissionContext $context): array
    {
        return $this->filterReadableKeys($moduleName, $fieldLabels, $context);
    }

    /**
     * @template T
     * @param array<array-key, T> $map
     * @return array<array-key, T>
     */
    private function filterReadableKeys(string $moduleName, array $map, PermissionContext $context): array
    {
        return array_filter(
            $map,
            fn(int|string $key): bool => !in_array(
                strtolower((string) $key),
                ApiFieldProjectionGuard::PERMANENT_SECRET_DENYLIST,
                true
            ) && $this->guard->canField($context, $moduleName, (string) $key, 'read'),
            ARRAY_FILTER_USE_KEY
        );
    }
}
