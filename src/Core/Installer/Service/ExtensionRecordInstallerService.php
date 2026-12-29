<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Module\Application\Service\ExtensionPackageManagerService;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Step 2 installer service that populates CRUD records in `view_templates` (#1080)
 * and `system_languages` (#17) from declarative packages in `resources/packages/`.
 */
final readonly class ExtensionRecordInstallerService
{
    public function __construct(
        private string $rootDir,
    ) {
    }

    /**
     * Installs concrete template and language packages as CRUD records after Step 1 schema setup.
     *
     * @param array<string, mixed> $options
     * @return array{templates_installed: int, view_templates_imported: int, languages_installed: int}
     */
    public function installForTier(
        PDO $pdo,
        string $profile,
        string $prefix,
        array $options = [],
        int $userId = 1,
    ): array {
        $empty = ['templates_installed' => 0, 'view_templates_imported' => 0, 'languages_installed' => 0];
        $packagesRoot = rtrim($this->rootDir, '/\\') . '/resources/packages';
        if (!is_dir($packagesRoot)) {
            return $empty;
        }

        $targetPrefix = $this->resolveTargetPrefix($pdo, $prefix);
        if ($targetPrefix === null) {
            return $empty;
        }

        $templateFilter = $this->parseFilterOption($options['templates'] ?? null);
        $languageFilter = $this->parseFilterOption($options['languages'] ?? null);

        $manager = new ExtensionPackageManagerService($pdo, null, $targetPrefix);
        $summary = $manager->installBaselinePackages(
            $packagesRoot, $templateFilter, $languageFilter, $userId, $profile
        );
        $this->stampExtensionPackageOrigins($pdo, $targetPrefix);

        if (empty($options['_defer_physical_sync']) && $targetPrefix === AppTier::controlPlane()->prefix()) {
            TierPhysicalTableSynchronizer::syncExtensionPackageTables($pdo);
        }

        if (empty($options['quiet']) && ($summary['templates_installed'] > 0 || $summary['languages_installed'] > 0)) {
            printf(
                "  -> Step 2 Extension Records (%s): %d template pack(s) (%d views), %d language(s) installed.\n",
                $targetPrefix,
                $summary['templates_installed'],
                $summary['view_templates_imported'],
                $summary['languages_installed']
            );
        }

        return $summary;
    }

    private function stampExtensionPackageOrigins(PDO $pdo, string $prefix): void
    {
        foreach (['core_language_records', 'core_view_template_records'] as $suffix) {
            $table = $prefix . $suffix;
            if (!$this->tableExists($pdo, $table) || !SqlTableSchemaHelper::hasColumn($pdo, $table, 'origin')) {
                continue;
            }
            $qTable = SqlIdentifierValidator::quote($table);
            try {
                $pdo->exec("UPDATE {$qTable} SET `origin` = 'extension' WHERE `origin` IS NULL OR `origin` = ''");
            } catch (PDOException $e) {
                error_log('[ExtensionRecordInstallerService] Origin stamp skipped: ' . $e->getMessage());
            }
        }
    }

    private function resolveTargetPrefix(PDO $pdo, string $prefix): ?string
    {
        return $this->hasExtensionTables($pdo, $prefix) ? $prefix : null;
    }

    private function hasExtensionTables(PDO $pdo, string $prefix): bool
    {
        return $this->tableExists($pdo, $prefix . 'core_language_records')
            || $this->tableExists($pdo, $prefix . 'core_view_template_records');
    }

    private function tableExists(PDO $pdo, string $tableName): bool
    {
        return SqlIdentifierValidator::isValid($tableName) && SqlTableSchemaHelper::tableExists($pdo, $tableName);
    }

    /**
     * @return list<string>
     */
    private function parseFilterOption(mixed $raw): array
    {
        if (is_string($raw)) {
            $items = explode(',', $raw);
        } elseif (is_array($raw)) {
            $items = array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $raw);
        } else {
            return [];
        }

        $normalized = [];
        foreach ($items as $item) {
            $trimmed = strtolower(trim($item));
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        return array_values(array_unique($normalized));
    }
}
