<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Unified discovery and lexical classification of extension SQL DDL and DML files across
 * `DeclarativeSchemaSynchronizer` and `ExtensionOverlayProvisioner`.
 *
 * @package App\Core\Updater\Service
 */
final class ExtensionSqlDiscovery
{
    private const array MODULE_DEPTH_GLOBS = ['*', '*/*', '*/*/*'];

    /**
     * Discovers all extension DDL schema files across module, tier, and overlay directories.
     *
     * @param list<string>|null $onlyTierNames Optional tier profile filter for tier-scoped directories.
     * @return list<string>
     */
    public static function discoverExtensionDdlFiles(string $projectRoot, ?array $onlyTierNames = null): array
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $tierTokens = self::resolveSafeTierGlobTokens($onlyTierNames);
        $patterns = [];

        foreach (self::MODULE_DEPTH_GLOBS as $depthGlob) {
            $patterns[] = "{$root}/extensions/*/src/Modules/{$depthGlob}/Infrastructure/Sql/*.sql";
            $patterns[] = "{$root}/extensions/*/overlay/Modules/{$depthGlob}/Infrastructure/Sql/*.sql";
            foreach ($tierTokens as $tier) {
                $patterns[] = "{$root}/extensions/*/tiers/{$tier}/Modules/{$depthGlob}/Infrastructure/Sql/*.sql";
            }
        }
        $patterns[] = "{$root}/extensions/*/src/Plugins/*/*/Infrastructure/Sql/*.sql";
        $patterns[] = "{$root}/extensions/*/overlay/Plugins/*/*/Infrastructure/Sql/*.sql";
        $patterns[] = "{$root}/extensions/*/Plugins/*/*/Infrastructure/Sql/*.sql";
        foreach ($tierTokens as $tier) {
            $patterns[] = "{$root}/extensions/*/tiers/{$tier}/sql/*.sql";
            $patterns[] = "{$root}/extensions/*/overlay/sql/{$tier}/*.sql";
        }

        $discovered = [];
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                if (self::isDdlSqlFile($file)) {
                    $discovered[$file] = true;
                }
            }
        }
        $files = array_keys($discovered);
        sort($files);

        return $files;
    }

    /**
     * Classifies whether a SQL file defines declarative DDL (`01_*.sql`, `*schema*.sql`, or top-level
     * `CREATE TABLE` / `ALTER TABLE` outside SQL comments).
     */
    public static function isDdlSqlFile(string $filePath): bool
    {
        if (is_link($filePath) || !is_file($filePath) || !is_readable($filePath)) {
            return false;
        }
        $lowerBase = strtolower(basename($filePath));
        if (str_starts_with($lowerBase, '01_') || str_contains($lowerBase, 'schema')) {
            return true;
        }
        $contents = AtomicFileWriter::invokeFilesystem(static fn(): string|false => file_get_contents($filePath));

        return is_string($contents) && self::containsTopLevelDdlStatements($contents);
    }

    /**
     * Classifies whether a tier/overlay SQL file contains executable top-level DML statements for `SqlDatasetImporter`,
     * excluding pure `CREATE TABLE` DDL files that merely contain `ON DELETE CASCADE` / `ON UPDATE CURRENT_TIMESTAMP`.
     */
    public static function isDmlDatasetSqlFile(string $filePath): bool
    {
        if (is_link($filePath) || !is_file($filePath) || !is_readable($filePath)) {
            return false;
        }
        $lowerBase = strtolower(basename($filePath));
        if (str_starts_with($lowerBase, '01_') || str_contains($lowerBase, 'schema')) {
            return false;
        }
        $contents = AtomicFileWriter::invokeFilesystem(static fn(): string|false => file_get_contents($filePath));

        return is_string($contents)
            && !self::containsTopLevelDdlStatements($contents)
            && self::containsTopLevelDmlStatements($contents);
    }

    /**
     * Checks whether `$sql` contains top-level `CREATE TABLE` or `ALTER TABLE` statements outside comments and strings.
     */
    public static function containsTopLevelDdlStatements(string $sql): bool
    {
        foreach (self::extractTopLevelStatements($sql) as $stmt) {
            if (preg_match('/\A(?:CREATE(?:\s+TEMPORARY)?|ALTER)\s+TABLE\b/i', $stmt) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks whether `$sql` contains top-level `INSERT`, `REPLACE`, `UPDATE <table> SET`, or `DELETE FROM` DML.
     */
    public static function containsTopLevelDmlStatements(string $sql): bool
    {
        $dmlRegex = '/\A(?:'
            . 'INSERT\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE|OR\s+\w+)\s+)*(?:INTO\s+)?[`"\w.]'
            . '|REPLACE\s+(?:(?:LOW_PRIORITY|DELAYED)\s+)*(?:INTO\s+)?[`"\w.]'
            . '|UPDATE\s+(?:(?:LOW_PRIORITY|IGNORE|OR\s+\w+)\s+)*[`"\w.]+(?:\s+(?:AS\s+)?[`"\w]+)?\s+SET\b'
            . '|DELETE\s+(?:(?:LOW_PRIORITY|QUICK|IGNORE)\s+)*(?:[`"\w.,\s]+?\s+)?FROM\s+[`"\w.]'
            . ')/is';

        foreach (self::extractTopLevelStatements($sql) as $stmt) {
            if (preg_match($dmlRegex, $stmt) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function extractTopLevelStatements(string $sql): array
    {
        if (trim($sql) === '') {
            return [];
        }
        $scanner = new SqlQuoteScanner();
        $withoutComments = $scanner->stripComments(self::stripHashLineComments($sql));
        $out = [];
        foreach ($scanner->splitTopLevel($withoutComments, ';') as $stmt) {
            $trimmed = ltrim($stmt);
            if ($trimmed !== '') {
                $out[] = $trimmed;
            }
        }

        return $out;
    }

    private static function stripHashLineComments(string $sql): string
    {
        return (string) preg_replace('/^[ \t]*#[^\r\n]*/m', '', $sql);
    }

    /**
     * @param list<string>|null $onlyTierNames
     * @return list<string>
     */
    private static function resolveSafeTierGlobTokens(?array $onlyTierNames): array
    {
        if ($onlyTierNames === null) {
            return ['*'];
        }
        $tokens = [];
        foreach ($onlyTierNames as $raw) {
            $clean = strtolower(trim($raw));
            if ($clean !== '' && preg_match('/\A[a-z0-9_-]+\z/', $clean) === 1) {
                $tokens[$clean] = true;
            }
        }

        return array_keys($tokens);
    }
}
