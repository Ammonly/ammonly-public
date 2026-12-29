<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Shared\Utils\JsonArrayHelper;
use PDO;
use PDOException;

/**
 * Reads runtime status and node parameter overrides (`template_code`, `delay_hours`, `delay_days`)
 * for Tier 4 Shop workflows (`401..403`) in `s_mod_workflows_records`, degrading cleanly when unseeded.
 */
final class SqlCmsWorkflowConfigReader
{
    /**
     * @return array{enabled: bool, template_code: string, delay_hours: ?int, delay_days: ?int}
     */
    public static function resolve(
        ?PDO $pdo,
        int $workflowId,
        string $defaultTemplateCode
    ): array {
        $defaults = [
            'enabled'       => true,
            'template_code' => $defaultTemplateCode,
            'delay_hours'   => null,
            'delay_days'    => null,
        ];
        $row = self::fetchWorkflowRow($pdo, $workflowId);
        if ($row === null) {
            return $defaults;
        }
        $active = strtolower(trim((string) ($row['status'] ?? ''))) === 'active'
            && ((int) ($row['special_access'] ?? 1)) === 1;

        return $active
            ? array_replace($defaults, self::extractWorkflowParameters($row, $defaultTemplateCode))
            : array_replace($defaults, ['enabled' => false]);
    }

    /** @return array<string, mixed>|null */
    private static function fetchWorkflowRow(?PDO $pdo, int $workflowId): ?array
    {
        $shopPrefix = CmsTierContext::prefix();
        $cols = ($workflowId > 0 && $pdo !== null && SqlModuleCatalogReader::isRealDriver($pdo))
            ? SqlTableSchemaHelper::getTableColumns($pdo, CmsTierContext::tier()->moduleTable('workflows'))
            : [];
        if ($pdo === null || !isset($cols['id'], $cols['status'])) {
            return null;
        }

        $found = null;
        try {
            $sel = ['`status`'];
            foreach (['special_access', 'compiled_flow', 'graph_data'] as $opt) {
                if (isset($cols[$opt])) {
                    $sel[] = "`{$opt}`";
                }
            }
            $stmt = $pdo->prepare(
                'SELECT ' . implode(', ', $sel) . " FROM `{$shopPrefix}mod_workflows_records` WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $workflowId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $found = is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlCmsWorkflowConfigReader] query failed: ' . $e->getMessage());
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{template_code: string, delay_hours: ?int, delay_days: ?int}
     */
    private static function extractWorkflowParameters(array $row, string $defaultTemplateCode): array
    {
        $result = [
            'template_code' => $defaultTemplateCode,
            'delay_hours'   => null,
            'delay_days'    => null,
        ];
        foreach (self::resolveWorkflowNodes($row) as $node) {
            $params = self::extractNodeParams($node);
            $tpl = trim((string) ($params['template_code'] ?? ''));
            if ($tpl !== '' && preg_match('/^[A-Z0-9_]{3,64}$/', $tpl) === 1) {
                $result['template_code'] = $tpl;
            }
            $result['delay_hours'] = self::positiveIntOrNull($params['delay_hours'] ?? $params['min_hours'] ?? null)
                ?? $result['delay_hours'];
            $result['delay_days'] = self::positiveIntOrNull($params['delay_days'] ?? $params['min_days'] ?? null)
                ?? $result['delay_days'];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     * @return list<mixed>
     */
    private static function resolveWorkflowNodes(array $row): array
    {
        $compiled = JsonArrayHelper::decode((string) ($row['compiled_flow'] ?? '{}'));
        if (is_array($compiled['nodes'] ?? null) && $compiled['nodes'] !== []) {
            return array_values($compiled['nodes']);
        }
        $graph = JsonArrayHelper::decode((string) ($row['graph_data'] ?? '{}'));
        $rawData = $graph['drawflow']['Home']['data'] ?? [];

        return is_array($rawData) ? array_values($rawData) : [];
    }

    /** @return array<string, mixed> */
    private static function extractNodeParams(mixed $node): array
    {
        if (!is_array($node)) {
            return [];
        }
        if (is_array($node['parameters'] ?? null)) {
            return $node['parameters'];
        }

        return is_array($node['data'] ?? null) ? $node['data'] : [];
    }

    private static function positiveIntOrNull(mixed $raw): ?int
    {
        return ($raw !== null && is_numeric($raw) && (int) $raw > 0) ? (int) $raw : null;
    }
}
