<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use Exception;

/**
 * Resolves geographic address sources (direct and relational) for map widgets.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetMapSourceResolver
{
    public const string FIELD_LAT = 'address_latitude';
    public const string FIELD_LNG = 'address_longitude';
    public const string FIELD_IP = 'ip_address';
    public const string SOURCE_DIRECT = 'direct';
    public const string SOURCE_IP_GEO = 'ip_geo_cache';

    /**
     * WidgetMapSourceResolver constructor.
     */
    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        private ?PermissionGuard            $guard = null,
    ) {
    }

    /**
     * Resolves all available geo coordinate sources for the specified module.
     *
     * @param string            $moduleName Module machine name.
     * @param PermissionContext $context    Security context.
     * @return list<array<string, mixed>> Available geo sources.
     */
    public function resolveGeoSources(string $moduleName, PermissionContext $context): array
    {
        if ($moduleName === '' || !$context->isAuthenticated() || $this->guard === null) {
            return [];
        }

        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
            $module = $this->metadataRepository->findModule($moduleName);
            $this->guard->assertReadAccess($module, $context);

            return $this->guard->canView($context, $module->name, $module->name)
                ? $this->collectSourcesForModule($module, $context)
                : [];
        } catch (Exception $e) {
            error_log('[WidgetMapDataService] Failed to resolve geo sources: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectSourcesForModule(ModuleMetadata $module, PermissionContext $context): array
    {
        $fields = $this->filterReadableFields(
            $module->name,
            $this->metadataRepository->findFields($module->id),
            $context
        );
        $sources = [];

        if ($this->hasDirectGeoFields($fields)) {
            $targetLabel = $module->label !== '' ? $module->label : $module->name;
            $sources[] = [
                'type'          => self::SOURCE_DIRECT,
                'key'           => self::SOURCE_DIRECT,
                'label'         => 'Record address (' . $targetLabel . ')',
                'field_key'     => self::SOURCE_DIRECT,
                'target_module' => $module->name,
            ];
        }

        if ($this->hasIpAddressField($fields)) {
            $targetLabel = $module->label !== '' ? $module->label : $module->name;
            $sources[] = [
                'type'          => self::SOURCE_IP_GEO,
                'key'           => self::SOURCE_IP_GEO,
                'label'         => 'IP Geolocation (' . $targetLabel . ')',
                'field_key'     => self::FIELD_IP,
                'target_module' => $module->name,
            ];
        }

        foreach ($fields as $field) {
            $relSource = $this->tryResolveRelationalGeoSource($field, $context);
            if ($relSource !== null) {
                $sources[] = $relSource;
            }
        }

        return $sources;
    }

    /**
     * Determines whether field collection contains a readable `ip_address` field for GeoIP cache joins.
     *
     * @param array<int, FieldMetadata> $fields
     */
    public function hasIpAddressField(array $fields): bool
    {
        return array_any($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === self::FIELD_IP);
    }

    /**
     * Determines whether field collection contains direct latitude and longitude fields.
     *
     * @param array<int, FieldMetadata> $fields Module field metadata.
     * @return bool True if direct geo fields exist.
     */
    public function hasDirectGeoFields(array $fields): bool
    {
        $hasLat = false;
        $hasLng = false;
        foreach ($fields as $f) {
            if ($f->fieldKey === self::FIELD_LAT) {
                $hasLat = true;
            } elseif ($f->fieldKey === self::FIELD_LNG) {
                $hasLng = true;
            }
        }

        return $hasLat && $hasLng;
    }

    /**
     * Inspects a single field and builds a relational geo source item if the target module has readable coordinates.
     *
     * @param FieldMetadata          $field   Field to inspect.
     * @param PermissionContext|null $context Security context (required for fail-closed CBAC).
     * @return array<string, mixed>|null Relational source descriptor or null.
     */
    public function tryResolveRelationalGeoSource(FieldMetadata $field, ?PermissionContext $context = null): ?array
    {
        $relModuleName = $field->relationModule;
        if (
            $context === null
            || !$context->isAuthenticated()
            || $this->guard === null
            || $relModuleName === null
            || $relModuleName === ''
            || $field->relationTable === null
        ) {
            return null;
        }

        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($relModuleName, $context);
            $relModule = $this->metadataRepository->findModule($relModuleName);
            $allowed = $this->guard->canReadModule($relModule, $context)
                && $this->guard->canView($context, $relModule->name, $relModule->name);
            $relFields = $allowed
                ? $this->filterReadableFields(
                    $relModule->name,
                    $this->metadataRepository->findFields($relModule->id),
                    $context
                )
                : [];

            return $allowed && $this->hasDirectGeoFields($relFields)
                ? $this->buildRelationalGeoSourceDescriptor($field, $relModule)
                : null;
        } catch (Exception $e) {
            error_log('[WidgetMapDataService] Failed to resolve relational geo source: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Builds descriptor structure for relational geo source without exposing physical database table names.
     *
     * @param FieldMetadata  $field     Relational field.
     * @param ModuleMetadata $relModule Related target module metadata.
     * @return array<string, mixed>
     */
    public function buildRelationalGeoSourceDescriptor(FieldMetadata $field, ModuleMetadata $relModule): array
    {
        $fieldLabel = $field->label !== '' ? $field->label : $field->fieldKey;
        $relLabel = $relModule->label !== '' ? $relModule->label : $relModule->name;

        return [
            'type'            => 'relation',
            'key'             => $field->fieldKey,
            'label'           => $fieldLabel . ' -> ' . $relLabel,
            'field_key'       => $field->fieldKey,
            'relation_module' => $relModule->name,
            'relation_key'    => $field->relationKey ?? 'id',
            'target_module'   => $relModule->name,
        ];
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @return array<int, FieldMetadata>
     */
    private function filterReadableFields(string $moduleName, array $fields, PermissionContext $context): array
    {
        if ($this->guard === null) {
            return [];
        }

        return array_values(array_filter(
            $fields,
            fn(FieldMetadata $f): bool => $this->guard->canField($context, $moduleName, $f->fieldKey, 'read')
        ));
    }
}
