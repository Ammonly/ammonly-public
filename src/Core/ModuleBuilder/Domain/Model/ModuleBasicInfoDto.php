<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Basic module parameters DTO.
 *
 * @package App\Core\ModuleBuilder\Domain\Model
 */
final readonly class ModuleBasicInfoDto
{
    /**
     * @param string       $name                    Technical machine slug (e.g. 'contracts').
     * @param string       $label                   Human readable label (e.g. 'Contracts').
     * @param string       $type                    Module type ('crud', 'dynamic', 'log').
     * @param string       $routeUrl                Frontend URL route (e.g. '/contracts').
     * @param string       $tableName               Physical database table name.
     * @param string       $tableAlias              SQL query table alias.
     * @param string       $iconClass               Bootstrap icon class (e.g. 'bi bi-file-text').
     * @param string       $version                 Semantic version.
     * @param string|null  $description             Optional module description.
     * @param list<string> $supportedViews          Supported view modes
     *                                              ('list', 'grid', 'calendar', 'kanban', 'gantt').
     * @param string       $defaultView             Default view mode.
     * @param string       $defaultCreateMode       Default creation mode ('standard', 'quick').
     * @param string       $createPresentationMode Default creation presentation ('page', 'modal', 'drawer').
     * @param int          $specialAccess           Special access level (1=Available, 0=System).
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $type = 'crud',
        public string $routeUrl = '',
        public string $tableName = '',
        public string $tableAlias = '',
        public string $iconClass = 'bi bi-box-seam',
        public string $version = '0.0.1',
        public ?string $description = null,
        public array $supportedViews = ['list', 'grid'],
        public string $defaultView = 'list',
        public string $defaultCreateMode = 'standard',
        public string $createPresentationMode = 'page',
        public int $specialAccess = 1,
        public string $tier = 'crm'
    ) {
    }

    /**
     * Creates instance from request array with smart defaults.
     *
     * @param array<string, mixed> $data
     * @return self
     */
    public static function fromArray(array $data): self
    {
        $label = trim((string) ($data['label'] ?? ''));
        $name = self::resolveName(trim((string) ($data['name'] ?? '')), $label);
        $route = (string) ($data['route_url'] ?? $data['routeUrl'] ?? '');
        if ($route === '' && $name !== '') {
            $route = '/' . str_replace('_', '-', $name);
        }

        $rawTable = trim((string) ($data['table_name'] ?? $data['tableName'] ?? ''));
        $type = trim((string) ($data['type'] ?? 'crud'));
        $table = self::resolveTableName($rawTable, $name, $type, $data);
        $rawAlias = (string) ($data['table_alias'] ?? $data['tableAlias'] ?? '');
        $alias = self::resolveTableAlias($rawAlias, $name);

        return new self(
            name: $name,
            label: $label,
            type: $type !== '' ? $type : 'crud',
            routeUrl: $route,
            tableName: $table,
            tableAlias: $alias,
            iconClass: (string) ($data['icon_class'] ?? 'bi bi-box-seam'),
            version: (string) ($data['version'] ?? '0.0.1'),
            description: isset($data['description']) ? (string) $data['description'] : null,
            supportedViews: self::resolveViews($data['supported_views'] ?? null),
            defaultView: (string) ($data['default_view'] ?? 'list'),
            defaultCreateMode: (string) ($data['default_create_mode'] ?? 'standard'),
            createPresentationMode: (string) ($data['create_presentation_mode'] ?? 'page'),
            specialAccess: isset($data['special_access']) ? (int) $data['special_access'] : 1,
            tier: (string) ($data['tier'] ?? 'crm')
        );
    }

    public static function sanitizeSlug(string $raw): string
    {
        $slug = strtolower((string) preg_replace('/\W/', '_', $raw));

        return trim((string) preg_replace('/_+/', '_', $slug), '_');
    }

    public static function buildDynamicTableName(string $tierPrefix, string $slug): string
    {
        return $tierPrefix . 'mod_' . self::sanitizeSlug($slug) . '_records';
    }

    public function withIdentity(string $name, string $tableName): self
    {
        return new self(
            name: $name, label: $this->label, type: $this->type, routeUrl: $this->routeUrl,
            tableName: $tableName, tableAlias: $this->tableAlias, iconClass: $this->iconClass,
            version: $this->version, description: $this->description, supportedViews: $this->supportedViews,
            defaultView: $this->defaultView, defaultCreateMode: $this->defaultCreateMode,
            createPresentationMode: $this->createPresentationMode, specialAccess: $this->specialAccess,
            tier: $this->tier
        );
    }

    private static function resolveName(string $name, string $label): string
    {
        if ($name === '' && $label !== '') {
            return self::sanitizeSlug($label);
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function resolveTableName(string $rawTable, string $name, string $type, array $data): string
    {
        $safeSlug = $name !== '' ? self::sanitizeSlug($name) : '';
        if ($safeSlug === '' || ($rawTable !== '' && strtolower($type) !== 'dynamic')) {
            return $rawTable;
        }
        if ($rawTable !== '') {
            return $rawTable;
        }

        return self::buildDynamicTableName(self::resolveTierPrefix($data), $safeSlug);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function resolveTierPrefix(array $data): string
    {
        $explicitPrefix = strtolower(trim((string) ($data['table_prefix'] ?? $data['tablePrefix'] ?? '')));
        if ($explicitPrefix !== '') {
            $candidate = str_ends_with($explicitPrefix, '_mod_')
                ? substr($explicitPrefix, 0, -4)
                : rtrim($explicitPrefix, '_') . '_';
            if (TierRegistry::isValidPrefix($candidate) || $candidate === 'a_') {
                return $candidate;
            }
        }
        $tierName = (string) ($data['tier'] ?? '');
        $tier = AppTier::tryFrom($tierName) ?? AppTier::tryFromProfile($tierName);
        if ($tier === null && defined('AMMONLY_APP_PROFILE')) {
            $tier = AppTier::tryFromProfile((string) AMMONLY_APP_PROFILE);
        }

        return ($tier ?? AppTier::from('panel'))->prefix();
    }

    private static function resolveTableAlias(string $rawAlias, string $name): string
    {
        if ($rawAlias !== '' || $name === '') {
            return $rawAlias;
        }
        $parts = explode('_', $name);
        $alias = '';
        foreach ($parts as $p) {
            $alias .= substr($p, 0, 1);
        }
        return strlen($alias) < 2 ? substr($name, 0, 2) : $alias;
    }

    /**
     * @return list<string>
     */
    private static function resolveViews(mixed $views): array
    {
        $arr = (array) ($views ?? ['list', 'grid']);
        $clean = array_values(array_filter(array_map('strval', $arr)));
        return $clean !== [] ? $clean : ['list', 'grid'];
    }

    /**
     * Serializes to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'label' => $this->label,
            'type' => $this->type,
            'route_url' => $this->routeUrl,
            'table_name' => $this->tableName,
            'table_alias' => $this->tableAlias,
            'icon_class' => $this->iconClass,
            'version' => $this->version,
            'description' => $this->description,
            'supported_views' => $this->supportedViews,
            'default_view' => $this->defaultView,
            'default_create_mode' => $this->defaultCreateMode,
            'create_presentation_mode' => $this->createPresentationMode,
            'special_access' => $this->specialAccess,
            'tier' => $this->tier,
        ];
    }
}
