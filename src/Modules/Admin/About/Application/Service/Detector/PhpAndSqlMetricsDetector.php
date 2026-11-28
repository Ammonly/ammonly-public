<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\About\Application\Service\Detector;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\About\Domain\Model\RequirementCheckResult;
use App\Modules\About\Domain\Model\SystemRequirement;
use App\Shared\Infrastructure\Format\ByteUnitConverter;
use Exception;
use PDO;

/**
 * Metric detector inspecting PHP runtime version, ini directives, loaded extensions, and SQL server metrics.
 *
 * @package App\Modules\About\Application\Service\Detector
 */
final readonly class PhpAndSqlMetricsDetector
{
    private const int DEFAULT_REC_MEMORY_BYTES = 268435456;
    private const int DEFAULT_MIN_MEMORY_BYTES = 134217728;
    private const int DEFAULT_REC_EXEC_SECONDS = 60;
    private const int DEFAULT_MIN_EXEC_SECONDS = 30;
    private const int DEFAULT_REC_UPLOAD_BYTES = 33554432;
    private const int DEFAULT_MIN_UPLOAD_BYTES = 10485760;

    /**
     * @param PDO                        $pdo          Active PDO database handle.
     * @param array<string, string>|null $iniOverrides Optional ini_get overrides for deterministic testing.
     * @param string|null                $phpVersion   Optional PHP version override for deterministic testing.
     */
    public function __construct(
        private PDO $pdo,
        private ?array $iniOverrides = null,
        private ?string $phpVersion = null,
    ) {
    }

    /**
     * Evaluates PHP runtime requirements against thresholds from `$req` when present.
     */
    public function checkPhp(SystemRequirement $req): RequirementCheckResult
    {
        if (str_starts_with($req->requirementKey, 'php_ext_')) {
            return $this->checkPhpExtension($req);
        }

        return match ($req->requirementKey) {
            'php_version'             => $this->evaluatePhpVersion($req),
            'php_memory_limit'        => $this->evaluateMemoryLimit($req),
            'php_max_execution_time'  => $this->evaluateMaxExecutionTime($req),
            'php_upload_max_filesize' => $this->evaluateUploadMaxFilesize($req),
            default                   => new RequirementCheckResult(
                $req,
                'Verified (' . PHP_SAPI . ')',
                'pass',
                'PHP runtime check verified.'
            ),
        };
    }

    /**
     * Checks whether a required PHP extension is loaded.
     */
    public function checkPhpExtension(SystemRequirement $req): RequirementCheckResult
    {
        $extName = substr($req->requirementKey, 8);
        if (extension_loaded($extName)) {
            return new RequirementCheckResult($req, 'Loaded', 'pass', 'Extension active and verified.');
        }

        return new RequirementCheckResult(
            $req,
            'Missing',
            $this->failureStatus($req),
            'Required extension is not loaded in PHP runtime.'
        );
    }

    /**
     * Evaluates SQL server requirements against thresholds from `$req` when provided.
     */
    public function checkSql(SystemRequirement $req): RequirementCheckResult
    {
        return match ($req->requirementKey) {
            'sql_version'         => $this->querySqlMetric($req, 'SELECT VERSION()', 'MySQL / MariaDB Version'),
            'sql_charset'         => $this->querySqlMetric(
                $req,
                'SELECT @@character_set_server',
                'Database Server Charset'
            ),
            'sql_storage_engine'  => $this->querySqlMetric($req, 'SELECT @@default_storage_engine', 'Storage Engine'),
            'sql_max_connections' => $this->querySqlMetric($req, 'SELECT @@max_connections', 'Max SQL Connections'),
            default               => $this->querySqlMetric($req, 'SELECT 1', 'SQL Connectivity'),
        };
    }

    private function evaluatePhpVersion(SystemRequirement $req): RequirementCheckResult
    {
        $actual = $this->phpVersion ?? PHP_VERSION;
        $minVer = $this->extractVersion($req->minimumValue) ?? '8.4.0';
        $recVer = $this->extractVersion($req->recommendedValue) ?? $minVer;

        $status = match (true) {
            version_compare($actual, $minVer, '<') => $this->failureStatus($req),
            version_compare($actual, $recVer, '<') => 'warning',
            default                                => 'pass',
        };

        return new RequirementCheckResult($req, $actual, $status, 'PHP runtime engine version.');
    }

    private function evaluateMemoryLimit(SystemRequirement $req): RequirementCheckResult
    {
        $raw = $this->readIni('memory_limit');
        $recBytes = $this->parseBytesThreshold($req->recommendedValue, self::DEFAULT_REC_MEMORY_BYTES);
        $minBytes = $this->parseBytesThreshold($req->minimumValue, self::DEFAULT_MIN_MEMORY_BYTES);
        $actualBytes = $this->parseBytes($raw);

        $status = match (true) {
            $raw === '-1' || $actualBytes >= $recBytes => 'pass',
            $actualBytes >= $minBytes                  => 'warning',
            default                                    => $this->failureStatus($req),
        };

        return new RequirementCheckResult($req, $raw, $status, 'Allocated memory limit.');
    }

    private function evaluateMaxExecutionTime(SystemRequirement $req): RequirementCheckResult
    {
        $actual = (int) $this->readIni('max_execution_time');
        $recSec = $this->extractInt($req->recommendedValue) ?? self::DEFAULT_REC_EXEC_SECONDS;
        $minSec = $this->extractInt($req->minimumValue) ?? self::DEFAULT_MIN_EXEC_SECONDS;

        $status = match (true) {
            $actual === 0 || $actual >= $recSec => 'pass',
            $actual >= $minSec                  => 'warning',
            default                             => $this->failureStatus($req),
        };

        return new RequirementCheckResult($req, $actual . 's', $status, 'Max execution time threshold.');
    }

    private function evaluateUploadMaxFilesize(SystemRequirement $req): RequirementCheckResult
    {
        $raw = $this->readIni('upload_max_filesize');
        $recBytes = $this->parseBytesThreshold($req->recommendedValue, self::DEFAULT_REC_UPLOAD_BYTES);
        $minBytes = $this->parseBytesThreshold($req->minimumValue, self::DEFAULT_MIN_UPLOAD_BYTES);
        $actualBytes = $this->parseBytes($raw);

        $status = match (true) {
            $actualBytes >= $recBytes => 'pass',
            $actualBytes >= $minBytes => 'warning',
            default                   => $this->failureStatus($req),
        };

        return new RequirementCheckResult($req, $raw, $status, 'Maximum upload file size.');
    }

    private function querySqlMetric(SystemRequirement $req, string $sql, string $label): RequirementCheckResult
    {
        try {
            $stmt = $this->pdo->query($sql);
            $raw = $stmt !== false ? $stmt->fetchColumn() : false;
            if ($raw === false || $raw === null || trim((string) $raw) === '') {
                return new RequirementCheckResult($req, 'Unavailable', 'warning', "{$label} returned empty value.");
            }
            $val = trim((string) $raw);

            return new RequirementCheckResult($req, $val, $this->evaluateSqlStatus($req, $val), "{$label} verified.");
        } catch (Exception $e) {
            error_log('[PhpAndSqlMetricsDetector] SQL query failed: ' . $e->getMessage());

            return new RequirementCheckResult(
                $req,
                'Unavailable',
                $this->failureStatus($req),
                "{$label} query failed."
            );
        }
    }

    private function evaluateSqlStatus(SystemRequirement $req, string $actual): string
    {
        return match ($req->requirementKey) {
            'sql_charset'        => $this->evaluateTokenMatch($req, $actual, ['utf8mb4', 'utf8', 'latin1']),
            'sql_storage_engine' => $this->evaluateTokenMatch($req, $actual, ['innodb', 'myisam', 'aria', 'memory']),
            'sql_max_connections' => $this->evaluateSqlConnections($req, $actual),
            'sql_version'        => $this->evaluateSqlVersion($req, $actual),
            default              => 'pass',
        };
    }

    /** @param list<string> $knownTokens */
    private function evaluateTokenMatch(SystemRequirement $req, string $actual, array $knownTokens): string
    {
        $minNorm = strtolower(trim($req->minimumValue));
        if (!in_array($minNorm, $knownTokens, true)) {
            return 'pass';
        }

        return stripos($actual, $minNorm) !== false ? 'pass' : $this->failureStatus($req);
    }

    private function evaluateSqlConnections(SystemRequirement $req, string $actual): string
    {
        if (!ctype_digit($actual)) {
            return 'pass';
        }
        $rec = $this->extractInt($req->recommendedValue);
        $min = $this->extractInt($req->minimumValue);
        if ($rec === null && $min === null) {
            return 'pass';
        }
        $num = (int) $actual;
        $minVal = $min ?? ($rec ?? 0);
        $recVal = $rec ?? $minVal;

        return match (true) {
            $num >= $recVal => 'pass',
            $num >= $minVal => 'warning',
            default         => $this->failureStatus($req),
        };
    }

    private function evaluateSqlVersion(SystemRequirement $req, string $actual): string
    {
        $actualVer = $this->extractVersion($actual);
        $isMaria = stripos($actual, 'mariadb') !== false;
        $enginePattern = $isMaria ? '/mariadb\D*(\d+\.\d+(?:\.\d+)?)/i' : '/mysql\D*(\d+\.\d+(?:\.\d+)?)/i';
        $minTarget = preg_match($enginePattern, $req->minimumValue, $m) === 1
            ? $m[1]
            : $this->extractVersion($req->minimumValue);
        if ($actualVer === null || $minTarget === null) {
            return 'pass';
        }

        return version_compare($actualVer, $minTarget, '>=') ? 'pass' : $this->failureStatus($req);
    }

    private function readIni(string $key): string
    {
        if ($this->iniOverrides !== null && array_key_exists($key, $this->iniOverrides)) {
            return $this->iniOverrides[$key];
        }

        return (string) ini_get($key);
    }

    private function parseBytesThreshold(string $raw, int $default): int
    {
        $cleaned = trim((string) preg_replace('/^[<>=\s]+/', '', $raw));
        if ($cleaned === '' || preg_match('/^\d/', $cleaned) !== 1) {
            return $default;
        }
        $parsed = $this->parseBytes($cleaned);

        return $parsed > 0 ? $parsed : $default;
    }

    private function parseBytes(string $val): int
    {
        return ByteUnitConverter::parseBytes($val);
    }

    private function extractVersion(string $raw): ?string
    {
        return preg_match('/(\d+\.\d+(?:\.\d+)?)/', $raw, $m) === 1 ? $m[1] : null;
    }

    private function extractInt(string $raw): ?int
    {
        return preg_match('/(\d+)/', $raw, $m) === 1 ? (int) $m[1] : null;
    }

    private function failureStatus(SystemRequirement $req): string
    {
        return $req->severity === 'critical' ? 'fail' : 'warning';
    }
}
