<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\RecordWidget\Domain\Model\RecordModuleLayoutConfig;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;
use PDO;

/**
 * Lightweight zero-GridStack section & tab visibility config resolver for single-record detail and edit views.
 *
 * @package App\Core\RecordWidget\Application\Service
 */
final readonly class RecordWidgetModuleConfigService
{
    private const array ALIAS_MAP = [
        'record_fields_summary' => 'widget-fields-summary',
        'record_relations'      => 'widget-relations',
        'record_relation_table' => 'widget-relations',
        'record_timeline'       => 'widget-timeline',
        'record_checklist'      => 'widget-checklist',
    ];

    public const array MODULE_DEFAULTS = [
        'system_languages' => [
            'hidden_widgets'   => [],
            'layout'           => [],
            'hide_tab_headers' => true,
        ],
    ];

    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $this->resolveValidatedPrefix($tablePrefix);
    }

    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    public function resolveModuleConfig(
        string $moduleName,
        ?int $moduleId = null,
        ?int $userId = null,
    ): RecordModuleLayoutConfig {
        unset($moduleId, $userId);
        $canonicalModule = strtolower(trim($moduleName));
        $defaults = self::MODULE_DEFAULTS[$canonicalModule] ?? [
            'hidden_widgets'   => [],
            'layout'           => [],
            'hide_tab_headers' => false,
        ];

        return new RecordModuleLayoutConfig(
            moduleName: $canonicalModule,
            hiddenWidgets: $defaults['hidden_widgets'],
            layout: $defaults['layout'],
            hideTabHeaders: $defaults['hide_tab_headers'],
        );
    }

    public function normalizeWidgetId(string $rawId): string
    {
        $clean = strtolower(trim($rawId));
        if ($clean === '') {
            return '';
        }

        return self::ALIAS_MAP[$clean] ?? $clean;
    }

    private function resolveValidatedPrefix(?string $tablePrefix): string
    {
        if ($tablePrefix !== null) {
            $trimmed = trim($tablePrefix);
            if (!TierRegistry::isValidPrefix($trimmed)) {
                throw new InvalidArgumentException("Invalid tier table prefix '{$tablePrefix}'.");
            }

            return $trimmed;
        }
        $resolved = trim((new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix());

        return TierRegistry::isValidPrefix($resolved) ? $resolved : AppTier::panel()->prefix();
    }
}
