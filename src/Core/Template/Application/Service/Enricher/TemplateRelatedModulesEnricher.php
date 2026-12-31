<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Enricher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Application\Service\Relation360RecordQueryHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Resolves a privacy-safe, count-free list of non-empty 3rd-column related modules (`1:M`, `M:M`,
 * polymorphic, activity, and parent entity links) for single-record PDF/Document templates.
 *
 * Enforces `PermissionGuard` (`canView`, `canRecord` BOLA, `special_access = 1`, `company_isolation`)
 * and deliberately omits record counts and child record details.
 */
final readonly class TemplateRelatedModulesEnricher
{
    private const int PROBE_ROW_LIMIT = 10;

    private string $tablePrefix;
    private Relation360RecordQueryHelper $queryHelper;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?Relation360RecordQueryHelper $queryHelper = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved);
        $this->queryHelper = $queryHelper ?? new Relation360RecordQueryHelper();
    }

    /**
     * @param array<string, mixed> $recordData
     * @return array<string, mixed>
     */
    public function enrich(
        string $moduleName,
        ?int $recordId,
        array $recordData,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
        string $locale = 'pl',
    ): array {
        if (
            $this->pdo === null
            || $recordId === null
            || $recordId <= 0
            || $recordData === []
            || $context === null
            || $guard === null
            || !$context->isAuthenticated()
        ) {
            $recordData['related_modules'] = [];
            $recordData['related_modules_summary'] = '';

            return $recordData;
        }

        $catalog = $this->loadModuleTranslations($locale);
        $seen = [];
        $modules = [];

        $parentLinks = $this->queryHelper->resolveParentEntityLinks(
            $this->pdo,
            $this->tablePrefix,
            $recordData + ['id' => $recordId],
            $context,
            $guard,
            $moduleName
        );
        foreach ($parentLinks as $link) {
            $mod = strtolower(trim((string) ($link['module'] ?? '')));
            if ($mod !== '' && !isset($seen[$mod])) {
                $seen[$mod] = true;
                $rawLabel = trim((string) ($link['label'] ?? ucfirst($mod)));
                $modules[] = [
                    'module' => $mod,
                    'label'  => $this->translateModuleLabel($mod, $rawLabel, $catalog),
                ];
            }
        }

        $relations = $this->queryHelper->fetchAuthorizedRelationsWithLimit(
            $this->pdo,
            $this->tablePrefix,
            ['module_name' => $moduleName, 'record_id' => $recordId, 'limit' => self::PROBE_ROW_LIMIT],
            $context,
            $guard
        );
        foreach ($relations as $rel) {
            $mod = strtolower(trim((string) ($rel['target_module'] ?? '')));
            $count = (int) ($rel['total_count'] ?? 0);
            if ($mod === '' || $count < 1 || isset($seen[$mod])) {
                continue;
            }
            $seen[$mod] = true;
            $rawLabel = trim((string) ($rel['label'] ?? ucfirst($mod)));
            $modules[] = [
                'module' => $mod,
                'label'  => $this->translateModuleLabel($mod, $rawLabel, $catalog),
            ];
        }

        $recordData['related_modules'] = $modules;
        $recordData['related_modules_summary'] = implode(', ', array_column($modules, 'label'));

        return $recordData;
    }

    /**
     * @param array<string, string> $catalog
     */
    private function translateModuleLabel(string $moduleName, string $fallbackLabel, array $catalog): string
    {
        $byName = $catalog[$moduleName] ?? '';
        if ($byName !== '') {
            return $byName;
        }
        $byLabel = $catalog[$fallbackLabel] ?? '';
        if ($byLabel !== '') {
            return $byLabel;
        }

        return $fallbackLabel !== '' ? $fallbackLabel : $moduleName;
    }

    /**
     * @return array<string, string>
     */
    private function loadModuleTranslations(string $locale): array
    {
        $clean = strtolower(substr(trim($locale), 0, 2));
        $lang = in_array($clean, ['pl', 'en'], true) ? $clean : 'en';
        $dir = dirname(__DIR__, 6) . '/resources/translations/' . $lang;
        $files = glob($dir . '/module*.php') ?: [];
        natsort($files);

        $merged = [];
        foreach ($files as $file) {
            $merged = array_replace($merged, $this->readTranslationFile($file));
        }

        return $merged;
    }

    /**
     * @return array<string, string>
     */
    private function readTranslationFile(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $part = (static fn(string $p): mixed => include $p)($file);
        if (!is_array($part)) {
            return [];
        }
        $clean = [];
        foreach ($part as $k => $v) {
            if (is_string($k) && is_string($v) && $v !== '') {
                $clean[$k] = $v;
            }
        }

        return $clean;
    }
}
