<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Formats SystemRequirementsChecker results into a human-readable CLI diagnostic report.
 *
 * @package App\Core\Installer\Service
 */
final readonly class PreflightReportFormatter
{
    private const string BANNER_RULE = '======================================================================';

    /**
     * Renders pre-flight check results into an ASCII console table.
     *
     * @param array{
     *     passed: bool,
     *     php_version: string,
     *     extensions: list<string>,
     *     writable_dirs: list<string>,
     *     checks: array<string, array{status: bool, current: string, required: string}>
     * } $report
     */
    public function format(array $report): string
    {
        $lines = [
            '',
            self::BANNER_RULE,
            '  Ammonly Pre-Flight System Requirements Check',
            self::BANNER_RULE,
        ];

        foreach ($report['checks'] as $key => $item) {
            $badge = $item['status'] ? '[OK]  ' : '[FAIL]';
            $label = $this->humanizeKey($key);
            $lines[] = sprintf(
                '  %s %-28s %s (required: %s)',
                $badge,
                $label,
                $item['current'],
                $item['required']
            );
        }

        $lines[] = '----------------------------------------------------------------------';
        $lines[] = $report['passed']
            ? '  RESULT: PASSED (Environment is ready for installation)'
            : '  RESULT: FAILED (Resolve failed checks before running bin/install)';
        $lines[] = self::BANNER_RULE;
        $lines[] = '';

        return implode("\n", $lines);
    }

    private function humanizeKey(string $key): string
    {
        return match (true) {
            $key === 'php_version' => 'PHP Runtime Version',
            $key === 'memory_limit' => 'PHP Memory Limit',
            str_starts_with($key, 'ext_') => 'Extension: ' . substr($key, 4),
            str_starts_with($key, 'dir_') => 'Path: ' . substr($key, 4),
            default => $key,
        };
    }
}
